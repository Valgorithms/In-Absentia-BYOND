#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * In Absentia Multi-Sidecar Supervisor (`ia-sidecars.php`).
 *
 * Supervises `ia-gateway`, `proc-db` (`unloaded_store`), and `proc-http`
 * following `civ13-core/tools/sidecars/reactphp` conventions with exponential
 * crash backoff, circuit breaking, and loopback-only health checks.
 *
 * Usage:
 *   php sidecar/bin/ia-sidecars.php --config <path> [--dry-run]
 */

$options = getopt('', ['config:', 'dry-run']);
$configPath = isset($options['config']) && is_string($options['config']) ? $options['config'] : '';
$dryRun = array_key_exists('dry-run', $options);

if ($configPath === '' || !is_file($configPath)) {
    fwrite(STDERR, "Usage: php sidecar/bin/ia-sidecars.php --config <existing-json-path> [--dry-run]\n");
    exit(2);
}

$raw = file_get_contents($configPath);
$cfg = $raw !== false ? json_decode($raw, true) : null;
if (!is_array($cfg) || !is_array($cfg['services'] ?? null)) {
    fwrite(STDERR, "Invalid sidecars config JSON.\n");
    exit(2);
}

$repoRoot = dirname(__DIR__, 2);
$phpBin = (string) ($cfg['php_binary'] ?? PHP_BINARY);
$supCfg = is_array($cfg['supervisor'] ?? null) ? $cfg['supervisor'] : [];
$baseBackoffMs = max(50, (int) ($supCfg['base_backoff_ms'] ?? 200));
$maxBackoffMs = max($baseBackoffMs, (int) ($supCfg['max_backoff_ms'] ?? 30000));
$maxCrashes = max(1, (int) ($supCfg['max_crashes'] ?? 5));
$windowSec = max(10, (int) ($supCfg['window_sec'] ?? 60));

$plan = [];
foreach ($cfg['services'] as $name => $svc) {
    if (!is_array($svc) || empty($svc['enabled'])) {
        continue;
    }
    $host = (string) ($svc['host'] ?? '127.0.0.1');
    if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
        fwrite(STDERR, "Refusing non-loopback host '{$host}' for sidecar '{$name}'.\n");
        exit(2);
    }
    $port = (int) ($svc['port'] ?? 0);
    if ($port < 1 || $port > 65535) {
        fwrite(STDERR, "Invalid port for sidecar '{$name}'.\n");
        exit(2);
    }
    $script = (string) ($svc['script'] ?? '');
    $absScript = str_starts_with($script, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $script) === 1
        ? $script
        : $repoRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $script);

    $cmd = [$phpBin, $absScript];
    $env = is_array($svc['env'] ?? null) ? $svc['env'] : [];
    if ($name === 'ia-gateway') {
        $env['IA_LISTEN_ADDR'] = "{$host}:{$port}";
    } elseif ($name === 'proc-db') {
        $cmd[] = '--host=' . $host;
        $cmd[] = '--port=' . $port;
        if (!empty($svc['db'])) {
            $cmd[] = '--db=' . $svc['db'];
        }
        if (!empty($svc['token_file'])) {
            $cmd[] = '--token-file=' . $svc['token_file'];
        }
        if (!empty($svc['max_bytes'])) {
            $cmd[] = '--max-bytes=' . (int) $svc['max_bytes'];
        }
    } elseif ($name === 'proc-http') {
        $cmd[] = '--host=' . $host;
        $cmd[] = '--port=' . $port;
        if (!empty($svc['mode'])) {
            $cmd[] = '--mode=' . $svc['mode'];
        }
        if (!empty($svc['outbox'])) {
            $cmd[] = '--outbox=' . $svc['outbox'];
        }
        if (!empty($svc['token_file'])) {
            $cmd[] = '--token-file=' . $svc['token_file'];
        }
    }

    $plan[$name] = [
        'name' => $name,
        'host' => $host,
        'port' => $port,
        'health_path' => (string) ($svc['health_path'] ?? '/health'),
        'command' => $cmd,
        'env' => $env,
        'token_files' => is_array($svc['token_files'] ?? null) ? $svc['token_files'] : [],
    ];
}

if ($dryRun) {
    fwrite(STDOUT, json_encode(['schema' => 'InAbsentia.sidecars.plan.v1', 'services' => $plan], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    exit(0);
}

$states = [];
$startService = static function (array $spec) use ($repoRoot): array {
    $env = array_merge($_ENV, getenv(), $spec['env']);
    foreach ($spec['token_files'] as $envKey => $filePath) {
        $abs = $repoRoot . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $filePath);
        if (!is_file($abs) || is_link($abs)) {
            throw new RuntimeException("Missing or symlinked token file for {$envKey}: {$abs}");
        }
        $secret = trim((string) file_get_contents($abs));
        if (strlen($secret) < 32) {
            throw new RuntimeException("Secret in {$filePath} must be at least 32 characters.");
        }
        $env[$envKey] = $secret;
    }

    $pipes = [];
    $proc = @proc_open($spec['command'], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $repoRoot, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException("Unable to spawn {$spec['name']}");
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    return [
        'proc' => $proc,
        'crashes' => [],
        'backoff_ms' => 0,
        'next_start' => 0.0,
        'circuit_open' => false,
    ];
};

$stopping = false;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, static function () use (&$stopping): void { $stopping = true; });
    pcntl_signal(SIGTERM, static function () use (&$stopping): void { $stopping = true; });
}

foreach ($plan as $name => $spec) {
    $states[$name] = $startService($spec);
}

register_shutdown_function(static function () use (&$states): void {
    foreach ($states as $st) {
        if (isset($st['proc']) && is_resource($st['proc'])) {
            @proc_terminate($st['proc']);
            @proc_close($st['proc']);
        }
    }
});

while (!$stopping) {
    $now = microtime(true);
    $anyActive = false;
    foreach ($plan as $name => $spec) {
        $st = &$states[$name];
        if ($st['circuit_open']) {
            continue;
        }
        $anyActive = true;
        if ($st['proc'] === null) {
            if ($now >= $st['next_start']) {
                $st['proc'] = $startService($spec)['proc'];
                fwrite(STDERR, "[ia-sidecars] restarted {$name}\n");
            }
            continue;
        }
        $status = proc_get_status($st['proc']);
        if (!is_array($status) || !$status['running']) {
            @proc_close($st['proc']);
            $st['proc'] = null;
            $st['crashes'] = array_values(array_filter($st['crashes'], static fn (float $t): bool => ($now - $t) <= $windowSec));
            $st['crashes'][] = $now;
            if (count($st['crashes']) >= $maxCrashes) {
                $st['circuit_open'] = true;
                fwrite(STDERR, "[ia-sidecars] circuit opened for {$name} after {$maxCrashes} crashes\n");
            } else {
                $st['backoff_ms'] = $st['backoff_ms'] === 0 ? $baseBackoffMs : min($maxBackoffMs, $st['backoff_ms'] * 2);
                $st['next_start'] = $now + ($st['backoff_ms'] / 1000.0);
                fwrite(STDERR, "[ia-sidecars] {$name} exited; backing off {$st['backoff_ms']}ms\n");
            }
        }
    }
    unset($st);
    if (!$anyActive) {
        break;
    }
    usleep(100_000);
}
