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
use InAbsentia\Sidecar\Ledger\DiscoveryAndNationService;
use InAbsentia\Sidecar\Ledger\EconomyService;
use InAbsentia\Sidecar\Ledger\GovernanceService;
use InAbsentia\Sidecar\Ledger\KnowledgeService;
use InAbsentia\Sidecar\Ledger\WorldService;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\RateLimiter;
use InAbsentia\Sidecar\Security\Security;
use InAbsentia\Sidecar\Security\TokenService;
use InAbsentia\Sidecar\Tests\Support\MockTopicTransport;
use PDO;
use PHPUnit\Framework\TestCase;
use React\Http\Message\ServerRequest;

final class HttpApiPlaythroughTest extends TestCase
{
    private const JWT_SECRET = 'jwt-playthrough-secret-0123456789abcdef0123';
    private const GW_SECRET = 'gw-playthrough-secret-0123456789abcdef01234';
    private const WH_SECRET = 'wh-playthrough-secret-0123456789abcdef01234';

    private PDO $pdo;
    private GatewayApp $app;
    private AccountService $accounts;
    private string $zoneId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseFactory::inMemorySqlite();
        (new MigrationRunner($this->pdo, dirname(__DIR__) . '/migrations'))->runPending();
        $gamedata = new GameDataLoader(dirname(__DIR__, 2) . '/data/gamedata');
        $tokens = new TokenService(self::JWT_SECRET);
        $wsHub = new WebSocketHub();
        $transport = new MockTopicTransport();
        $topicClient = new TopicClient('127.0.0.1', 7777, 'ia_gateway', 'token-0123456789abcdef0123456789abcd', $transport);

        $audit = new AuditService($this->pdo);
        $this->accounts = new AccountService($this->pdo, $tokens, $gamedata, self::GW_SECRET);
        $economy = new EconomyService($this->pdo, $this->accounts, $topicClient, $audit, $gamedata);
        $governance = new GovernanceService($this->pdo, $this->accounts, $wsHub, $topicClient, $audit);
        $contracts = new ContractService($this->pdo, $this->accounts, $gamedata, $wsHub, $topicClient, $economy);
        $knowledge = new KnowledgeService($gamedata, $this->accounts);
        $world = new WorldService($this->pdo, $gamedata);
        $this->zoneId = $world->seedDefaultWorldIfEmpty();
        $nation = new DiscoveryAndNationService($this->pdo, $this->accounts, $world, $gamedata, $wsHub, $topicClient, $audit);
        $nation->seedGreatWorksIfEmpty();
        $worldEvents = new WorldEventReceiver(self::WH_SECRET, $this->accounts, $economy, $contracts, $world, $wsHub, $nation);

