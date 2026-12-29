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

final class WavesAToDTest extends TestCase
{
    private const JWT_SECRET = 'jwt-wad-secret-0123456789abcdef01234567890';
    private const GW_SECRET = 'gw-wad-secret-0123456789abcdef012345678901';
    private const WH_SECRET = 'wh-wad-secret-0123456789abcdef012345678901';

    private PDO $pdo;
    private AccountService $accounts;
    private EconomyService $economy;
    private GovernanceService $governance;
    private DiscoveryAndNationService $nation;
    private MockTopicTransport $transport;
    private GatewayApp $app;
    private string $zoneId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseFactory::inMemorySqlite();
        (new MigrationRunner($this->pdo, dirname(__DIR__) . '/migrations'))->runPending();
        $gamedata = new GameDataLoader(dirname(__DIR__, 2) . '/data/gamedata');
        $tokens = new TokenService(self::JWT_SECRET);
        $wsHub = new WebSocketHub();
        $audit = new AuditService($this->pdo);
        $this->transport = new MockTopicTransport();
        $topicClient = new TopicClient('127.0.0.1', 7777, 'ia_gateway', 'token-0123456789abcdef0123456789abcd', $this->transport);

        $this->accounts = new AccountService($this->pdo, $tokens, $gamedata, self::GW_SECRET);
        $this->economy = new EconomyService($this->pdo, $this->accounts, $topicClient, $audit, $gamedata);
        $this->governance = new GovernanceService($this->pdo, $this->accounts, $wsHub, $topicClient, $audit);
        $contracts = new ContractService($this->pdo, $this->accounts, $gamedata, $wsHub, $topicClient, $this->economy);
        $knowledge = new KnowledgeService($gamedata, $this->accounts);
        $world = new WorldService($this->pdo, $gamedata);
        $this->zoneId = $world->seedDefaultWorldIfEmpty();
        $this->nation = new DiscoveryAndNationService($this->pdo, $this->accounts, $world, $gamedata, $wsHub, $topicClient, $audit);
        $this->nation->seedGreatWorksIfEmpty();
        $worldEvents = new WorldEventReceiver(self::WH_SECRET, $this->accounts, $this->economy, $contracts, $world, $wsHub, $this->nation);

