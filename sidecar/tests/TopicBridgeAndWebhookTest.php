<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Tests;

use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Bridge\TopicException;
use InAbsentia\Sidecar\Bridge\WorldEventReceiver;
use InAbsentia\Sidecar\Database\DatabaseFactory;
use InAbsentia\Sidecar\Database\MigrationRunner;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Ledger\AccountService;
use InAbsentia\Sidecar\Ledger\ContractService;
use InAbsentia\Sidecar\Ledger\EconomyService;
use InAbsentia\Sidecar\Ledger\WorldService;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\HttpException;
use InAbsentia\Sidecar\Security\Security;
use InAbsentia\Sidecar\Security\TokenService;
use InAbsentia\Sidecar\Tests\Support\MockTopicTransport;
use PHPUnit\Framework\TestCase;
use React\Http\Message\ServerRequest;

final class TopicBridgeAndWebhookTest extends TestCase
{
    private const WEBHOOK_SECRET = 'webhook-test-secret-0123456789abcdef012345';

    public function testTopicClientSwiftPaddingAndCircuitBreakerLockoutGuard(): void
    {
        $transport = new MockTopicTransport(static fn (): array => [
            'ok' => false,
            'error' => 'unauthorized',
            'detail' => 'bad token',
        ]);
        $client = new TopicClient(
            '127.0.0.1',
            7777,
            'ia_gateway',
            'bad-token-0123456789abcdef0123456789',
            $transport,
            maxAuthFailuresBeforeTrip: 3,
        );

        for ($i = 0; $i < 3; $i++) {
            try {
                $client->status();
                self::fail('Expected unauthorized');
            } catch (TopicException $e) {
                self::assertSame('unauthorized', $e->errorCode);
            }
        }

        // 4th attempt MUST be short-circuited locally before hitting BYOND's 5-failure lockout!
        self::assertTrue($client->isCircuitOpen());
        try {
            $client->status();
            self::fail('Expected circuit_breaker_open');
        } catch (TopicException $e) {
            self::assertSame('circuit_breaker_open', $e->errorCode);
        }
        self::assertCount(3, $transport->calls);

        // Verify BYOND DM native integer boolean `{"ok": 1, ...}` is accepted cleanly after reset
        $client->resetCircuit();
        $transport->setResponder(static fn (): array => ['ok' => 1, 'action' => 'ia_status', 'result' => ['world' => 'ironhaven']]);
        self::assertSame(['world' => 'ironhaven'], $client->status());
    }

