<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Tests;

use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Database\DatabaseFactory;
use InAbsentia\Sidecar\Database\MigrationRunner;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Ledger\AccountService;
use InAbsentia\Sidecar\Ledger\EconomyService;
use InAbsentia\Sidecar\Ledger\GovernanceService;
use InAbsentia\Sidecar\Ledger\WorldService;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\HttpException;
use InAbsentia\Sidecar\Security\TokenService;
use InAbsentia\Sidecar\Tests\Support\MockTopicTransport;
use PDO;
use PHPUnit\Framework\TestCase;

final class EconomyAndGovernanceTest extends TestCase
{
    private PDO $pdo;
    private AccountService $accounts;
    private EconomyService $economy;
    private GovernanceService $governance;
    private WorldService $world;
    private MockTopicTransport $transport;
    private string $zoneId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseFactory::inMemorySqlite();
        (new MigrationRunner($this->pdo, dirname(__DIR__) . '/migrations'))->runPending();
        $gamedata = new GameDataLoader(dirname(__DIR__, 2) . '/data/gamedata');
        $tokens = new TokenService('jwt-test-secret-0123456789abcdef0123456789');
        $wsHub = new WebSocketHub();
        $this->transport = new MockTopicTransport();
        $topicClient = new TopicClient('127.0.0.1', 7777, 'ia_gateway', 'token-0123456789abcdef0123456789abcd', $this->transport);

