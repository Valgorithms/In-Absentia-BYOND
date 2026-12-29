#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Real Live Loopback E2E Playthrough (`run-live-e2e.php`).
 *
 * Boots a REAL BYOND DreamDaemon (`in_absentia.dmb`) on an ephemeral loopback port
 * AND a REAL ReactPHP `ia-gateway.php` (temp SQLite DB) on another ephemeral loopback port,
 * then executes a 100% public HTTP `/api/v1/*` + RFC 6455 WebSocket playthrough across
 * both live processes and cleanly terminates them.
 *
 * Usage:
 *   php sidecar/bin/run-live-e2e.php [--byond-bin "C:\Program Files (x86)\BYOND\bin"] [--dmb in_absentia.dmb]
 */

require __DIR__ . '/../vendor/autoload.php';

use InAbsentia\Sidecar\Realtime\WebSocketHub;

$opts = getopt('', ['byond-bin:', 'dmb:']);
$repoRoot = dirname(__DIR__, 2);
$dmbRel = isset($opts['dmb']) && is_string($opts['dmb']) ? $opts['dmb'] : 'in_absentia.dmb';
$dmbPath = str_starts_with($dmbRel, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $dmbRel) === 1
    ? $dmbRel
    : $repoRoot . DIRECTORY_SEPARATOR . $dmbRel;

if (!is_file($dmbPath)) {
    fwrite(STDERR, "Compiled DMB not found: {$dmbPath}. Compile in_absentia.dme first.\n");
    exit(2);
}

$ddBin = findDreamDaemon(isset($opts['byond-bin']) && is_string($opts['byond-bin']) ? $opts['byond-bin'] : null);
if ($ddBin === null) {
    fwrite(STDERR, "DreamDaemon binary (dd.exe / DreamDaemon) not found. Pass --byond-bin <dir>.\n");
    exit(2);
}

$byondPort = pickFreePort();
$gatewayPort = pickFreePort();
$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ia_live_e2e_' . bin2hex(random_bytes(6));
mkdir($tempDir, 0775, true);
$dbFile = $tempDir . DIRECTORY_SEPARATOR . 'e2e.sqlite';
$ddLog = $tempDir . DIRECTORY_SEPARATOR . 'dd.log';
$ddOutLog = $tempDir . DIRECTORY_SEPARATOR . 'dd.stdout.log';
$ddErrLog = $tempDir . DIRECTORY_SEPARATOR . 'dd.stderr.log';
$gwLog = $tempDir . DIRECTORY_SEPARATOR . 'gw.log';
$gwErrLog = $tempDir . DIRECTORY_SEPARATOR . 'gw.stderr.log';
$nullDev = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

$jwtSecret = 'live-e2e-jwt-secret-' . bin2hex(random_bytes(16));
$gwSecret = 'live-e2e-gw-secret-' . bin2hex(random_bytes(16));
$whSecret = 'live-e2e-wh-secret-' . bin2hex(random_bytes(16));
$agentToken = 'ia_live_e2e_token_' . bin2hex(random_bytes(16));
$agentCfgLine = "agent ia_gateway {$agentToken} observe,ia_write,ia_admin\nallow_address 127.0.0.1\n";

// Isolate DreamDaemon inside $tempDir so we never touch or collide with a developer's repo config/agent-control.txt
$ddWorkDir = $tempDir . DIRECTORY_SEPARATOR . 'dd_work';
mkdir($ddWorkDir . DIRECTORY_SEPARATOR . 'config', 0775, true);
mkdir($ddWorkDir . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'gamedata', 0775, true);
file_put_contents($ddWorkDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'agent-control.txt', $agentCfgLine);

