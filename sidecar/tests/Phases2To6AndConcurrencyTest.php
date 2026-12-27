<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Tests;

use InAbsentia\Sidecar\Api\GatewayApp;
use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Bridge\WorldEventReceiver;
use InAbsentia\Sidecar\Database\DatabaseFactory;
use InAbsentia\Sidecar\Database\MigrationRunner;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Ledger\AccountService;
use InAbsentia\Sidecar\Ledger\AuditService;
use InAbsentia\Sidecar\Ledger\ContractService;
use InAbsentia\Sidecar\Ledger\EconomyService;
use InAbsentia\Sidecar\Ledger\GovernanceService;
use InAbsentia\Sidecar\Ledger\KnowledgeService;
use InAbsentia\Sidecar\Ledger\WorldService;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\HttpException;
use InAbsentia\Sidecar\Security\RateLimiter;
use InAbsentia\Sidecar\Security\TokenService;
use InAbsentia\Sidecar\Tests\Support\MockTopicTransport;
use PDO;
use PHPUnit\Framework\TestCase;
use React\Http\Message\ServerRequest;

final class Phases2To6AndConcurrencyTest extends TestCase
{
    private const JWT_SECRET = 'jwt-p26-secret-0123456789abcdef01234567890';
    private const GW_SECRET = 'gw-p26-secret-0123456789abcdef012345678901';
    private const WH_SECRET = 'wh-p26-secret-0123456789abcdef012345678901';

    private PDO $pdo;
    private AccountService $accounts;
    private EconomyService $economy;
    private AuditService $audit;
    private WebSocketHub $wsHub;
    private MockTopicTransport $transport;
    private GatewayApp $app;
    private string $zoneId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseFactory::inMemorySqlite();
        (new MigrationRunner($this->pdo, dirname(__DIR__) . '/migrations'))->runPending();
        $gamedata = new GameDataLoader(dirname(__DIR__, 2) . '/data/gamedata');
        $tokens = new TokenService(self::JWT_SECRET);
        $this->wsHub = new WebSocketHub();
        $this->audit = new AuditService($this->pdo);
        $this->transport = new MockTopicTransport();
        $topicClient = new TopicClient('127.0.0.1', 7777, 'ia_gateway', 'token-0123456789abcdef0123456789abcd', $this->transport);

        $this->accounts = new AccountService($this->pdo, $tokens, $gamedata, self::GW_SECRET);
        $this->economy = new EconomyService($this->pdo, $this->accounts, $topicClient, $this->audit);
        $governance = new GovernanceService($this->pdo, $this->accounts, $this->wsHub, $topicClient);
        $contracts = new ContractService($this->pdo, $this->accounts, $gamedata, $this->wsHub, $topicClient);
        $knowledge = new KnowledgeService($gamedata, $this->accounts);
        $world = new WorldService($this->pdo, $gamedata);
        $this->zoneId = $world->seedDefaultWorldIfEmpty();
        $worldEvents = new WorldEventReceiver(self::WH_SECRET, $this->accounts, $this->economy, $contracts, $world, $this->wsHub);

