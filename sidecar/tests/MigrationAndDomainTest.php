<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Tests;

use InAbsentia\Sidecar\Bridge\TopicCodec;
use InAbsentia\Sidecar\Database\DatabaseFactory;
use InAbsentia\Sidecar\Database\MigrationRunner;
use InAbsentia\Sidecar\Domain\EffortCalculator;
use InAbsentia\Sidecar\Domain\ExpertiseCalculator;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Domain\WorkUnit;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MigrationAndDomainTest extends TestCase
{
    public function testSqliteMigrationsRunCleanlyAndIdempotently(): void
    {
        $pdo = DatabaseFactory::inMemorySqlite();
        $runner = new MigrationRunner($pdo, dirname(__DIR__) . '/migrations');

        $first = $runner->runPending();
        self::assertSame([
            '001_init.sql',
            '002_discord_identity_and_ledger.sql',
            '003_phases_2_to_6.sql',
            '004_waves_a_to_d.sql',
        ], $first);

        $second = $runner->runPending();
        self::assertSame([], $second);

        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ([
            'accounts',
            'api_keys',
            'ledger_idempotency_keys',
            'zone_chalice_state',
            'account_skillpoints',
            'account_knowledge_library',
            'wu_transactions',
            'market_listings',
            'governance_offices',
            'elections',
            'election_votes',
            'governance_policies',
            'research_trials',
            'contracts_read_model',
            'audit_events',
            'region_transfers',
            'consumable_buffs',
            'artificed_items',
            'standing_orders',
            'treasury_bounties',
            'bounty_claims',
            'escrowed_contract_wages',
            'commission_orders',
            'discovered_secrets',
            'soul_echoes',
            'heirloom_records',
            'great_works_progress',
            'frontier_rings',
            'world_chronicle',
            'election_candidates',
            'zone_armory',
        ] as $expected) {
            self::assertContains($expected, $tables);
        }
    }

    public function testGameDataLoaderLoadsAllSharedGamedataFiles(): void
    {
        $loader = new GameDataLoader(dirname(__DIR__, 2) . '/data/gamedata');

        self::assertCount(12, $loader->catalogNames());
        self::assertCount(35, $loader->materials());
        self::assertNotNull($loader->material('iron_ingot'));
        self::assertCount(40, $loader->recipes());
        self::assertNotNull($loader->recipe('iron_sword:folded'));
        self::assertSame(4, $loader->skillpointCostForKnowledge('iron_sword:folded'));
        self::assertCount(15, $loader->researchMaterials());
        self::assertNotNull($loader->experimentalTrialSpace('iron_sword:folded'));
        self::assertCount(7, $loader->buildings());
        self::assertCount(7, $loader->species());
        self::assertCount(5, $loader->consumables());
        self::assertCount(6, $loader->runes());
        self::assertCount(3, $loader->runewords());
        self::assertCount(3, $loader->regions());
        self::assertCount(5, $loader->ruins());
        self::assertCount(5, $loader->greatWorks());
        self::assertTrue((bool) $loader->speciesById('ironhoof_strider')['allow_mount']);
    }

    public function testEffortExpertiseAndWorkUnitCalculators(): void
    {
        $eff = EffortCalculator::calculateEfficiency(12.0, 10.0);
        self::assertEqualsWithDelta(1.2, $eff, 0.0001);
        self::assertEqualsWithDelta(1.68, EffortCalculator::generateEffort(1.4, $eff), 0.0001);
        self::assertSame(60, EffortCalculator::estimateEtaSeconds(100.0, 40.0, 1.0, 1.0));

        $weighted = ExpertiseCalculator::weightedExpertise([
            ['effort' => 100.0, 'expertise' => 30.0],
            ['effort' => 300.0, 'expertise' => 10.0],
        ]);
        self::assertEqualsWithDelta(15.0, $weighted, 0.0001);
        self::assertGreaterThan(0.0, ExpertiseCalculator::estimateFailureChance(10.0, 40.0));
        self::assertSame(0.0, ExpertiseCalculator::estimateFailureChance(45.0, 40.0));

        self::assertEqualsWithDelta(2.5, WorkUnit::fromActiveSeconds(150), 0.0001);
        $split = WorkUnit::splitTax(100.0, 0.10);
        self::assertSame(['gross' => 100.0, 'tax' => 10.0, 'net' => 90.0], $split);

        $this->expectException(InvalidArgumentException::class);
        WorkUnit::splitTax(10.0, 0.30);
    }

    public function testTopicCodecRoundTrip(): void
    {
        $req = TopicCodec::encodeRequest('agent_control=1&action=ia_status&swift=1');
        self::assertSame('agent_control=1&action=ia_status&swift=1', TopicCodec::decodeRequest($req));

        $strReply = TopicCodec::encodeStringReply('{"ok":true}');
        self::assertSame(['type' => 'string', 'value' => '{"ok":true}'], TopicCodec::decodeReply($strReply));

        $fltReply = TopicCodec::encodeFloatReply(42.5);
        $decoded = TopicCodec::decodeReply($fltReply);
        self::assertSame('float', $decoded['type']);
        self::assertEqualsWithDelta(42.5, $decoded['value'], 0.001);
    }
}