        $this->app = new GatewayApp(
            $this->accounts,
            $this->economy,
            $this->governance,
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
            nation: $this->nation,
        );
    }

    public function testZeroXpRetirementExploitBlockedAndProgressivePrestigeCurve(): void
    {
        $reg = $this->accounts->register('farmer@ironhaven.example', 'Password123!');
        $auth = ['Authorization' => 'Bearer ' . $reg['token']];
        $accId = $reg['account']['id'];

        // Create free starter & immediately retire with 0 WU -> MUST yield 0 SP and 0 prestige!
        [$code, $c1] = $this->req('POST', '/api/v1/characters', ['name' => 'ExploitAlt', 'starting_zone' => 'ironhaven'], $auth);
        self::assertSame(201, $code);
        [$code, $ret1] = $this->req('DELETE', "/api/v1/characters/{$c1['id']}", null, $auth);
        self::assertSame(200, $code);
        self::assertSame(0, $ret1['skillpoints_earned'], '0-WU retirement must NOT farm skillpoints');
        self::assertSame(0, $ret1['prestige_earned'], '0-WU retirement must NOT farm prestige');
        self::assertSame(0, $ret1['skillpoints']['banked']);

        // Create veteran, earn 300 WU + 125 expertise -> earns progressive SP via floor(sqrt(prestige/25))
        [$code, $c2] = $this->req('POST', '/api/v1/characters', ['name' => 'TrueVeteran', 'starting_zone' => 'ironhaven'], $auth);
        self::assertSame(201, $code);
        $this->economy->mintContractWu('vet-mint-300', '00000000-0000-4000-8000-00000000a001', $c2['id'], $this->zoneId, 300.0);
        $this->accounts->addCharacterExpertise($c2['id'], 'smithing', 125.0);

        [$code, $ret2] = $this->req('DELETE', "/api/v1/characters/{$c2['id']}", null, $auth);
        self::assertSame(200, $code);
        // prestige = floor(300/4) + 125 = 200 -> floor(sqrt(200/25)) = floor(sqrt(8)) = 2 SP
        self::assertSame(200, $ret2['prestige_earned']);
        self::assertSame(2, $ret2['skillpoints_earned']);
        self::assertSame(2, $ret2['skillpoints']['banked']);
    }

    public function testGovernanceVoterGateNominationCloseOfficeSyncAndTreasuryBounty(): void
    {
        $rAlt = $this->accounts->register('alt@ironhaven.example', 'Password123!');
        $rVet = $this->accounts->register('veteran@ironhaven.example', 'Password123!');
        $authAlt = ['Authorization' => 'Bearer ' . $rAlt['token']];
        $authVet = ['Authorization' => 'Bearer ' . $rVet['token']];

        $alt = $this->accounts->createCharacter($rAlt['account']['id'], ['name' => 'FreshAlt', 'starting_zone' => 'ironhaven'])['id'];
        $vet = $this->accounts->createCharacter($rVet['account']['id'], ['name' => 'CivicVet', 'starting_zone' => 'ironhaven'])['id'];

        $elections = $this->governance->listElections($this->zoneId);
        $elId = $elections[0]['id'];

        // Alt with 0 WU cannot vote -> 422 INSUFFICIENT_CIVIC_WU
        [$code, $err] = $this->req('POST', "/api/v1/governance/elections/{$elId}/vote", [
            'character_id' => $alt,
            'candidate_id' => $vet,
        ], $authAlt);
        self::assertSame(422, $code);
        self::assertSame('INSUFFICIENT_CIVIC_WU', $err['error']);

        // Veteran earns 40 WU + prestige >= 40 -> nominates, votes, and wins closed election!
        $this->economy->mintContractWu('vet-vote-wu', '00000000-0000-4000-8000-00000000a002', $vet, $this->zoneId, 40.0);
        $this->pdo->prepare('UPDATE accounts SET prestige = 60 WHERE id = :id')->execute(['id' => $rVet['account']['id']]);

        [$code, $nom] = $this->req('POST', "/api/v1/governance/elections/{$elId}/nominate", ['character_id' => $vet], $authVet);
        self::assertSame(200, $code);
        self::assertContains($vet, $nom['candidates']);

        [$code, $vote] = $this->req('POST', "/api/v1/governance/elections/{$elId}/vote", [
            'character_id' => $vet,
            'candidate_id' => $vet,
        ], $authVet);
        self::assertSame(200, $code);
        self::assertSame(1, $vote['tally'][$vet]);

        // Close election via admin gateway secret -> installs winner + calls ia_office_buffs_sync + logs Chronicle
        [$code, $closed] = $this->req('POST', "/api/v1/governance/elections/{$elId}/close", [], ['X-Gateway-Secret' => self::GW_SECRET]);
        self::assertSame(200, $code);
        self::assertSame($vet, $closed['winner_character_id']);

        $actions = array_map(static fn (array $c): string => (string) $c['params']['action'], $this->transport->calls);
        self::assertContains('ia_office_buffs_sync', $actions);

        // Office holder posts a 25 WU Treasury bounty -> alt claims it (ACID treasury debit -> wallet credit)
        [$code, $bounty] = $this->req('POST', '/api/v1/governance/bounties', [
            'character_id' => $vet,
            'zone_id' => 'ironhaven',
            'title' => 'Refill Town Hall Chalice',
            'reward_wu' => 25.0,
            'target_contract_type' => 'CHANNEL_CHALICE',
        ], $authVet);
        self::assertSame(201, $code);

        [$code, $claim] = $this->req('POST', "/api/v1/governance/bounties/{$bounty['id']}/claim", [
            'character_id' => $alt,
            'evidence' => ['contract_id' => 'demo'],
        ], $authAlt);
        self::assertSame(200, $code);
        self::assertEqualsWithDelta(25.0, (float) $claim['amount_wu'], 0.0001);
        self::assertEqualsWithDelta(25.0, $this->accounts->getCharacterWallet($alt)['balance_wu'], 0.0001);

        // Second claim on same bounty -> 409 BOUNTY_NOT_OPEN
        [$code] = $this->req('POST', "/api/v1/governance/bounties/{$bounty['id']}/claim", ['character_id' => $vet], $authVet);
        self::assertSame(409, $code);

        // Double-entry invariant holds with zero drift!
        self::assertTrue($this->economy->verifyDoubleEntryInvariant()['balanced']);
    }

    public function testEscrowedWagesCommissionsStandingOrdersEquipAndArmory(): void
    {
        $r1 = $this->accounts->register('owner@ironhaven.example', 'Password123!');
        $r2 = $this->accounts->register('helper@ironhaven.example', 'Password123!');
        $auth1 = ['Authorization' => 'Bearer ' . $r1['token']];
        $auth2 = ['Authorization' => 'Bearer ' . $r2['token']];

        $owner = $this->accounts->createCharacter($r1['account']['id'], ['name' => 'Owner', 'starting_zone' => 'ironhaven'])['id'];
        $helper = $this->accounts->createCharacter($r2['account']['id'], ['name' => 'Helper', 'starting_zone' => 'ironhaven'])['id'];
        $this->economy->mintContractWu('owner-seed-wu', '00000000-0000-4000-8000-00000000a003', $owner, $this->zoneId, 200.0);

        // Standing Orders GET/PUT + Equip + Armory Donate
        [$code, $so] = $this->req('PUT', "/api/v1/characters/{$owner}/standing-orders", [
            'priority_list' => ['REPAIR', 'CHALICE', 'REST'],
            'rest_stamina_threshold' => 30,
            'miasma_retreat_threshold' => 0.55,
        ], $auth1);
        self::assertSame(200, $code);
        self::assertSame(['REPAIR', 'CHALICE', 'REST'], $so['priority_list']);

        [$code, $eq] = $this->req('POST', "/api/v1/characters/{$owner}/equip", ['item_id' => 'smith_hammer'], $auth1);
        self::assertSame(200, $code);
        self::assertSame('tool', $eq['slot']);

        [$code, $arm] = $this->req('POST', '/api/v1/world/zones/ironhaven/armory', [
            'character_id' => $owner,
            'item_id' => 'ward_lantern',
            'item_type' => 'ward_lantern',
            'quality' => 'SUPERIOR',
            'minuteman_opt_in' => true,
        ], $auth1);
        self::assertSame(201, $code);
        self::assertGreaterThan(0.0, (float) $arm['defense_rating']);
        self::assertSame(1, $arm['minutemen_count']);

        // Escrowed Wage Contract: 30 WU pool distributed 2:1 (20 WU helper, 10 WU owner) on completion!
        [$code, $contract] = $this->req('POST', '/api/v1/contracts', [
            'character_id' => $owner,
            'type' => 'CRAFT',
            'knowledge_variant' => 'iron_ingot:smelt',
            'contribution_mode' => 'OPEN',
            'wage_pool_wu' => 30.0,
            'location' => ['zone_id' => 'ironhaven'],
        ], $auth1);
        self::assertSame(201, $code);
        self::assertEqualsWithDelta(30.0, (float) $contract['wage_escrow']['total_wu'], 0.0001);

        $whBody = json_encode([
            'event' => 'contract.completed',
            'idempotency_key' => 'wage-complete:' . $contract['id'],
            'payload' => [
                'id' => $contract['id'],
                'owner_id' => $owner,
                'zone_id' => 'ironhaven',
                'effort_invested' => 90.0,
                'contributors' => [
                    ['character_id' => $owner, 'effort_invested' => 30.0, 'wu_generated' => 0.0],
                    ['character_id' => $helper, 'effort_invested' => 60.0, 'wu_generated' => 0.0],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        [$code, $whRes] = $this->reqRaw('POST', '/internal/world-events', $whBody, [
            'X-Webhook-Signature' => 'sha256=' . Security::signHmac($whBody, self::WH_SECRET),
        ]);
        self::assertSame(200, $code);
        self::assertCount(2, $whRes['wage_payouts']);
        self::assertEqualsWithDelta(20.0, $this->accounts->getCharacterWallet($helper)['balance_wu'], 0.0001);

        // Commission Buy Order requiring SUPERIOR iron_sword with rune_sharpness
        [$code, $comm] = $this->req('POST', '/api/v1/market/commissions', [
            'character_id' => $owner,
            'item_type' => 'iron_sword',
            'min_quality' => 'SUPERIOR',
            'required_rune' => 'rune_sharpness',
            'reward_wu' => 50.0,
        ], $auth1);
        self::assertSame(201, $code);

        // Low-quality sword rejected (422 QUALITY_TOO_LOW)
        $crudeSword = $this->accounts->addInventoryItem('character', $helper, 'iron_sword', 1, 'iron_sword:cast', 'COMMON');
        [$code, $qErr] = $this->req('POST', "/api/v1/market/commissions/{$comm['id']}/fulfill", [
            'character_id' => $helper,
            'item_id' => $crudeSword,
        ], $auth2);
        self::assertSame(422, $code);
        self::assertSame('QUALITY_TOO_LOW', $qErr['error']);

        // SUPERIOR sword with rune_sharpness fulfills commission atomically!
        $masterSword = $this->accounts->addInventoryItem('character', $helper, 'iron_sword', 1, 'iron_sword:folded', 'SUPERIOR', ['runes' => ['rune_sharpness']]);
        [$code, $filled] = $this->req('POST', "/api/v1/market/commissions/{$comm['id']}/fulfill", [
            'character_id' => $helper,
            'item_id' => $masterSword,
        ], $auth2);
        self::assertSame(200, $code);
        self::assertSame('fulfilled', $filled['commission']['status']);
        self::assertEqualsWithDelta(70.0, $this->accounts->getCharacterWallet($helper)['balance_wu'], 0.0001);

        self::assertTrue($this->economy->verifyDoubleEntryInvariant()['balanced']);
    }

    public function testSecretRedactionRuinsGreatWorksFrontierRingsAndChronicleMarkdown(): void
    {
        $r1 = $this->accounts->register('explorer@ironhaven.example', 'Password123!');
        $r2 = $this->accounts->register('other@ironhaven.example', 'Password123!');
        $auth1 = ['Authorization' => 'Bearer ' . $r1['token']];
        $auth2 = ['Authorization' => 'Bearer ' . $r2['token']];

        $char1 = $this->accounts->createCharacter($r1['account']['id'], ['name' => 'Explorer', 'starting_zone' => 'ironhaven'])['id'];

        // 1. Undiscovered secrets MUST NOT leak in /gamedata/* or /knowledge!
        foreach (['recipes', 'runes', 'species', 'research-materials'] as $cat) {
            [$code, $res] = $this->req('GET', "/api/v1/gamedata/{$cat}", null, $auth1);
            self::assertSame(200, $code);
            self::assertGreaterThan(0, (int) $res['redacted_secret_count'], "Catalog {$cat} must redact secret entries");
            $rawJson = json_encode($res, JSON_THROW_ON_ERROR);
            foreach ([
                'iron_sword:ichor_folded',
                'mithril_blade:ley_quenched',
                'beacon_of_the_watch',
                'artisans_tempo',
                'cinderborn',
                'ley_touched',
                'lost_research:soul_weaving',
                'hidden_solution',
            ] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $rawJson, "Undiscovered secret '{$forbidden}' leaked in /gamedata/{$cat}!");
            }
        }

        [$code, $know] = $this->req('GET', '/api/v1/knowledge', null, $auth1);
        self::assertSame(200, $code);
        self::assertGreaterThan(0, (int) $know['redacted_secret_count']);
        self::assertStringNotContainsString('iron_sword:ichor_folded', json_encode($know, JSON_THROW_ON_ERROR));

        // Direct lookup of undiscovered secret recipe returns 404
        [$code] = $this->req('GET', '/api/v1/knowledge/iron_sword:ichor_folded', null, $auth1);
        self::assertSame(404, $code);

        // Unlock secret recipe + secret species for Account 1 via signed webhooks -> visible to Account 1, STILL hidden from Account 2!
        $this->sendWebhook('research.secret_discovered', 'sec-1', [
            'account_id' => $r1['account']['id'],
            'character_id' => $char1,
            'secret_type' => 'recipe',
            'secret_id' => 'iron_sword:ichor_folded',
            'via' => 'SYNCRETIC_CRAFT',
        ]);
        $this->sendWebhook('legacy.species_unlocked', 'sp-1', [
            'account_id' => $r1['account']['id'],
            'character_id' => $char1,
            'species_id' => 'cinderborn',
            'deed_id' => 'cinderborn',
        ]);
        $this->sendWebhook('legacy.soul_echo', 'echo-1', [
            'account_id' => $r1['account']['id'],
            'character_id' => $char1,
            'name' => 'Elder Explorer',
            'discipline' => 'arcanism',
            'bonus' => 0.08,
        ]);
        $this->sendWebhook('world.heirloom_awakened', 'heir-1', [
            'item_id' => 'blade-001',
            'name' => 'Dawnbreaker',
            'forged_by' => 'Explorer',
            'quality' => 'MASTERWORK',
            'raids_defended' => 5,
        ]);

        [$code, $r1Recipes] = $this->req('GET', '/api/v1/gamedata/recipes', null, $auth1);
        self::assertSame(200, $code);
        self::assertArrayHasKey('iron_sword:ichor_folded', $r1Recipes['data']['recipes']);

        [$code, $r2Recipes] = $this->req('GET', '/api/v1/gamedata/recipes', null, $auth2);
        self::assertSame(200, $code);
        self::assertArrayNotHasKey('iron_sword:ichor_folded', $r2Recipes['data']['recipes']);

        // 2. Ruins, Anomalies, Excavate, Transmogrify, Soul Echoes, Heirlooms
        [$code, $ruins] = $this->req('GET', '/api/v1/world/zones/ironhaven/ruins', null, $auth1);
        self::assertSame(200, $code);
        self::assertNotEmpty($ruins['ruins']);

        [$code, $exc] = $this->req('POST', '/api/v1/contracts/excavate', [
            'character_id' => $char1,
            'zone_id' => 'ironhaven',
            'ruin_id' => 'sunken_guild_vault',
        ], $auth1);
        self::assertSame(201, $code);
        self::assertSame('EXCAVATE_RUIN', $exc['type']);

        [$code, $anoms] = $this->req('GET', '/api/v1/world/zones/ironhaven/anomalies', null, $auth1);
        self::assertSame(200, $code);
        self::assertArrayHasKey('anomalies', $anoms);

        [$code, $trans] = $this->req('POST', "/api/v1/characters/{$char1}/transmogrify", [
            'target_species' => 'cinderborn',
        ], $auth1);
        self::assertSame(201, $code);
        self::assertSame('cinderborn', $trans['target_species']);

        [$code, $echoes] = $this->req('GET', '/api/v1/account/soul-echoes', null, $auth1);
        self::assertSame(200, $code);
        self::assertCount(1, $echoes['soul_echoes']);

        [$code, $heirlooms] = $this->req('GET', '/api/v1/world/heirlooms', null, $auth1);
        self::assertSame(200, $code);
        self::assertCount(1, $heirlooms['heirlooms']);

        // 3. Great Works Fund (office holder) + Contribute + Procedural Frontier Ring 4 + Chronicle JSON & Markdown
        $offices = $this->governance->listOffices($this->zoneId);
        $this->pdo->prepare('UPDATE governance_offices SET holder_id = :cid WHERE id = :oid')
            ->execute(['cid' => $char1, 'oid' => $offices[0]['id']]);

        [$code, $funded] = $this->req('POST', '/api/v1/world/great-works/great_library/fund', [
            'character_id' => $char1,
            'zone_id' => 'ironhaven',
            'amount_wu' => 100.0,
        ], $auth1);
        self::assertSame(200, $code);
        self::assertEqualsWithDelta(100.0, (float) $funded['great_work']['treasury_wu_funded'], 0.0001);

        [$code, $contrib] = $this->req('POST', '/api/v1/world/great-works/great_library/contribute', [
            'character_id' => $char1,
            'effort' => 250.0,
        ], $auth1);
        self::assertSame(200, $code);
        self::assertEqualsWithDelta(250.0, (float) $contrib['great_work']['effort_invested'], 0.0001);

        [$code, $ring4] = $this->req('POST', '/api/v1/world/frontier-rings', ['character_id' => $char1, 'ring_number' => 4], $auth1);
        self::assertSame(201, $code);
        self::assertSame(4, $ring4['ring_number']);
        self::assertSame('frontier_ring_4', $ring4['slug']);

        [$code, $chronJson] = $this->req('GET', '/api/v1/world/chronicle', null, $auth1);
        self::assertSame(200, $code);
        self::assertGreaterThanOrEqual(3, count($chronJson['entries']));

        $mdResp = $this->app->handle(new ServerRequest('GET', '/api/v1/world/chronicle.md', $auth1));
        self::assertSame(200, $mdResp->getStatusCode());
        self::assertStringContainsString('text/markdown', $mdResp->getHeaderLine('Content-Type'));
        $mdBody = (string) $mdResp->getBody();
        self::assertStringContainsString('# The Living Chronicle of Ironhaven', $mdBody);
        self::assertStringContainsString('Dawnbreaker', $mdBody);
    }

    /** @param array<string, mixed> $payload */
    private function sendWebhook(string $event, string $key, array $payload): void
    {
        $raw = json_encode(['event' => $event, 'idempotency_key' => $key, 'payload' => $payload], JSON_THROW_ON_ERROR);
        [$code] = $this->reqRaw('POST', '/internal/world-events', $raw, [
            'X-Webhook-Signature' => 'sha256=' . Security::signHmac($raw, self::WH_SECRET),
        ]);
        self::assertSame(200, $code);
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