$ddDmbCopy = $ddWorkDir . DIRECTORY_SEPARATOR . basename($dmbPath);
if (!copy($dmbPath, $ddDmbCopy)) {
    throw new RuntimeException("Failed to stage DMB into {$ddDmbCopy}");
}
$rscPath = preg_replace('/\.dmb$/i', '.rsc', $dmbPath);
if (is_string($rscPath) && is_file($rscPath)) {
    @copy($rscPath, $ddWorkDir . DIRECTORY_SEPARATOR . basename($rscPath));
}
$srcGamedataDir = $repoRoot . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'gamedata';
foreach (glob($srcGamedataDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $jsonFile) {
    copy($jsonFile, $ddWorkDir . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'gamedata' . DIRECTORY_SEPARATOR . basename($jsonFile));
}

$procs = [];
$cleanup = static function () use (&$procs, $tempDir): void {
    foreach ($procs as $proc) {
        if (is_resource($proc)) {
            $status = proc_get_status($proc);
            if (is_array($status) && !empty($status['pid'])) {
                if (PHP_OS_FAMILY === 'Windows') {
                    @exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL');
                } else {
                    @posix_kill((int) $status['pid'], 15);
                }
            }
            @proc_terminate($proc);
            @proc_close($proc);
        }
    }
    $procs = [];
    deleteDirRecursive($tempDir);
};
register_shutdown_function($cleanup);

try {
    // 1. Launch real BYOND DreamDaemon on ephemeral loopback port
    $ddEnv = array_merge($_ENV, getenv(), [
        'IA_AGENT_API_CONFIG' => $agentCfgLine,
        'IA_GATEWAY_EVENTS_URL' => "http://127.0.0.1:{$gatewayPort}/internal/world-events",
        'IA_GATEWAY_WEBHOOK_TOKEN' => $whSecret,
    ]);
    if (PHP_OS_FAMILY !== 'Windows') {
        $ddDir = dirname($ddBin);
        $existingLd = (string) ($ddEnv['LD_LIBRARY_PATH'] ?? '');
        $ddEnv['LD_LIBRARY_PATH'] = $existingLd !== '' ? ($ddDir . ':' . $existingLd) : $ddDir;
    }
    $ddCmd = [$ddBin, $ddDmbCopy, (string) $byondPort, '-trusted'];
    if (PHP_OS_FAMILY === 'Windows') {
        $ddCmd[] = '-log';
        $ddCmd[] = $ddLog;
        $ddCmd[] = '-invisible';
        $ddCmd[] = '-close';
    }
    $ddPipes = [];
    $ddProc = proc_open(
        $ddCmd,
        [
            0 => ['file', $nullDev, 'r'],
            1 => ['file', $ddOutLog, 'w'],
            2 => ['file', $ddErrLog, 'w'],
        ],
        $ddPipes,
        $ddWorkDir,
        $ddEnv
    );
    if (!is_resource($ddProc)) {
        throw new RuntimeException('Failed to start DreamDaemon.');
    }
    $procs[] = $ddProc;

    waitForTcp('127.0.0.1', $byondPort, 20.0, 'DreamDaemon', $ddProc);

    // 2. Launch real ReactPHP ia-gateway.php pointing at real DreamDaemon
    $gwEnv = array_merge($_ENV, getenv(), [
        'IA_LISTEN_ADDR' => "127.0.0.1:{$gatewayPort}",
        'IA_DB_DSN' => 'sqlite:' . $dbFile,
        'IA_GAMEDATA_DIR' => $repoRoot . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'gamedata',
        'IA_JWT_SECRET' => $jwtSecret,
        'IA_GATEWAY_SECRET' => $gwSecret,
        'IA_WEBHOOK_SECRET' => $whSecret,
        'IA_BYOND_HOST' => '127.0.0.1',
        'IA_BYOND_PORT' => (string) $byondPort,
        'IA_BYOND_AGENT' => 'ia_gateway',
        'IA_BYOND_TOKEN' => $agentToken,
    ]);
    $gwCmd = [PHP_BINARY, $repoRoot . DIRECTORY_SEPARATOR . 'sidecar' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'ia-gateway.php'];
    $gwPipes = [];
    $gwProc = proc_open(
        $gwCmd,
        [
            0 => ['file', $nullDev, 'r'],
            1 => ['file', $gwLog, 'w'],
            2 => ['file', $gwErrLog, 'w'],
        ],
        $gwPipes,
        $repoRoot,
        $gwEnv
    );
    if (!is_resource($gwProc)) {
        throw new RuntimeException('Failed to start ia-gateway.php.');
    }
    $procs[] = $gwProc;

    $base = "http://127.0.0.1:{$gatewayPort}";
    waitForHttpHealth($base . '/api/v1/health', 15.0);

    $checks = 0;
    $assert = static function (bool $cond, string $msg, mixed $ctx = null) use (&$checks): void {
        if (!$cond) {
            $extra = $ctx !== null ? (' | response=' . json_encode($ctx, JSON_UNESCAPED_SLASHES)) : '';
            throw new RuntimeException("E2E assertion failed: {$msg}{$extra}");
        }
        $checks++;
    };

    // Step 1: Health & fail-closed guard
    [$code, $health] = httpJson('GET', "{$base}/api/v1/health");
    $assert($code === 200 && ($health['ok'] ?? false) === true, 'GET /api/v1/health');
    [$code] = httpJson('GET', "{$base}/api/v1/account");
    $assert($code === 401, 'GET /api/v1/account fails closed without auth');

    // Step 2: Discord identity exchange -> JWT
    [$code, $ex] = httpJson('POST', "{$base}/api/v1/auth/discord-exchange", [
        'discord_id' => '222333444555666777',
        'byond_ckey' => 'LiveTester',
    ], ['X-Gateway-Secret: ' . $gwSecret]);
    $assert($code === 200 && !empty($ex['token']), 'POST /api/v1/auth/discord-exchange');
    $auth = ['Authorization: Bearer ' . $ex['token']];

    // Step 3: Create character -> spawns in real DreamDaemon via ia_character_spawn!
    [$code, $char] = httpJson('POST', "{$base}/api/v1/characters", [
        'name' => 'E2E_Smith',
        'species' => 'human',
        'base_stats' => ['str' => 12, 'dex' => 10, 'con' => 10, 'int' => 11, 'wis' => 9, 'cha' => 8],
        'starting_zone' => 'ironhaven',
    ], $auth);
    $assert($code === 201 && !empty($char['id']), 'POST /api/v1/characters');
    $charId = (string) $char['id'];

    // Step 4: GameData catalogs (verifying secret redaction!) + World Regions + Chalice
    [$code, $runesCat] = httpJson('GET', "{$base}/api/v1/gamedata/runes", null, $auth);
    $assert($code === 200 && !empty($runesCat['data']['runes']), 'GET /api/v1/gamedata/runes', $runesCat);
    $assert(($runesCat['redacted_secret_count'] ?? 0) >= 3 && !str_contains(json_encode($runesCat), 'beacon_of_the_watch'), 'Secret runewords redacted from /gamedata/runes');

    [$code, $recipesCat] = httpJson('GET', "{$base}/api/v1/gamedata/recipes", null, $auth);
    $assert($code === 200 && ($recipesCat['redacted_secret_count'] ?? 0) >= 5 && !str_contains(json_encode($recipesCat), 'iron_sword:ichor_folded'), 'Secret recipes redacted from /gamedata/recipes');

    [$code, $regions] = httpJson('GET', "{$base}/api/v1/world/regions", null, $auth);
    $assert($code === 200 && count($regions['regions'] ?? []) >= 3, 'GET /api/v1/world/regions');
    [$code, $chalice] = httpJson('GET', "{$base}/api/v1/world/zones/ironhaven/chalice", null, $auth);
    $assert($code === 200 && isset($chalice['mana_charge']), 'GET /api/v1/world/zones/ironhaven/chalice');

    // Step 4b: Wave A-D live endpoints (standing-orders, equip, armory, great-works, frontier-rings, bounties, chronicle)
    [$code, $so] = httpJson('PUT', "{$base}/api/v1/characters/{$charId}/standing-orders", [
        'priority_list' => ['CHALICE', 'REPAIR', 'GATHER', 'REST'],
        'rest_stamina_threshold' => 25,
        'miasma_retreat_threshold' => 0.65,
    ], $auth);
    $assert($code === 200 && ($so['priority_list'][0] ?? '') === 'CHALICE', 'PUT /standing-orders (live ia_standing_orders_set)', $so);

    [$code, $eq] = httpJson('POST', "{$base}/api/v1/characters/{$charId}/equip", [
        'item_id' => 'smith_hammer',
        'slot' => 'tool',
    ], $auth);
    $assert($code === 200 && ($eq['slot'] ?? '') === 'tool', 'POST /equip (live ia_equip_item)', $eq);

    [$code, $armory] = httpJson('POST', "{$base}/api/v1/world/zones/ironhaven/armory", [
        'character_id' => $charId,
        'item_id' => 'ward_lantern',
        'item_type' => 'ward_lantern',
        'quality' => 'FINE',
        'minuteman_opt_in' => true,
    ], $auth);
    $assert($code === 201 && ($armory['defense_rating'] ?? 0) > 0, 'POST /armory (live ia_armory_donate)', $armory);

    [$code, $gwList] = httpJson('GET', "{$base}/api/v1/world/great-works", null, $auth);
    $assert($code === 200 && count($gwList['great_works'] ?? []) === 5, 'GET /world/great-works', $gwList);

    [$code, $ring4] = httpJson('POST', "{$base}/api/v1/world/frontier-rings", [
        'character_id' => $charId,
        'ring_number' => 4,
    ], $auth);
    $assert($code === 201 && ($ring4['ring_number'] ?? 0) === 4, 'POST /world/frontier-rings (live ia_frontier_ring_generate)', $ring4);

    [$code, $bounties] = httpJson('GET', "{$base}/api/v1/governance/bounties", null, $auth);
    $assert($code === 200 && array_key_exists('bounties', $bounties), 'GET /governance/bounties', $bounties);

    [$code, $chronJson] = httpJson('GET', "{$base}/api/v1/world/chronicle", null, $auth);
    $assert($code === 200 && count($chronJson['entries'] ?? []) >= 1, 'GET /world/chronicle', $chronJson);
    [$mdCode, $mdRaw] = httpRaw('GET', "{$base}/api/v1/world/chronicle.md", null, $auth);
    $assert($mdCode === 200 && str_contains($mdRaw, '# The Living Chronicle of Ironhaven'), 'GET /world/chronicle.md');

    // Step 5: Declare CRAFT contract in real DreamDaemon -> inspect -> pause -> resume -> cancel
    [$code, $contract] = httpJson('POST', "{$base}/api/v1/contracts", [
        'character_id' => $charId,
        'type' => 'CRAFT',
        'knowledge_variant' => 'iron_ingot:smelt',
        'quantity' => 1,
        'contribution_mode' => 'OPEN',
        'location' => ['zone_id' => 'ironhaven'],
    ], $auth);
    $assert($code === 201 && !empty($contract['id']), 'POST /api/v1/contracts (live DreamDaemon ia_contract_create)');
    $contractId = (string) $contract['id'];

    [$code, $fetched] = httpJson('GET', "{$base}/api/v1/contracts/{$contractId}", null, $auth);
    $assert($code === 200 && $fetched['status'] === 'ACTIVE', 'GET /api/v1/contracts/{id}');

    [$code, $paused] = httpJson('PATCH', "{$base}/api/v1/contracts/{$contractId}", ['action' => 'pause'], $auth);
    $assert($code === 200 && $paused['status'] === 'PAUSED', 'PATCH pause (live DreamDaemon ia_contract_pause)');

    [$code, $resumed] = httpJson('PATCH', "{$base}/api/v1/contracts/{$contractId}", ['action' => 'resume'], $auth);
    $assert($code === 200 && $resumed['status'] === 'ACTIVE', 'PATCH resume (live DreamDaemon ia_contract_resume)');

    [$code, $cancelled] = httpJson('DELETE', "{$base}/api/v1/contracts/{$contractId}", null, $auth);
    $assert($code === 200 && $cancelled['status'] === 'CANCELLED', 'DELETE cancel (live DreamDaemon ia_contract_cancel)');

    // Step 6: Experimental research contract + trial in real DreamDaemon
    [$code, $resContract] = httpJson('POST', "{$base}/api/v1/contracts", [
        'character_id' => $charId,
        'type' => 'EXPERIMENTAL_RESEARCH',
        'target_knowledge' => 'iron_sword:tempered',
        'location' => ['zone_id' => 'ironhaven'],
    ], $auth);
    $assert($code === 201 && !empty($resContract['id']), 'POST EXPERIMENTAL_RESEARCH contract');

    [$code, $trial] = httpJson('POST', "{$base}/api/v1/contracts/{$resContract['id']}/trial", [
        'character_id' => $charId,
        'parameters' => [
            'temperature' => 'straw',
            'technique' => 'forge_and_draw',
            'quench_medium' => 'oil',
            'soak_duration' => 'moderate',
        ],
    ], $auth);
    $assert($code === 200 && !empty($trial['observations']), 'POST /contracts/{id}/trial (live DreamDaemon ia_research_trial)');

    // Step 7: Consumable buff in real DreamDaemon
    [$code, $buffRes] = httpJson('POST', "{$base}/api/v1/characters/{$charId}/consume", [
        'consumable_id' => 'hearth_bread',
    ], $auth);
    $assert($code === 200 && ($buffRes['consumable_id'] ?? '') === 'hearth_bread', 'POST /characters/{id}/consume (live DreamDaemon ia_consume_item)');

    // Step 8: Trigger Demonspawn Raid in real DreamDaemon
    [$code, $raid] = httpJson('POST', "{$base}/api/v1/world/raids/trigger", [
        'zone_id' => 'ironhaven',
        'archetype' => 'ash_imp',
        'resolve_immediately' => true,
    ], ['X-Gateway-Secret: ' . $gwSecret]);
    $assert($code === 201 && !empty($raid['id']), 'POST /world/raids/trigger (live DreamDaemon ia_raid_trigger)');

    [$code, $raids] = httpJson('GET', "{$base}/api/v1/world/raids", null, $auth);
    $assert($code === 200 && count($raids['raids'] ?? []) >= 1, 'GET /world/raids');

    // Step 9: Governance anti-ballot-stuffing gate (< 10 WU rejected 422), then mint 20 WU via signed webhook -> vote succeeds!
    [$code, $elections] = httpJson('GET', "{$base}/api/v1/governance/elections", null, $auth);
    $assert($code === 200 && !empty($elections['elections']), 'GET /governance/elections', $elections);
    $electionId = (string) $elections['elections'][0]['id'];
    [$code, $blockedVote] = httpJson('POST', "{$base}/api/v1/governance/elections/{$electionId}/vote", [
        'character_id' => $charId,
        'candidate_id' => $charId,
    ], $auth);
    $assert($code === 422 && ($blockedVote['error'] ?? '') === 'INSUFFICIENT_CIVIC_WU', '0-WU alt blocked from voting (422 INSUFFICIENT_CIVIC_WU)', $blockedVote);

    $mintBody = json_encode([
        'event' => 'wu.mint',
        'idempotency_key' => 'e2e-civic-wu:' . $charId,
        'payload' => [
            'contract_id' => $contractId,
            'character_id' => $charId,
            'zone_id' => 'ironhaven',
            'wu_gross' => 20.0,
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $mintSig = 'sha256=' . hash_hmac('sha256', $mintBody, $whSecret);
    [$code, $mintRes] = httpJson('POST', "{$base}/internal/world-events", json_decode($mintBody, true), ['X-Webhook-Signature: ' . $mintSig]);
    $assert($code === 200 && ($mintRes['net_wu'] ?? 0) > 0, 'Signed wu.mint webhook credits civic WU', $mintRes);

    [$code, $vote] = httpJson('POST', "{$base}/api/v1/governance/elections/{$electionId}/vote", [
        'character_id' => $charId,
        'candidate_id' => $charId,
    ], $auth);
    $assert($code === 200 && ($vote['tally'][$charId] ?? 0) === 1, 'POST /governance/elections/{id}/vote after earning civic WU', $vote);

    // Step 10: Live RFC 6455 WebSocket handshake + masked subscribe frame + SSE one-shot check
    $wsOk = testLiveWebSocket('127.0.0.1', $gatewayPort, (string) $ex['token']);
    $assert($wsOk, 'Live RFC 6455 WebSocket upgrade & subscribe frame');

    [$sseCode, $sseRaw] = httpRaw('GET', "{$base}/api/v1/events/stream?once=1&topics=world", null, $auth);
    $assert($sseCode === 200 && str_contains($sseRaw, 'event: stream.connected'), 'GET /api/v1/events/stream SSE');

    // Step 11: Audit events + Voluntary retirement -> verify Skillpoints earned
    [$code, $auditEvents] = httpJson('GET', "{$base}/api/v1/audit/events", null, $auth);
    $assert($code === 200 && count($auditEvents['events'] ?? []) >= 1, 'GET /api/v1/audit/events');

    [$code, $retire] = httpJson('DELETE', "{$base}/api/v1/characters/{$charId}", null, $auth);
    $assert($code === 200 && ($retire['status'] ?? '') === 'retired' && ($retire['skillpoints_earned'] ?? -1) === 0, 'DELETE /api/v1/characters/{id} blocks low-WU SP farming exploit', $retire);

    [$code, $sp] = httpJson('GET', "{$base}/api/v1/account/skillpoints", null, $auth);
    $assert($code === 200 && ($sp['banked'] ?? -1) === 0 && ($sp['can_create_free'] ?? false) === true, 'GET /api/v1/account/skillpoints post-retirement', $sp);

    fwrite(STDOUT, "LIVE_E2E_PASS ({$checks} live checks across DreamDaemon:{$byondPort} <-> ia-gateway:{$gatewayPort})\n");
    $cleanup();
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "LIVE_E2E_FAIL: {$e->getMessage()}\n");
    foreach ([
        'DreamDaemon -log' => $ddLog,
        'DreamDaemon stdout' => $ddOutLog,
        'DreamDaemon stderr' => $ddErrLog,
        'Gateway stdout' => $gwLog,
        'Gateway stderr' => $gwErrLog,
    ] as $label => $path) {
        if (is_file($path)) {
            $txt = trim((string) file_get_contents($path));
            if ($txt !== '') {
                fwrite(STDERR, "--- {$label} ---\n{$txt}\n");
            }
        }
    }
    $cleanup();
    exit(1);
}

function findDreamDaemon(?string $overrideDir): ?string
{
    $candidates = [];
    if ($overrideDir !== null && $overrideDir !== '') {
        $dir = rtrim($overrideDir, '/\\');
        $candidates[] = $dir . DIRECTORY_SEPARATOR . 'dd.exe';
        $candidates[] = $dir . DIRECTORY_SEPARATOR . 'DreamDaemon.exe';
        $candidates[] = $dir . DIRECTORY_SEPARATOR . 'DreamDaemon';
    }
    $candidates[] = 'C:\\Program Files (x86)\\BYOND\\bin\\dd.exe';
    $candidates[] = 'C:\\Program Files\\BYOND\\bin\\dd.exe';
    $candidates[] = '/usr/local/byond/bin/DreamDaemon';
    $candidates[] = '/usr/bin/DreamDaemon';

    foreach ($candidates as $path) {
        if (is_file($path)) {
            return $path;
        }
    }

    return null;
}

function pickFreePort(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException("Unable to bind ephemeral port: {$errstr}");
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    if (!is_string($name) || !str_contains($name, ':')) {
        throw new RuntimeException('Unable to parse ephemeral port.');
    }

    return (int) substr($name, strrpos($name, ':') + 1);
}

function waitForTcp(string $host, int $port, float $timeoutSec, string $label, mixed $proc = null): void
{
    $deadline = microtime(true) + $timeoutSec;
    while (microtime(true) < $deadline) {
        $conn = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 0.25);
        if (is_resource($conn)) {
            fclose($conn);

            return;
        }
        if (is_resource($proc)) {
            $status = proc_get_status($proc);
            if (is_array($status) && !$status['running']) {
                $rc = (int) ($status['exitcode'] ?? -1);
                throw new RuntimeException("{$label} exited prematurely with exit code {$rc} before opening {$host}:{$port}");
            }
        }
        usleep(150_000);
    }
    throw new RuntimeException("Timed out waiting for {$label} on {$host}:{$port}");
}

function waitForHttpHealth(string $url, float $timeoutSec): void
{
    $deadline = microtime(true) + $timeoutSec;
    while (microtime(true) < $deadline) {
        [$code, $body] = httpJson('GET', $url);
        if ($code === 200 && ($body['ok'] ?? false) === true) {
            return;
        }
        usleep(150_000);
    }
    throw new RuntimeException("Timed out waiting for HTTP health at {$url}");
}

/**
 * @param array<string, mixed>|null $payload
 * @param list<string> $headers
 * @return array{0: int, 1: array<string, mixed>}
 */
function httpJson(string $method, string $url, ?array $payload = null, array $headers = []): array
{
    $raw = $payload !== null ? json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null;
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    [$code, $body] = httpRaw($method, $url, $raw, $headers);
    $decoded = json_decode($body, true);

    return [$code, is_array($decoded) ? $decoded : ['raw' => $body]];
}

/**
 * @param list<string> $headers
 * @return array{0: int, 1: string}
 */
function httpRaw(string $method, string $url, ?string $rawBody = null, array $headers = []): array
{
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $rawBody ?? '',
            'timeout' => 5.0,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header) && is_array($http_response_header) && isset($http_response_header[0])) {
        if (preg_match('/HTTP\/\S+\s+(\d{3})/', $http_response_header[0], $m) === 1) {
            $code = (int) $m[1];
        }
    }

    return [$code, is_string($body) ? $body : ''];
}

