#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use InAbsentia\Sidecar\Api\GatewayApp;
use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Bridge\WorldEventReceiver;
use InAbsentia\Sidecar\Database\DatabaseFactory;
use InAbsentia\Sidecar\Database\MigrationRunner;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Ledger\AccountService;
use InAbsentia\Sidecar\Ledger\AuditService;
use InAbsentia\Sidecar\Ledger\ContractService;
use InAbsentia\Sidecar\Ledger\DiscoveryAndNationService;
use InAbsentia\Sidecar\Ledger\EconomyService;
use InAbsentia\Sidecar\Ledger\GovernanceService;
use InAbsentia\Sidecar\Ledger\KnowledgeService;
use InAbsentia\Sidecar\Ledger\WorldService;
use InAbsentia\Sidecar\Realtime\LiveSocketServer;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\RateLimiter;
use InAbsentia\Sidecar\Security\TokenService;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Socket\SocketServer;

$env = static function (string $key, ?string $default = null): string {
    $val = getenv($key);
    if ($val === false || trim($val) === '') {
        if ($default !== null) {
            return $default;
        }
        fwrite(STDERR, "Missing required environment variable: {$key}\n");
        exit(2);
    }

    return trim($val);
};

$logger = new Logger('ia-gateway');
$logger->pushHandler(new StreamHandler('php://stdout', Level::Info));

$listenAddr = $env('IA_LISTEN_ADDR', '127.0.0.1:8080');
$dbDsn = $env('IA_DB_DSN', 'sqlite:' . dirname(__DIR__) . '/var/in_absentia.sqlite');
$dbUser = getenv('IA_DB_USER') ?: null;
$dbPass = getenv('IA_DB_PASS') ?: null;
$gamedataDir = $env('IA_GAMEDATA_DIR', dirname(__DIR__, 2) . '/data/gamedata');
$jwtSecret = $env('IA_JWT_SECRET');
$gatewaySecret = $env('IA_GATEWAY_SECRET');
$webhookSecret = $env('IA_WEBHOOK_SECRET');

$pdo = DatabaseFactory::connect($dbDsn, $dbUser, $dbPass);
$migrator = new MigrationRunner($pdo, dirname(__DIR__) . '/migrations');
$applied = $migrator->runPending();
if ($applied !== []) {
    $logger->info('Applied database migrations', ['migrations' => $applied]);
}

$gamedata = new GameDataLoader($gamedataDir);
$tokens = new TokenService($jwtSecret);
$wsHub = new WebSocketHub();
$audit = new AuditService($pdo);

$byondHost = getenv('IA_BYOND_HOST') ?: '';
$byondPort = (int) (getenv('IA_BYOND_PORT') ?: '0');
$byondAgent = getenv('IA_BYOND_AGENT') ?: '';
$byondToken = getenv('IA_BYOND_TOKEN') ?: '';
$topicClient = ($byondHost !== '' && $byondPort > 0 && $byondAgent !== '' && $byondToken !== '')
    ? new TopicClient($byondHost, $byondPort, $byondAgent, $byondToken)
    : null;

$accounts = new AccountService($pdo, $tokens, $gamedata, $gatewaySecret);
$economy = new EconomyService($pdo, $accounts, $topicClient, $audit, $gamedata);
$governance = new GovernanceService($pdo, $accounts, $wsHub, $topicClient, $audit);
$contracts = new ContractService($pdo, $accounts, $gamedata, $wsHub, $topicClient, $economy);
$knowledge = new KnowledgeService($gamedata, $accounts);
$world = new WorldService($pdo, $gamedata);
$world->seedDefaultWorldIfEmpty();
$nation = new DiscoveryAndNationService($pdo, $accounts, $world, $gamedata, $wsHub, $topicClient, $audit);
$nation->seedGreatWorksIfEmpty();
$worldEvents = new WorldEventReceiver($webhookSecret, $accounts, $economy, $contracts, $world, $wsHub, $nation);

$app = new GatewayApp(
    $accounts,
    $economy,
    $governance,
    $contracts,
    $knowledge,
    $world,
    $worldEvents,
    $tokens,
    $gamedata,
    $wsHub,
    new RateLimiter(),
    $topicClient,
    $logger,
    $audit,
    $gatewaySecret,
    $nation,
);

$loop = Loop::get();
$rawSocket = new SocketServer($listenAddr, [], $loop);
$muxSocket = new LiveSocketServer(
    $rawSocket,
    $wsHub,
    static fn (array $headers, array $query): ?array => $app->authenticateHeadersAndQuery($headers, $query)
);
$http = new HttpServer($loop, static fn (ServerRequestInterface $req) => $app->handle($req));
$http->listen($muxSocket);

$logger->info("In Absentia ReactPHP Gateway listening on http://{$listenAddr} (REST + SSE + RFC 6455 WS)", [
    'byond_bridge_configured' => $topicClient !== null,
]);

$loop->run();