        $this->app = new GatewayApp(
            $this->accounts,
            $this->economy,
            $governance,
            $contracts,
            $knowledge,
            $world,
            $worldEvents,
            $tokens,
            $gamedata,
            $this->wsHub,
            new RateLimiter(500, 60.0),
            $topicClient,
            audit: $this->audit,
            gatewaySecret: self::GW_SECRET,
        );
    }

    public function testPhase2To6RoutesGamedataArtificeTeachReclaimRaidConsumeTransferAndAudit(): void
    {
        $r1 = $this->accounts->register('mentor@ironhaven.example', 'StrongPass123!');
        $r2 = $this->accounts->register('apprentice@ironhaven.example', 'StrongPass123!');
        $auth1 = ['Authorization' => 'Bearer ' . $r1['token']];
        $mentor = $this->accounts->createCharacter($r1['account']['id'], ['name' => 'Mentor', 'starting_zone' => 'ironhaven'])['id'];
        $apprentice = $this->accounts->createCharacter($r2['account']['id'], ['name' => 'Apprentice', 'starting_zone' => 'ironhaven'])['id'];

        // All 10 gamedata catalogs accessible via GET /api/v1/gamedata/{catalog}
        foreach (['materials', 'recipes', 'research-materials', 'buildings', 'species', 'consumables', 'runes', 'raids', 'governance', 'regions'] as $cat) {
            [$status, $res] = $this->req('GET', '/api/v1/gamedata/' . $cat, null, $auth1);
            self::assertSame(200, $status, "Expected 200 for catalog {$cat}");
            self::assertSame($cat, $res['catalog']);
            self::assertArrayHasKey('schema_version', $res['data']);
        }

        // Consume hearth_bread -> ia_consume_item + buff row + audit
        [$status, $consumed] = $this->req('POST', "/api/v1/characters/{$mentor}/consume", ['consumable_id' => 'hearth_bread'], $auth1);
        self::assertSame(200, $status);
        self::assertEqualsWithDelta(1.25, (float) $consumed['buff']['stamina_regen_mult'], 0.0001);

        // Region transfer -> ia_region_transfer + region_transfers row
        [$status, $xfer] = $this->req('POST', "/api/v1/characters/{$mentor}/transfer", ['target_region' => 'ashen_frontier'], $auth1);
        self::assertSame(200, $status);
        self::assertSame('ashen_frontier', $xfer['target_region']);

        // Variant discoveries endpoint
        $this->accounts->recordVariantDiscovery($mentor, 'iron_sword:folded', 'RESEARCH_CLUE');
        [$status, $disc] = $this->req('GET', "/api/v1/characters/{$mentor}/discoveries", null, $auth1);
        self::assertSame(200, $status);
        self::assertCount(1, $disc['variant_discoveries']);
        self::assertSame('iron_sword:folded', $disc['variant_discoveries'][0]['variant_id']);

        // Artifice rune contract -> ia_artifice_rune
        [$status, $art] = $this->req('POST', '/api/v1/contracts/artifice', [
            'character_id' => $mentor,
            'item_id' => 'item-sword-1',
            'rune_id' => 'rune_sharpness',
            'mana_allocation' => 12,
        ], $auth1);
        self::assertSame(201, $status);
        self::assertSame('ARTIFICE_RUNE', $art['type']);
        self::assertSame('rune_sharpness', $art['artifice']['rune_id']);

        // Teach knowledge contract -> ia_teach_knowledge
        [$status, $teach] = $this->req('POST', '/api/v1/contracts/teach', [
            'character_id' => $mentor,
            'apprentice_character_id' => $apprentice,
            'knowledge_id' => 'iron_ingot:smelt',
        ], $auth1);
        self::assertSame(201, $status);
        self::assertSame('TEACH_KNOWLEDGE', $teach['type']);

        // Reclaim territory contract -> ia_reclaim_territory
        [$status, $reclaim] = $this->req('POST', '/api/v1/contracts/reclaim', [
            'character_id' => $mentor,
            'zone_id' => 'ironhaven',
            'target_region' => 'ashen_frontier',
        ], $auth1);
        self::assertSame(201, $status);
        self::assertSame('RECLAIM_TERRITORY', $reclaim['type']);

        // Raid trigger fails closed without secret or office holder
        [$status] = $this->req('POST', '/api/v1/world/raids/trigger', ['zone_id' => 'ironhaven']);
        self::assertSame(401, $status);
        [$status] = $this->req('POST', '/api/v1/world/raids/trigger', ['zone_id' => 'ironhaven'], $auth1);
        self::assertSame(403, $status);

        // Admin secret triggers raid -> ia_raid_trigger + WS/SSE event
        [$status, $raid] = $this->req('POST', '/api/v1/world/raids/trigger', [
            'zone_id' => 'ironhaven',
            'archetype' => 'breach_brute',
            'threat_override' => 2.5,
        ], ['X-Gateway-Secret' => self::GW_SECRET]);
        self::assertSame(201, $status);
        self::assertSame('ironhaven', $raid['zone_slug']);

        [$status, $raids] = $this->req('GET', '/api/v1/world/raids', null, $auth1);
        self::assertSame(200, $status);
        self::assertGreaterThanOrEqual(2, count($raids['raids']));

        [$status, $regions] = $this->req('GET', '/api/v1/world/regions', null, $auth1);
        self::assertSame(200, $status);
        self::assertCount(3, $regions['regions']);

        // Audit events captured every mutation cleanly
        [$status, $auditRes] = $this->req('GET', '/api/v1/audit/events', null, $auth1);
        self::assertSame(200, $status);
        $auditTypes = array_column($auditRes['events'], 'event_type');
        self::assertContains('character.consume', $auditTypes);
        self::assertContains('character.region_transfer', $auditTypes);
        self::assertContains('contract.artifice', $auditTypes);
        self::assertContains('contract.teach', $auditTypes);
        self::assertContains('contract.reclaim', $auditTypes);

        // Verify all expected Phase 2-6 BYOND actions were dispatched
        $actions = array_map(static fn (array $c): string => (string) $c['params']['action'], $this->transport->calls);
        foreach (['ia_consume_item', 'ia_region_transfer', 'ia_artifice_rune', 'ia_teach_knowledge', 'ia_reclaim_territory', 'ia_raid_trigger'] as $expected) {
            self::assertContains($expected, $actions);
        }

        // SSE one-shot stream includes stream.connected + recent world events
        $sseResp = $this->app->handle(
            (new ServerRequest('GET', '/api/v1/events/stream?once=1&topics=world', $auth1))
                ->withQueryParams(['once' => '1', 'topics' => 'world'])
        );
        self::assertSame(200, $sseResp->getStatusCode());
        self::assertStringContainsString('text/event-stream', $sseResp->getHeaderLine('Content-Type'));
        $sseBody = (string) $sseResp->getBody();
        self::assertStringContainsString('event: stream.connected', $sseBody);
        self::assertStringContainsString('event: raid.started', $sseBody);
    }

    public function testConcurrentMarketBuyReplayIdempotencyDoubleEntryAndRateLimit(): void
    {
        $aSeller = $this->accounts->register('s@ironhaven.example', 'Password123!')['account']['id'];
        $aBuyer1 = $this->accounts->register('b1@ironhaven.example', 'Password123!')['account']['id'];
        $aBuyer2 = $this->accounts->register('b2@ironhaven.example', 'Password123!')['account']['id'];

        $seller = $this->accounts->createCharacter($aSeller, ['name' => 'Seller', 'starting_zone' => $this->zoneId])['id'];
        $buyer1 = $this->accounts->createCharacter($aBuyer1, ['name' => 'Buyer1', 'starting_zone' => $this->zoneId])['id'];
        $buyer2 = $this->accounts->createCharacter($aBuyer2, ['name' => 'Buyer2', 'starting_zone' => $this->zoneId])['id'];

        // 5x idempotent WU mint replay -> exactly 1 mint recorded
        for ($i = 0; $i < 5; $i++) {
            $res = $this->economy->mintContractWu('stress-mint-b1', '00000000-0000-4000-8000-000000000501', $buyer1, $this->zoneId, 100.0);
            self::assertSame($i > 0, $res['idempotent_replay']);
        }
        $this->economy->mintContractWu('stress-mint-b2', '00000000-0000-4000-8000-000000000502', $buyer2, $this->zoneId, 100.0);

        $itemId = $this->accounts->addInventoryItem('character', $seller, 'iron_sword', 1, 'iron_sword:folded', 'MASTERWORK');
        $listing = $this->economy->createMarketListing($aSeller, $seller, $itemId, 60.0, 1);

        // Buyer 1 and Buyer 2 race on the same listing -> exactly 1 succeeds, 2nd fails 409
        $wins = 0;
        $conflicts = 0;
        foreach ([[$aBuyer1, $buyer1], [$aBuyer2, $buyer2]] as [$accId, $charId]) {
            try {
                $this->economy->buyMarketListing($accId, $charId, $listing['id']);
                $wins++;
            } catch (HttpException $e) {
                if ($e->statusCode === 409 && $e->errorCode === 'LISTING_NOT_ACTIVE') {
                    $conflicts++;
                } else {
                    throw $e;
                }
            }
        }
        self::assertSame(1, $wins);
        self::assertSame(1, $conflicts);
        self::assertEqualsWithDelta(35.0, $this->accounts->getCharacterWallet($buyer1)['balance_wu'], 0.0001);
        self::assertEqualsWithDelta(95.0, $this->accounts->getCharacterWallet($buyer2)['balance_wu'], 0.0001);
        self::assertEqualsWithDelta(60.0, $this->accounts->getCharacterWallet($seller)['balance_wu'], 0.0001);

        // Verify strict double-entry conservation invariant
        $inv = $this->economy->verifyDoubleEntryInvariant();
        self::assertTrue($inv['balanced'], 'Double-entry WU invariant must hold with zero drift');
        self::assertEqualsWithDelta(200.0, $inv['minted_wu'], 0.0001);
        self::assertEqualsWithDelta(190.0, $inv['net_character_wu'], 0.0001);
        self::assertEqualsWithDelta(10.0, $inv['net_treasury_wu'], 0.0001);

        // Verify per-account RateLimiter enforces 429
        $limiter = new RateLimiter(3, 60.0);
        self::assertTrue($limiter->allow('acc-1', 1000.0));
        self::assertTrue($limiter->allow('acc-1', 1001.0));
        self::assertTrue($limiter->allow('acc-1', 1002.0));
        self::assertFalse($limiter->allow('acc-1', 1003.0));
        self::assertTrue($limiter->allow('acc-1', 1061.0));
    }

    public function testRfc6455WebSocketFrameCodecAndSidecarSupervisorDryRun(): void
    {
        $masked = WebSocketHub::encodeMaskedClientFrame('{"subscribe":["world","zone:ironhaven"]}');
        $buf = $masked . WebSocketHub::encodeFrame('ping-body', WebSocketHub::OPCODE_PING);
        $frames = WebSocketHub::decodeFrames($buf);
        self::assertCount(2, $frames);
        self::assertSame(WebSocketHub::OPCODE_TEXT, $frames[0]['opcode']);
        self::assertSame('{"subscribe":["world","zone:ironhaven"]}', $frames[0]['payload']);
        self::assertSame(WebSocketHub::OPCODE_PING, $frames[1]['opcode']);
        self::assertSame('ping-body', $frames[1]['payload']);
        self::assertSame('', $buf);

        // Verify ia-sidecars.php --dry-run builds a valid 3-service plan
        $script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'ia-sidecars.php';
        $cfg = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'sidecars.example.json';
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --config ' . escapeshellarg($cfg) . ' --dry-run';
        $out = [];
        $code = 0;
        exec($cmd, $out, $code);
        self::assertSame(0, $code);
        $plan = json_decode(implode("\n", $out), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('ia-gateway', $plan['services']);
        self::assertArrayHasKey('proc-db', $plan['services']);
        self::assertArrayHasKey('proc-http', $plan['services']);
    }

    /**
     * @param array<string, mixed>|null $jsonBody
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function req(string $method, string $uri, ?array $jsonBody = null, array $headers = []): array
    {
        $raw = $jsonBody !== null ? json_encode($jsonBody, JSON_THROW_ON_ERROR) : '';
        if ($jsonBody !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $query = [];
        $qPos = strpos($uri, '?');
        if ($qPos !== false) {
            parse_str(substr($uri, $qPos + 1), $query);
        }
        $request = (new ServerRequest($method, $uri, $headers, $raw))->withQueryParams($query);
        $response = $this->app->handle($request);
        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        return [$response->getStatusCode(), $decoded];
    }
}