function testLiveWebSocket(string $host, int $port, string $jwt): bool
{
    $sock = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 3.0);
    if (!is_resource($sock)) {
        return false;
    }
    try {
        stream_set_timeout($sock, 3);
        $key = base64_encode(random_bytes(16));
        $req = "GET /api/v1/ws?token=" . rawurlencode($jwt) . " HTTP/1.1\r\n"
            . "Host: {$host}:{$port}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n";
        fwrite($sock, $req);

        $buf = '';
        $deadline = microtime(true) + 3.0;
        while (!str_contains($buf, "\r\n\r\n") && microtime(true) < $deadline) {
            $chunk = fread($sock, 4096);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
        }

        $expectedAccept = WebSocketHub::computeAcceptKey($key);
        if (!str_contains($buf, '101 Switching Protocols') || !str_contains($buf, $expectedAccept)) {
            return false;
        }

        $hdrEnd = strpos($buf, "\r\n\r\n");
        $frameBuf = $hdrEnd !== false ? substr($buf, $hdrEnd + 4) : '';
        fwrite($sock, WebSocketHub::encodeMaskedClientFrame('{"subscribe":["world","zone:ironhaven"]}'));

        $sawConnected = false;
        $sawSubscribed = false;
        $deadline = microtime(true) + 3.0;
        while ((!$sawConnected || !$sawSubscribed) && microtime(true) < $deadline) {
            foreach (WebSocketHub::decodeFrames($frameBuf) as $frame) {
                $msg = json_decode($frame['payload'], true);
                if (($msg['event'] ?? '') === 'ws.connected') {
                    $sawConnected = true;
                }
                if (($msg['event'] ?? '') === 'ws.subscribed') {
                    $sawSubscribed = true;
                }
            }
            if ($sawConnected && $sawSubscribed) {
                break;
            }
            $chunk = fread($sock, 4096);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $frameBuf .= $chunk;
        }

        fwrite($sock, WebSocketHub::encodeMaskedClientFrame('', WebSocketHub::OPCODE_CLOSE));

        return $sawConnected && $sawSubscribed;
    } finally {
        fclose($sock);
    }
}

function deleteDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            deleteDirRecursive($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}
