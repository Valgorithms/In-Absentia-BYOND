<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Tests;

use InAbsentia\Sidecar\Database\DatabaseFactory;
use InAbsentia\Sidecar\Database\MigrationRunner;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Ledger\AccountService;
use InAbsentia\Sidecar\Ledger\EconomyService;
use InAbsentia\Sidecar\Ledger\WorldService;
use InAbsentia\Sidecar\Security\HttpException;
use InAbsentia\Sidecar\Security\TokenService;
use PHPUnit\Framework\TestCase;

final class AccountAndLegacyTest extends TestCase
{
    private const JWT_SECRET = 'jwt-test-secret-0123456789abcdef0123456789';
    private const GW_SECRET = 'gateway-test-secret-0123456789abcdef012345';

    private AccountService $accounts;
    private EconomyService $economy;
    private TokenService $tokens;
    private string $zoneId;

    protected function setUp(): void
    {
        $pdo = DatabaseFactory::inMemorySqlite();
        (new MigrationRunner($pdo, dirname(__DIR__) . '/migrations'))->runPending();
        $gamedata = new GameDataLoader(dirname(__DIR__, 2) . '/data/gamedata');
        $this->tokens = new TokenService(self::JWT_SECRET);
        $this->accounts = new AccountService($pdo, $this->tokens, $gamedata, self::GW_SECRET);
        $this->economy = new EconomyService($pdo, $this->accounts, null, null, $gamedata);
        $this->zoneId = (new WorldService($pdo, $gamedata))->seedDefaultWorldIfEmpty();
    }

    public function testDiscordExchangeLinkingAndApiKeyLifecycle(): void
    {
        // Fail closed on wrong gateway secret
        try {
            $this->accounts->discordExchange('wrong-secret', '123456789012345678');
            self::fail('Expected UNAUTHORIZED_GATEWAY');
        } catch (HttpException $e) {
            self::assertSame(401, $e->statusCode);
        }

        $ex = $this->accounts->discordExchange(self::GW_SECRET, '123456789012345678', 'Val_Smith');
        self::assertTrue($ex['created']);
        self::assertSame('d:123456789012345678', $ex['account']['discord_key']);
        self::assertSame('valsmith', $ex['account']['byond_ckey']);
        self::assertNotNull($this->tokens->verifyToken($ex['token']));

        // Second exchange reuses same account
        $ex2 = $this->accounts->discordExchange(self::GW_SECRET, '123456789012345678');
        self::assertFalse($ex2['created']);
        self::assertSame($ex['account']['id'], $ex2['account']['id']);

        // Personal API key create -> verify -> revoke -> fail-closed
        $key = $this->accounts->createApiKey($ex['account']['id'], 'craft-bot', ['read']);
        $auth = $this->accounts->authenticateApiKey($key['api_key']);
        self::assertNotNull($auth);
        self::assertSame($ex['account']['id'], $auth['account_id']);
        self::assertSame(['read'], $auth['scopes']);

        $this->accounts->revokeApiKey($ex['account']['id'], $key['id']);
        self::assertNull($this->accounts->authenticateApiKey($key['api_key']));
    }

    public function testSkillpointsKnowledgeLibraryPreloadAndRetirementLegacy(): void
    {
        $reg = $this->accounts->register('smith@ironhaven.example', 'ForgeMaster123!', 'IronSmith');
        $accountId = $reg['account']['id'];

        $sp0 = $this->accounts->getSkillpoints($accountId);
        self::assertTrue($sp0['can_create_free']);
        self::assertSame(0, $sp0['banked']);

        // First character is free
        $c1 = $this->accounts->createCharacter($accountId, [
            'name' => 'Alden',
            'species' => 'human',
            'base_stats' => ['str' => 12, 'dex' => 10, 'con' => 11, 'int' => 10, 'wis' => 9, 'cha' => 8],
            'starting_zone' => $this->zoneId,
        ]);
        self::assertSame('alive', $c1['status']);
        self::assertSame(0, $c1['skillpoints_invested']);
        self::assertSame(0.0, $this->accounts->getCharacterExpertise($c1['id'])['smithing']);

        // Second living character requires minimum 5 skillpoints
        try {
            $this->accounts->createCharacter($accountId, [
                'name' => 'Bram',
                'species' => 'orc',
                'starting_zone' => $this->zoneId,
            ]);
            self::fail('Expected INSUFFICIENT_SKILLPOINTS');
        } catch (HttpException $e) {
            self::assertSame(422, $e->statusCode);
            self::assertSame('INSUFFICIENT_SKILLPOINTS', $e->errorCode);
        }

        // Character 1 discovers iron_sword:folded, earns >= 120 WU + expertise, then retires
        $this->accounts->grantCharacterKnowledge('iron_sword:folded', $c1['id'], 'RESEARCH', $accountId);
        $this->accounts->addCharacterExpertise($c1['id'], 'smithing', 120.0);
        $this->economy->mintContractWu('vet-wu-1', '00000000-0000-4000-8000-000000000120', $c1['id'], $this->zoneId, 240.0);

        $retire = $this->accounts->retireOrKillCharacter($c1['id'], 'retired', $accountId);
        self::assertSame('retired', $retire['status']);
        self::assertGreaterThanOrEqual(2, $retire['skillpoints_earned']);
        self::assertGreaterThan(0, $retire['prestige_earned']);
        self::assertContains('iron_sword:folded', $retire['knowledge_archived']);

        // Grant enough banked SP to create two concurrent characters and preload folded + cast (4 + 1 = 5 SP)
        $this->accounts->grantSkillpoints($accountId, 10);
        $c2 = $this->accounts->createCharacter($accountId, [
            'name' => 'Corin',
            'species' => 'orc',
            'preloaded_knowledge' => ['iron_sword:folded', 'iron_sword:cast'],
            'starting_zone' => $this->zoneId,
        ]);
        self::assertSame(5, $c2['skillpoints_invested']);
        // Preloaded knowledge is known, but continuous expertise ALWAYS starts at 0.0
        $knownIds = array_column($this->accounts->getCharacterKnowledge($c2['id']), 'id');
        self::assertContains('iron_sword:folded', $knownIds);
        self::assertSame(0.0, $this->accounts->getCharacterExpertise($c2['id'])['smithing']);

        // Death refunds invested SP back to banked pool
        $spBeforeDeath = $this->accounts->getSkillpoints($accountId);
        $death = $this->accounts->retireOrKillCharacter($c2['id'], 'dead');
        self::assertSame(5, $death['skillpoints_refunded']);
        self::assertSame(
            $spBeforeDeath['banked'] + 5 + $death['skillpoints_earned'],
            $death['skillpoints']['banked']
        );
    }
}