    public function testMockedTopicContractRoundTripsAndHmacWebhookFanout(): void
    {
        $pdo = DatabaseFactory::inMemorySqlite();
        (new MigrationRunner($pdo, dirname(__DIR__) . '/migrations'))->runPending();
        $gamedata = new GameDataLoader(dirname(__DIR__, 2) . '/data/gamedata');
        $tokens = new TokenService('jwt-test-secret-0123456789abcdef0123456789');
        $wsHub = new WebSocketHub();

        $receivedWs = [];
        $wsHub->register('sub-1', static function (array $env) use (&$receivedWs): void {
            $receivedWs[] = $env;
        }, ['world']);

        $transport = new MockTopicTransport(static function (string $action, array $args): array {
            if ($action === 'ia_research_trial') {
                return [
                    'ok' => true,
                    'action' => $action,
                    'result' => [
                        'trial_id' => '00000000-0000-4000-8000-000000000777',
                        'materials_consumed' => [['item' => 'iron_ingot', 'quantity' => 1]],
                        'research_materials_produced' => [['material' => 'technique_research:fold_forging', 'quantity' => 1]],
                        'observations' => ['Luminous grain bands observed at white-hot weld.'],
                    ],
                ];
            }

            return [
                'ok' => true,
                'action' => $action,
                'result' => array_merge(['status' => 'ACTIVE'], $args),
            ];
        });

        $topicClient = new TopicClient('127.0.0.1', 7777, 'ia_gateway', 'token-0123456789abcdef0123456789abcd', $transport);
        $accounts = new AccountService($pdo, $tokens, $gamedata, 'gateway-test-secret-0123456789abcdef012345');
        $economy = new EconomyService($pdo, $accounts);
        $world = new WorldService($pdo, $gamedata);
        $zoneId = $world->seedDefaultWorldIfEmpty();
        $contracts = new ContractService($pdo, $accounts, $gamedata, $wsHub, $topicClient);
        $receiver = new WorldEventReceiver(self::WEBHOOK_SECRET, $accounts, $economy, $contracts, $world, $wsHub);

        $acc = $accounts->register('artisan@ironhaven.example', 'Password123!')['account'];
        $char = $accounts->createCharacter($acc['id'], ['name' => 'Artisan', 'starting_zone' => $zoneId]);
        $wsHub->subscribe('sub-1', ['character:' . $char['id'], 'zone:' . $zoneId]);

        $contract = $contracts->createContract($acc['id'], [
            'character_id' => $char['id'],
            'type' => 'CRAFT',
            'knowledge_variant' => 'iron_sword:cast',
            'quantity' => 1,
            'contribution_mode' => 'OPEN',
            'location' => ['zone_id' => $zoneId],
        ]);
        self::assertSame('ACTIVE', $contract['status']);
        self::assertSame('1', $transport->calls[0]['params']['swift']);
        self::assertSame('ia_contract_create', $transport->calls[0]['params']['action']);

        $paused = $contracts->pauseOrResumeContract($acc['id'], $contract['id'], 'pause');
        self::assertSame('PAUSED', $paused['status']);
        $resumed = $contracts->pauseOrResumeContract($acc['id'], $contract['id'], 'resume');
        self::assertSame('ACTIVE', $resumed['status']);

        $trial = $contracts->submitResearchTrial($acc['id'], $contract['id'], $char['id'], ['temperature' => 'white_hot']);
        self::assertSame('00000000-0000-4000-8000-000000000777', $trial['trial_id']);
        self::assertCount(1, $accounts->getResearchJournal($char['id']));

        // Webhook fails closed with bad signature
        $badReq = new ServerRequest('POST', '/internal/world-events', ['X-Webhook-Signature' => 'sha256=deadbeef'], '{}');
        try {
            $receiver->handleRequest($badReq);
            self::fail('Expected 401');
        } catch (HttpException $e) {
            self::assertSame(401, $e->statusCode);
        }

        // Valid HMAC-signed contract.completed webhook mints WU + passive drop + fans out WS
        $body = json_encode([
            'event' => 'contract.completed',
            'idempotency_key' => 'complete:' . $contract['id'],
            'payload' => [
                'id' => $contract['id'],
                'owner_id' => $char['id'],
                'zone_id' => $zoneId,
                'effort_invested' => 80.0,
                'wu_total' => 20.0,
                'contributors' => [[
                    'character_id' => $char['id'],
                    'status' => 'ACTIVE',
                    'effort_invested' => 80.0,
                    'wu_generated' => 20.0,
                    'expertise_gained' => ['smithing' => 4.5],
                ]],
                'items_created' => [
                    ['owner_id' => $char['id'], 'item_type' => 'iron_sword', 'item_subtype' => 'iron_sword:cast', 'quality' => 'FINE', 'quantity' => 1],
                    ['owner_id' => $char['id'], 'item_type' => 'research_material', 'item_subtype' => 'material_research:iron_metallurgy', 'quantity' => 1],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $sig = 'sha256=' . Security::signHmac($body, self::WEBHOOK_SECRET);
        $goodReq = new ServerRequest('POST', '/internal/world-events', ['X-Webhook-Signature' => $sig], $body);
        $res1 = $receiver->handleRequest($goodReq);
        self::assertTrue($res1['ok']);
        self::assertFalse($res1['idempotent_replay']);

        // Replay is strictly idempotent
        $res2 = $receiver->handleRequest($goodReq);
        self::assertTrue($res2['idempotent_replay']);
        self::assertSame(19.0, $accounts->getCharacterWallet($char['id'])['balance_wu']);
        self::assertSame(4.5, $accounts->getCharacterExpertise($char['id'])['smithing']);

        $eventNames = array_column($receivedWs, 'event');
        self::assertContains('contract.started', $eventNames);
        self::assertContains('contract.completed', $eventNames);
        self::assertContains('contract.research_material_drop', $eventNames);
    }

    public function testExactByondEmittedWebhookPayloadsAndNoDoubleMint(): void
    {
        $pdo = DatabaseFactory::inMemorySqlite();
        (new MigrationRunner($pdo, dirname(__DIR__) . '/migrations'))->runPending();
        $gamedata = new GameDataLoader(dirname(__DIR__, 2) . '/data/gamedata');
        $tokens = new TokenService('jwt-test-secret-0123456789abcdef0123456789');
        $wsHub = new WebSocketHub();
        $accounts = new AccountService($pdo, $tokens, $gamedata, 'gateway-test-secret-0123456789abcdef012345');
        $economy = new EconomyService($pdo, $accounts);
        $world = new WorldService($pdo, $gamedata);
        $zoneId = $world->seedDefaultWorldIfEmpty();
        $contracts = new ContractService($pdo, $accounts, $gamedata, $wsHub);
        $receiver = new WorldEventReceiver(self::WEBHOOK_SECRET, $accounts, $economy, $contracts, $world, $wsHub);

        $acc = $accounts->register('byond-smith@ironhaven.example', 'Password123!')['account'];
        $char = $accounts->createCharacter($acc['id'], ['name' => 'ByondSmith', 'starting_zone' => $zoneId]);
        $charId = $char['id'];
        $byondContractId = '00000000-0000-4000-8000-00000000c101';

        $sendSigned = static function (WorldEventReceiver $recv, array $envelope): array {
            $raw = json_encode($envelope, JSON_THROW_ON_ERROR);
            $sig = 'sha256=' . Security::signHmac($raw, self::WEBHOOK_SECRET);

            return $recv->handleRequest(new ServerRequest('POST', '/internal/world-events', ['X-Webhook-Signature' => $sig], $raw));
        };

        // 1. Exact BYOND contract.started snapshot (contract_id, owner_char_id, zone_id="ironhaven", char_id)
        $resStarted = $sendSigned($receiver, [
            'event' => 'contract.started',
            'idempotency_key' => 'contract_started:' . $byondContractId,
            'payload' => [
                'contract_id' => $byondContractId,
                'owner_char_id' => $charId,
                'zone_id' => 'ironhaven',
                'type' => 'CRAFT',
                'knowledge_variant' => 'iron_sword:cast',
                'commitment_category' => 'PHYSICAL_LABOR',
                'contribution_mode' => 'OWNER_ONLY',
                'status' => 'ACTIVE',
                'effort_required' => 80,
                'effort_invested' => 0,
                'drain_rate' => 1.0,
                'contributors' => [[
                    'char_id' => $charId,
                    'status' => 'ACTIVE',
                    'effort_invested' => 0,
                    'active_seconds' => 0,
                ]],
            ],
        ]);
        self::assertTrue($resStarted['ok']);
        self::assertSame($byondContractId, $contracts->getContract($byondContractId)['id']);
        self::assertSame($zoneId, $contracts->getContract($byondContractId)['zone_id']);

        // 2. Exact BYOND wu.mint emitted by distribute_wu() with wu_gross + idempotency_key "[id]:[cid]"
        $resMint = $sendSigned($receiver, [
            'event' => 'wu.mint',
            'idempotency_key' => $byondContractId . ':' . $charId,
            'payload' => [
                'contract_id' => $byondContractId,
                'character_id' => $charId,
                'zone_id' => 'ironhaven',
                'active_seconds' => 1200,
                'wu_gross' => 20.0,
                'wu_character' => 19.0,
                'wu_civic_tax' => 1.0,
                'tax_rate' => 0.05,
            ],
        ]);
        self::assertFalse($resMint['idempotent_replay']);
        self::assertEqualsWithDelta(19.0, $accounts->getCharacterWallet($charId)['balance_wu'], 0.0001);

        // 3. Exact BYOND contract.completed emitted right after distribute_wu() -> MUST NOT double-mint WU!
        $resComplete = $sendSigned($receiver, [
            'event' => 'contract.completed',
            'idempotency_key' => 'contract_completed:' . $byondContractId,
            'payload' => [
                'contract_id' => $byondContractId,
                'owner_char_id' => $charId,
                'zone_id' => 'ironhaven',
                'type' => 'CRAFT',
                'knowledge_variant' => 'iron_sword:cast',
                'status' => 'COMPLETED',
                'effort_required' => 80,
                'effort_invested' => 80,
                'contributors' => [[
                    'char_id' => $charId,
                    'status' => 'ACTIVE',
                    'effort_invested' => 80,
                    'active_seconds' => 1200,
                ]],
                'output_summary' => [
                    'quality' => 'FINE',
                    'produced' => [['item_id' => 'iron_sword', 'variant' => 'cast', 'quality' => 'FINE', 'quantity' => 1]],
                    'passive_drops' => [['research_material_id' => 'material_research:iron_metallurgy', 'quantity' => 1]],
                ],
            ],
        ]);
        self::assertTrue($resComplete['ok']);
        self::assertTrue($resComplete['wu_mints'][0]['idempotent_replay']);
        // Still exactly 19.0 WU — zero double-mint!
        self::assertEqualsWithDelta(19.0, $accounts->getCharacterWallet($charId)['balance_wu'], 0.0001);
        self::assertCount(2, $accounts->getCharacterInventory($charId));

        // 4. Exact BYOND research.trial payload (knowledge_id, observation string, drops)
        $resTrial = $sendSigned($receiver, [
            'event' => 'research.trial',
            'idempotency_key' => 'trial:' . $byondContractId . ':' . $charId . ':1',
            'payload' => [
                'knowledge_id' => 'iron_sword:folded',
                'contract_id' => $byondContractId,
                'character_id' => $charId,
                'match_tier' => 'close_match',
                'matches' => 4,
                'total_params' => 4,
                'parameters' => ['temperature' => 'white_hot', 'technique' => 'fold_weld'],
                'observation' => 'The billet welds seamlessly with luminous grain bands.',
                'drops' => [['research_material_id' => 'technique_research:fold_forging', 'quantity' => 1]],
            ],
        ]);
        self::assertTrue($resTrial['ok']);
        $journal = $accounts->getResearchJournal($charId, 'iron_sword:folded');
        self::assertCount(1, $journal);
        self::assertSame(['The billet welds seamlessly with luminous grain bands.'], $journal[0]['observations']);
        self::assertSame('technique_research:fold_forging', $journal[0]['research_materials_produced'][0]['research_material_id']);

        // 5a. Exact BYOND zone.sync with nested chalice object
        $sendSigned($receiver, [
            'event' => 'zone.sync',
            'idempotency_key' => 'zone_sync:ironhaven:1',
            'payload' => [
                'zone_id' => 'ironhaven',
                'mana_level' => 640.0,
                'miasma_pressure' => 0.35,
                'chalice' => [
                    'mana_charge' => 62.5,
                    'mana_capacity' => 100.0,
                    'ward_radius' => 14.0,
                    'resurrection_stability' => 0.82,
                ],
            ],
        ]);
        $z = $world->getZone('ironhaven');
        self::assertEqualsWithDelta(62.5, $z['chalice']['mana_charge'], 0.0001);
        self::assertEqualsWithDelta(14.0, $z['chalice']['ward_radius'], 0.0001);
        self::assertEqualsWithDelta(0.82, $z['chalice']['resurrection_stability'], 0.0001);

        // 5b. Exact BYOND chalice_low zone.sync alert with top-level mana_charge
        $sendSigned($receiver, [
            'event' => 'zone.sync',
            'idempotency_key' => 'chalice_low:ironhaven:100',
            'payload' => [
                'zone_id' => 'ironhaven',
                'alert' => 'chalice_low',
                'mana_charge' => 18.0,
                'mana_capacity' => 100.0,
                'resurrection_stability' => 0.45,
            ],
        ]);
        $zLow = $world->getZone('ironhaven');
        self::assertEqualsWithDelta(18.0, $zLow['chalice']['mana_charge'], 0.0001);
        self::assertEqualsWithDelta(0.45, $zLow['chalice']['resurrection_stability'], 0.0001);

        // 6. Exact BYOND research.discovery emitted by ia_discover_variant()
        $resDisc = $sendSigned($receiver, [
            'event' => 'research.discovery',
            'idempotency_key' => 'disc:' . $charId . ':iron_sword:folded',
            'payload' => [
                'character_id' => $charId,
                'variant_id' => 'iron_sword:folded',
                'via' => 'RESEARCH_CLUE',
            ],
        ]);
        self::assertTrue($resDisc['ok']);
        $discList = $accounts->getCharacterDiscoveries($charId)['variant_discoveries'];
        self::assertCount(1, $discList);
        self::assertSame('iron_sword:folded', $discList[0]['variant_id']);
    }
}