        $this->accounts = new AccountService($this->pdo, $tokens, $gamedata, 'gateway-test-secret-0123456789abcdef012345');
        $this->economy = new EconomyService($this->pdo, $this->accounts);
        $this->governance = new GovernanceService($this->pdo, $this->accounts, $wsHub, $topicClient);
        $this->world = new WorldService($this->pdo, $gamedata);
        $this->zoneId = $this->world->seedDefaultWorldIfEmpty();
    }

    public function testDoubleEntryWuMintIdempotencyTransfersAndMarketEscrow(): void
    {
        $a1 = $this->accounts->register('seller@ironhaven.example', 'Password123!')['account']['id'];
        $a2 = $this->accounts->register('buyer@ironhaven.example', 'Password123!')['account']['id'];
        $seller = $this->accounts->createCharacter($a1, ['name' => 'Seller', 'starting_zone' => $this->zoneId])['id'];
        $buyer = $this->accounts->createCharacter($a2, ['name' => 'Buyer', 'starting_zone' => $this->zoneId])['id'];

        $treasuryBefore = $this->world->getZoneTreasury($this->zoneId)['treasury_wu'];

        // Mint 100 WU at 5% civic tax -> 95 net, 5 tax
        $mint1 = $this->economy->mintContractWu('idem-mint-1', '00000000-0000-4000-8000-000000000099', $buyer, $this->zoneId, 100.0);
        self::assertFalse($mint1['idempotent_replay']);
        self::assertSame(95.0, $mint1['net_wu']);
        self::assertSame(5.0, $mint1['tax_wu']);

        // Replay with same idempotency key does NOT double-mint
        $mint2 = $this->economy->mintContractWu('idem-mint-1', '00000000-0000-4000-8000-000000000099', $buyer, $this->zoneId, 100.0);
        self::assertTrue($mint2['idempotent_replay']);
        self::assertSame(95.0, $this->accounts->getCharacterWallet($buyer)['balance_wu']);
        self::assertSame($treasuryBefore + 5.0, $this->world->getZoneTreasury($this->zoneId)['treasury_wu']);

        // Direct WU transfer
        $this->economy->transferWu($a2, $buyer, $seller, 15.0, 'coal_delivery');
        self::assertSame(80.0, $this->accounts->getCharacterWallet($buyer)['balance_wu']);
        self::assertSame(15.0, $this->accounts->getCharacterWallet($seller)['balance_wu']);

        // Market listing & atomic buy escrow
        $swordId = $this->accounts->addInventoryItem('character', $seller, 'iron_sword', 1, 'iron_sword:folded', 'MASTERWORK');
        $listing = $this->economy->createMarketListing($a1, $seller, $swordId, 50.0, 1);
        self::assertSame('active', $listing['status']);

        $purchase = $this->economy->buyMarketListing($a2, $buyer, $listing['id']);
        self::assertSame('sold', $purchase['listing']['status']);
        self::assertSame(30.0, $this->accounts->getCharacterWallet($buyer)['balance_wu']);
        self::assertSame(65.0, $this->accounts->getCharacterWallet($seller)['balance_wu']);

        // Item ownership transferred to buyer
        $buyerItems = $this->accounts->getCharacterInventory($buyer);
        self::assertCount(1, $buyerItems);
        self::assertSame($swordId, $buyerItems[0]['id']);

        $stats = $this->economy->getEconomyStats();
        self::assertSame(95.0, $stats['circulating_wu']);
        self::assertGreaterThanOrEqual(4, $stats['transaction_count']);
    }

    public function testGovernanceVotingTaxBoundsAndByondPolicySync(): void
    {
        $a1 = $this->accounts->register('steward@ironhaven.example', 'Password123!')['account']['id'];
        $steward = $this->accounts->createCharacter($a1, ['name' => 'Steward', 'starting_zone' => $this->zoneId])['id'];

        $elections = $this->governance->listElections($this->zoneId);
        self::assertNotEmpty($elections);
        $electionId = $elections[0]['id'];

        // 0-WU alt is blocked from voting (422 INSUFFICIENT_CIVIC_WU)
        try {
            $this->governance->castVote($a1, $electionId, $steward, $steward);
            self::fail('Expected INSUFFICIENT_CIVIC_WU');
        } catch (HttpException $e) {
            self::assertSame(422, $e->statusCode);
            self::assertSame('INSUFFICIENT_CIVIC_WU', $e->errorCode);
        }

        // Earn >= 10 civic WU -> cast ballot once -> OK; second ballot -> 409 ALREADY_VOTED
        $this->economy->mintContractWu('steward-civic-wu', '00000000-0000-4000-8000-000000000088', $steward, $this->zoneId, 15.0);
        $vote = $this->governance->castVote($a1, $electionId, $steward, $steward);
        self::assertSame(1, $vote['tally'][$steward]);

        try {
            $this->governance->castVote($a1, $electionId, $steward, $steward);
            self::fail('Expected ALREADY_VOTED');
        } catch (HttpException $e) {
            self::assertSame(409, $e->statusCode);
        }

        // Non-office-holder cannot enact policy
        try {
            $this->governance->proposePolicy($a1, $steward, $this->zoneId, 'set_tax_rate', ['tax_rate' => 0.10]);
            self::fail('Expected NOT_OFFICE_HOLDER');
        } catch (HttpException $e) {
            self::assertSame(403, $e->statusCode);
        }

        // Install Steward in office
        $offices = $this->governance->listOffices($this->zoneId);
        $upd = $this->pdo->prepare('UPDATE governance_offices SET holder_id = :cid WHERE id = :oid');
        $upd->execute(['cid' => $steward, 'oid' => $offices[0]['id']]);

        // Out-of-bounds tax rate (> 25%) rejected
        try {
            $this->governance->proposePolicy($a1, $steward, $this->zoneId, 'set_tax_rate', ['tax_rate' => 0.30]);
            self::fail('Expected TAX_RATE_OUT_OF_BOUNDS');
        } catch (HttpException $e) {
            self::assertSame(422, $e->statusCode);
            self::assertSame('TAX_RATE_OUT_OF_BOUNDS', $e->errorCode);
        }

        // Valid tax rate (12%) enacted and pushed to BYOND ia_governance_apply using zone slug
        $policy = $this->governance->proposePolicy($a1, $steward, $this->zoneId, 'set_tax_rate', ['tax_rate' => 0.12]);
        self::assertSame('enacted', $policy['status']);
        self::assertSame('ironhaven', $policy['zone_slug']);
        self::assertSame(0.12, $this->world->getZone($this->zoneId)['tax_rate']);
        self::assertCount(1, $this->transport->calls);
        self::assertSame('ia_governance_apply', $this->transport->calls[0]['params']['action']);
        self::assertSame('ironhaven', $this->transport->calls[0]['args']['zone_id']);
        self::assertSame(0.12, $this->transport->calls[0]['args']['payload']['tax_rate']);
    }
}