        $this->app = new GatewayApp(
            $this->accounts,
            $economy,
            $governance,
            $contracts,
            $knowledge,
            $world,
            $worldEvents,
            $tokens,
            $gamedata,
            $wsHub,
            new RateLimiter(500, 60.0),
            $topicClient,
            audit: $audit,
            gatewaySecret: self::GW_SECRET,
            nation: $nation,
        );
    }

    public function testFullScriptedHttpApiPlaythrough(): void
    {
        // 1. Health & fail-closed auth checks
        [$status, $health] = $this->req('GET', '/api/v1/health');
        self::assertSame(200, $status);
        self::assertTrue($health['ok']);
        self::assertArrayHasKey('server_time', $health);

        [$status] = $this->req('GET', '/api/v1/account');
        self::assertSame(401, $status);

        [$status] = $this->req('GET', '/api/v1/account', null, ['Authorization' => 'Bearer not.a.valid.jwt']);
        self::assertSame(401, $status);

        // 2. Discord Exchange -> JWT -> Personal API Key (read-only scope fails closed on POST!)
        [$status, $ex] = $this->req('POST', '/api/v1/auth/discord-exchange', [
            'discord_id' => '987654321012345678',
            'byond_ckey' => 'IronMaster',
        ], ['X-Gateway-Secret' => self::GW_SECRET]);
        self::assertSame(200, $status);
        $jwt = $ex['token'];
        $authHeaders = ['Authorization' => 'Bearer ' . $jwt];

        [$status, $roKey] = $this->req('POST', '/api/v1/auth/api-keys', ['name' => 'readonly-dash', 'scopes' => ['read']], $authHeaders);
        self::assertSame(201, $status);

        [$status] = $this->req('GET', '/api/v1/account/skillpoints', null, ['X-API-Key' => $roKey['api_key']]);
        self::assertSame(200, $status);

        [$status] = $this->req('POST', '/api/v1/characters', ['name' => 'Blocked'], ['X-API-Key' => $roKey['api_key']]);
        self::assertSame(403, $status);

        // 3. Create Character 1 via JWT
        [$status, $char1] = $this->req('POST', '/api/v1/characters', [
            'name' => 'Garrick',
            'species' => 'human',
            'base_stats' => ['str' => 12, 'dex' => 10, 'con' => 10, 'int' => 11, 'wis' => 9, 'cha' => 8],
            'starting_zone' => 'ironhaven',
        ], $authHeaders);
        self::assertSame(201, $status);
        $c1 = $char1['id'];

        // 4. Browse Knowledge & World/Chalice/Raids
        [$status, $know] = $this->req('GET', '/api/v1/knowledge/iron_sword?character_id=' . $c1, null, $authHeaders);
        self::assertSame(200, $status);
        self::assertSame('iron_sword', $know['id']);

        [$status, $paths] = $this->req('GET', '/api/v1/knowledge/iron_sword:folded/research-paths?character_id=' . $c1, null, $authHeaders);
        self::assertSame(200, $status);
        self::assertTrue($paths['paths']['deconstruction']['available']);

        [$status, $chalice] = $this->req('GET', '/api/v1/world/zones/ironhaven/chalice', null, $authHeaders);
        self::assertSame(200, $status);
        self::assertEqualsWithDelta(85.0, (float) $chalice['mana_charge'], 0.0001);

        [$status, $buildings] = $this->req('GET', '/api/v1/world/zones/ironhaven/buildings', null, $authHeaders);
        self::assertSame(200, $status);
        self::assertNotEmpty($buildings['buildings']);

        [$status, $stockpile] = $this->req('GET', '/api/v1/world/zones/ironhaven/stockpile', null, $authHeaders);
        self::assertSame(200, $status);
        self::assertNotEmpty($stockpile['stockpile']);

        [$status, $mana] = $this->req('GET', '/api/v1/world/zones/ironhaven/mana', null, $authHeaders);
        self::assertSame(200, $status);
        self::assertEqualsWithDelta(780.0, (float) $mana['mana_level'], 0.0001);

        [$status, $treasury] = $this->req('GET', '/api/v1/world/zones/ironhaven/treasury', null, $authHeaders);
        self::assertSame(200, $status);
        self::assertEqualsWithDelta(250.0, (float) $treasury['treasury_wu'], 0.0001);

        [$status, $raid] = $this->req('GET', '/api/v1/world/raids/next', null, $authHeaders);
        self::assertSame(200, $status);
        self::assertSame('scheduled', $raid['raid']['status']);

        // 5. Contract create -> pause -> resume -> contribute -> trial -> webhook completion -> WU mint
        [$status, $contract] = $this->req('POST', '/api/v1/contracts', [
            'character_id' => $c1,
            'type' => 'CRAFT',
            'knowledge_variant' => 'iron_sword:cast',
            'quantity' => 1,
            'contribution_mode' => 'OPEN',
            'location' => ['zone_id' => $this->zoneId],
        ], $authHeaders);
        self::assertSame(201, $status);
        $cid = $contract['id'];

        [$status, $paused] = $this->req('PATCH', '/api/v1/contracts/' . $cid, ['action' => 'pause'], $authHeaders);
        self::assertSame(200, $status);
        self::assertSame('PAUSED', $paused['status']);

        [$status, $resumed] = $this->req('PATCH', '/api/v1/contracts/' . $cid, ['action' => 'resume'], $authHeaders);
        self::assertSame(200, $status);
        self::assertSame('ACTIVE', $resumed['status']);

        [$status, $trial] = $this->req('POST', '/api/v1/contracts/' . $cid . '/trial', [
            'character_id' => $c1,
            'parameters' => ['temperature' => 'white_hot', 'technique' => 'fold_weld'],
        ], $authHeaders);
        self::assertSame(200, $status);
        self::assertArrayHasKey('trial_id', $trial);

        // Complete via signed webhook to mint 40 WU + crafted sword
        $whBody = json_encode([
            'event' => 'contract.completed',
            'idempotency_key' => 'playthrough:' . $cid,
            'payload' => [
                'id' => $cid,
                'owner_id' => $c1,
                'zone_id' => $this->zoneId,
                'effort_invested' => 80.0,
                'wu_total' => 40.0,
                'contributors' => [['character_id' => $c1, 'wu_generated' => 40.0, 'effort_invested' => 80.0]],
                'items_created' => [
                    ['owner_id' => $c1, 'item_type' => 'iron_sword', 'item_subtype' => 'iron_sword:cast', 'quality' => 'FINE', 'quantity' => 1],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        [$status, $whRes] = $this->reqRaw('POST', '/internal/world-events', $whBody, [
            'X-Webhook-Signature' => 'sha256=' . Security::signHmac($whBody, self::WH_SECRET),
        ]);
        self::assertSame(200, $status);
        self::assertTrue($whRes['ok']);

        // 6. Second player registers, buys listed sword, receives transfer
        [$status, $p2] = $this->req('POST', '/api/v1/auth/register', ['email' => 'p2@ironhaven.example', 'password' => 'SecretPass123!']);
        self::assertSame(201, $status);
        $p2Headers = ['Authorization' => 'Bearer ' . $p2['token']];
        [$status, $char2] = $this->req('POST', '/api/v1/characters', ['name' => 'Lyra', 'starting_zone' => 'ironhaven'], $p2Headers);
        self::assertSame(201, $status);
        $c2 = $char2['id'];

        // Transfer 20 WU from Garrick (38 WU) to Lyra
        [$status] = $this->req('POST', '/api/v1/transfers', [
            'from_character_id' => $c1,
            'to_character_id' => $c2,
            'amount_wu' => 20.0,
            'reason' => 'trade_advance',
        ], $authHeaders);
        self::assertSame(201, $status);

        // Garrick lists sword for 15 WU -> Lyra buys it
        [$status, $inv] = $this->req('GET', '/api/v1/characters/' . $c1 . '/inventory', null, $authHeaders);
        self::assertSame(200, $status);
        $swordId = $inv['items'][0]['id'];

        [$status, $listing] = $this->req('POST', '/api/v1/market/listings', [
            'character_id' => $c1,
            'item_id' => $swordId,
            'price_wu' => 15.0,
            'quantity' => 1,
        ], $authHeaders);
        self::assertSame(201, $status);

        [$status, $buy] = $this->req('POST', '/api/v1/market/buy', [
            'character_id' => $c2,
            'listing_id' => $listing['id'],
        ], $p2Headers);
        self::assertSame(200, $status);
        self::assertSame('sold', $buy['listing']['status']);

        [$status, $stats] = $this->req('GET', '/api/v1/economy/stats', null, $authHeaders);
        self::assertSame(200, $status);
        self::assertEqualsWithDelta(38.0, (float) $stats['circulating_wu'], 0.0001);

        // Refresh JWT & WebSocket 101 handshake
        [$status, $refreshed] = $this->req('POST', '/api/v1/auth/refresh', null, $authHeaders);
        self::assertSame(200, $status);
        self::assertNotEmpty($refreshed['token']);

        $wsReq = new ServerRequest('GET', '/api/v1/ws', array_merge($authHeaders, [
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Key' => base64_encode('0123456789abcdef'),
        ]));
        $wsResp = $this->app->handle($wsReq);
        self::assertSame(101, $wsResp->getStatusCode());
        self::assertNotEmpty($wsResp->getHeaderLine('Sec-WebSocket-Accept'));

        // 7. Governance election vote & retirement
        [$status, $elections] = $this->req('GET', '/api/v1/governance/elections', null, $authHeaders);
        self::assertSame(200, $status);
        [$status, $voted] = $this->req('POST', '/api/v1/governance/elections/' . $elections['elections'][0]['id'] . '/vote', [
            'character_id' => $c1,
            'candidate_id' => $c1,
        ], $authHeaders);
        self::assertSame(200, $status);
        self::assertSame(1, $voted['tally'][$c1]);

        [$status, $retired] = $this->req('DELETE', '/api/v1/characters/' . $c1, null, $authHeaders);
        self::assertSame(200, $status);
        self::assertSame('retired', $retired['status']);
    }

    public function testOpenApiSpecMatchesEveryRouterRoute(): void
    {
        $yaml = file_get_contents(dirname(__DIR__) . '/openapi.yaml');
        self::assertIsString($yaml);

        $openapiRoutes = [];
        $currentPath = null;
        foreach (preg_split('/\R/', $yaml) ?: [] as $line) {
            if (preg_match('/^\s{2}(\/api\/v1\/[^\s:]+):\s*$/', $line, $m) === 1) {
                $currentPath = $m[1];
                continue;
            }
            if ($currentPath !== null && preg_match('/^\s{4}(get|post|patch|put|delete):\s*$/', $line, $m) === 1) {
                $openapiRoutes[] = strtoupper($m[1]) . ' ' . $currentPath;
            }
        }
        sort($openapiRoutes);

        $routerRoutes = [];
        foreach ($this->app->router()->listRoutes() as $r) {
            $routerRoutes[] = $r['method'] . ' ' . $r['pattern'];
        }
        sort($routerRoutes);

        self::assertSame($routerRoutes, $openapiRoutes, 'openapi.yaml paths/methods must match Router.php 1:1');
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

        return $this->reqRaw($method, $uri, $raw, $headers);
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function reqRaw(string $method, string $uri, string $rawBody, array $headers = []): array
    {
        $query = [];
        $qPos = strpos($uri, '?');
        if ($qPos !== false) {
            parse_str(substr($uri, $qPos + 1), $query);
        }
        $request = (new ServerRequest($method, $uri, $headers, $rawBody))->withQueryParams($query);
        $response = $this->app->handle($request);
        $decoded = json_decode((string) $response->getBody(), true) ?: [];

        return [$response->getStatusCode(), $decoded];
    }
}
