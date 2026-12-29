<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Ledger;

use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Database\Uuid;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Domain\WorkUnit;
use InAbsentia\Sidecar\Security\HttpException;
use PDO;

final class EconomyService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AccountService $accounts,
        private readonly ?TopicClient $topicClient = null,
        private readonly ?AuditService $audit = null,
        private readonly ?GameDataLoader $gamedata = null,
    ) {
    }

    /**
     * Idempotently mint WU from a resolved contract with zone civic tax split (double-entry immutable wu_transactions).
     *
     * @return array<string, mixed>
     */
    public function mintContractWu(
        string $idempotencyKey,
        string $contractId,
        string $characterId,
        string $zoneId,
        float $grossWu,
        ?float $overrideTaxRate = null,
    ): array {
        if ($grossWu <= 0.0) {
            throw new HttpException(400, 'INVALID_WU_AMOUNT', 'Minted WU must be positive.');
        }

        $existing = $this->findIdempotentResult($idempotencyKey);
        if ($existing !== null) {
            return array_merge($existing, ['idempotent_replay' => true]);
        }

        $this->accounts->getCharacterRaw($characterId);
        $zone = $this->getZoneRow($zoneId);
        $resolvedZoneId = (string) $zone['id'];
        $taxRate = $overrideTaxRate ?? (float) $zone['tax_rate'];
        if ($taxRate < 0.0 || $taxRate > 0.25) {
            throw new HttpException(422, 'INVALID_TAX_RATE', 'Civic tax rate must be between 0.0 and 0.25.');
        }

        $split = WorkUnit::splitTax($grossWu, $taxRate);
        $netTxId = Uuid::v4();
        $taxTxId = $split['tax'] > 0.0 ? Uuid::v4() : null;

        $this->pdo->beginTransaction();
        try {
            $updChar = $this->pdo->prepare(
                'UPDATE characters SET wallet_wu = wallet_wu + :net, wu_earned_total = wu_earned_total + :gross WHERE id = :cid'
            );
            $updChar->execute(['net' => $split['net'], 'gross' => $split['gross'], 'cid' => $characterId]);

            $insNet = $this->pdo->prepare(
                'INSERT INTO wu_transactions (id, idempotency_key, from_type, from_id, to_type, to_id, amount, reason, contract_id, metadata_json)
                 VALUES (:id, :idem, :ft, :fid, :tt, :tid, :amt, :reason, :cid, :meta)'
            );
            $insNet->execute([
                'id' => $netTxId,
                'idem' => $idempotencyKey . ':net',
                'ft' => 'CONTRACT',
                'fid' => $contractId,
                'tt' => 'CHARACTER',
                'tid' => $characterId,
                'amt' => $split['net'],
                'reason' => 'contract_completion_reward',
                'cid' => $contractId,
                'meta' => json_encode(['gross_wu' => $split['gross'], 'tax_rate' => $taxRate], JSON_THROW_ON_ERROR),
            ]);

            if ($taxTxId !== null && $split['tax'] > 0.0) {
                $updZone = $this->pdo->prepare('UPDATE zones SET treasury_wu = treasury_wu + :tax, updated_at = :now WHERE id = :zid');
                $updZone->execute(['tax' => $split['tax'], 'now' => gmdate('c'), 'zid' => $resolvedZoneId]);

                $insTax = $this->pdo->prepare(
                    'INSERT INTO wu_transactions (id, idempotency_key, from_type, from_id, to_type, to_id, amount, reason, contract_id, metadata_json)
                     VALUES (:id, :idem, :ft, :fid, :tt, :tid, :amt, :reason, :cid, :meta)'
                );
                $insTax->execute([
                    'id' => $taxTxId,
                    'idem' => $idempotencyKey . ':tax',
                    'ft' => 'CONTRACT',
                    'fid' => $contractId,
                    'tt' => 'TREASURY',
                    'tid' => $resolvedZoneId,
                    'amt' => $split['tax'],
                    'reason' => 'civic_tax_split',
                    'cid' => $contractId,
                    'meta' => json_encode(['character_id' => $characterId, 'tax_rate' => $taxRate], JSON_THROW_ON_ERROR),
                ]);
            }

            $result = [
                'idempotency_key' => $idempotencyKey,
                'contract_id' => $contractId,
                'character_id' => $characterId,
                'zone_id' => $resolvedZoneId,
                'gross_wu' => $split['gross'],
                'net_wu' => $split['net'],
                'tax_wu' => $split['tax'],
                'tax_rate' => $taxRate,
                'transaction_ids' => array_values(array_filter([$netTxId, $taxTxId])),
            ];

            $this->recordIdempotentResult($idempotencyKey, 'wu.mint', $result);
            $this->pdo->commit();

            return array_merge($result, ['idempotent_replay' => false]);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Direct WU transfer between two living characters (ACID double-entry).
     *
     * @return array<string, mixed>
     */
    public function transferWu(
        string $accountId,
        string $fromCharacterId,
        string $toCharacterId,
        float $amount,
        string $memo = 'direct_transfer',
    ): array {
        if ($fromCharacterId === $toCharacterId) {
            throw new HttpException(400, 'SELF_TRANSFER', 'Cannot transfer WU to the same character.');
        }
        $amount = round($amount, 6);
        if ($amount <= 0.0) {
            throw new HttpException(400, 'INVALID_AMOUNT', 'Transfer amount must be positive.');
        }

        $fromChar = $this->accounts->assertCharacterOwnedBy($fromCharacterId, $accountId);
        $this->accounts->getCharacterRaw($toCharacterId);

        if ((float) $fromChar['wallet_wu'] < $amount) {
            throw new HttpException(422, 'INSUFFICIENT_FUNDS', 'Insufficient WU balance for transfer.');
        }

        $txId = Uuid::v4();
        $this->pdo->beginTransaction();
        try {
            $debit = $this->pdo->prepare(
                'UPDATE characters SET wallet_wu = wallet_wu - :amt WHERE id = :cid AND wallet_wu >= :amt2'
            );
            $debit->execute(['amt' => $amount, 'cid' => $fromCharacterId, 'amt2' => $amount]);
            if ($debit->rowCount() === 0) {
                throw new HttpException(422, 'INSUFFICIENT_FUNDS', 'Insufficient WU balance for transfer.');
            }

            $credit = $this->pdo->prepare('UPDATE characters SET wallet_wu = wallet_wu + :amt WHERE id = :cid');
            $credit->execute(['amt' => $amount, 'cid' => $toCharacterId]);

            $ins = $this->pdo->prepare(
                'INSERT INTO wu_transactions (id, from_type, from_id, to_type, to_id, amount, reason, metadata_json)
                 VALUES (:id, :ft, :fid, :tt, :tid, :amt, :reason, :meta)'
            );
            $ins->execute([
                'id' => $txId,
                'ft' => 'CHARACTER',
                'fid' => $fromCharacterId,
                'tt' => 'CHARACTER',
                'tid' => $toCharacterId,
                'amt' => $amount,
                'reason' => trim($memo) !== '' ? substr(trim($memo), 0, 120) : 'direct_transfer',
                'meta' => json_encode(['initiated_by_account' => $accountId], JSON_THROW_ON_ERROR),
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $res = [
            'transaction_id' => $txId,
            'from_character_id' => $fromCharacterId,
            'to_character_id' => $toCharacterId,
            'amount_wu' => $amount,
            'reason' => $memo,
        ];
        $this->audit?->record($accountId, $fromCharacterId, 'wu_transaction', $txId, 'wu.transfer', null, $res);

        return $res;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listMarketListings(?string $status = 'active', ?string $itemType = null): array
    {
        $sql = 'SELECT * FROM market_listings WHERE 1=1';
        $params = [];
        if ($status !== null && $status !== '') {
            $sql .= ' AND status = :st';
            $params['st'] = $status;
        }
        if ($itemType !== null && $itemType !== '') {
            $sql .= ' AND item_type = :it';
            $params['it'] = $itemType;
        }
        $sql .= ' ORDER BY created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->formatListing($row);
        }

        return $out;
    }

    /**
     * Escrow an unreserved character inventory item into an active WU market listing.
     *
     * @return array<string, mixed>
     */
    public function createMarketListing(
        string $accountId,
        string $sellerCharacterId,
        string $itemId,
        float $priceWu,
        int $quantity = 1,
    ): array {
        $this->accounts->assertCharacterOwnedBy($sellerCharacterId, $accountId);
        $priceWu = round($priceWu, 6);
        if ($priceWu <= 0.0 || $quantity <= 0) {
            throw new HttpException(400, 'INVALID_LISTING', 'price_wu and quantity must be positive.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT * FROM inventory_items WHERE id = :id AND owner_type = :ot AND owner_id = :oid'
        );
        $stmt->execute(['id' => $itemId, 'ot' => 'character', 'oid' => $sellerCharacterId]);
        $item = $stmt->fetch();
        if ($item === false) {
            throw new HttpException(404, 'ITEM_NOT_FOUND', 'Inventory item not found on character.');
        }
        if ($item['reserved_by'] !== null) {
            throw new HttpException(409, 'ITEM_RESERVED', 'Item is already reserved by a contract or listing.');
        }
        if ((int) $item['quantity'] < $quantity) {
            throw new HttpException(422, 'INSUFFICIENT_QUANTITY', 'Requested listing quantity exceeds available stack.');
        }

        $listingId = Uuid::v4();
        $this->pdo->beginTransaction();
        try {
            $updItem = $this->pdo->prepare(
                'UPDATE inventory_items SET owner_type = :ot, reserved_by = :lid WHERE id = :id AND reserved_by IS NULL'
            );
            $updItem->execute(['ot' => 'market', 'lid' => $listingId, 'id' => $itemId]);
            if ($updItem->rowCount() === 0) {
                throw new HttpException(409, 'ITEM_RESERVED', 'Item could not be escrowed.');
            }

            $ins = $this->pdo->prepare(
                'INSERT INTO market_listings (id, seller_id, item_id, item_type, item_subtype, quality, price_wu, quantity, status)
                 VALUES (:id, :sid, :iid, :it, :ist, :q, :price, :qty, :st)'
            );
            $ins->execute([
                'id' => $listingId,
                'sid' => $sellerCharacterId,
                'iid' => $itemId,
                'it' => $item['item_type'],
                'ist' => $item['item_subtype'],
                'q' => $item['quality'],
                'price' => $priceWu,
                'qty' => $quantity,
                'st' => 'active',
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $this->getListing($listingId);
    }

    /**
     * Atomically settle a market purchase: debit buyer WU, credit seller WU, record immutable wu_transaction,
     * and transfer escrowed item ownership to the buyer.
     *
     * @return array<string, mixed>
     */
    public function buyMarketListing(string $accountId, string $buyerCharacterId, string $listingId): array
    {
        $buyer = $this->accounts->assertCharacterOwnedBy($buyerCharacterId, $accountId);
        $listing = $this->getListingRow($listingId);
        if ((string) $listing['status'] !== 'active') {
            throw new HttpException(409, 'LISTING_NOT_ACTIVE', 'Market listing is no longer active.');
        }
        if ((string) $listing['seller_id'] === $buyerCharacterId) {
            throw new HttpException(400, 'CANNOT_BUY_OWN_LISTING', 'Seller cannot purchase their own listing.');
        }

        $price = (float) $listing['price_wu'];
        if ((float) $buyer['wallet_wu'] < $price) {
            throw new HttpException(422, 'INSUFFICIENT_FUNDS', 'Insufficient WU to purchase listing.');
        }

        $txId = Uuid::v4();
        $now = gmdate('c');
        $this->pdo->beginTransaction();
        try {
            $debit = $this->pdo->prepare(
                'UPDATE characters SET wallet_wu = wallet_wu - :price WHERE id = :bid AND wallet_wu >= :price2'
            );
            $debit->execute(['price' => $price, 'bid' => $buyerCharacterId, 'price2' => $price]);
            if ($debit->rowCount() === 0) {
                throw new HttpException(422, 'INSUFFICIENT_FUNDS', 'Insufficient WU to purchase listing.');
            }

            $credit = $this->pdo->prepare('UPDATE characters SET wallet_wu = wallet_wu + :price WHERE id = :sid');
            $credit->execute(['price' => $price, 'sid' => $listing['seller_id']]);

            $updListing = $this->pdo->prepare(
                'UPDATE market_listings SET status = :st, buyer_id = :bid, sold_at = :ts WHERE id = :id AND status = :prev'
            );
            $updListing->execute([
                'st' => 'sold',
                'bid' => $buyerCharacterId,
                'ts' => $now,
                'id' => $listingId,
                'prev' => 'active',
            ]);
            if ($updListing->rowCount() === 0) {
                throw new HttpException(409, 'LISTING_NOT_ACTIVE', 'Market listing was already sold.');
            }

            $updItem = $this->pdo->prepare(
                'UPDATE inventory_items SET owner_type = :ot, owner_id = :bid, reserved_by = NULL WHERE id = :iid'
            );
            $updItem->execute(['ot' => 'character', 'bid' => $buyerCharacterId, 'iid' => $listing['item_id']]);

            $insTx = $this->pdo->prepare(
                'INSERT INTO wu_transactions (id, from_type, from_id, to_type, to_id, amount, reason, metadata_json)
                 VALUES (:id, :ft, :fid, :tt, :tid, :amt, :reason, :meta)'
            );
            $insTx->execute([
                'id' => $txId,
                'ft' => 'CHARACTER',
                'fid' => $buyerCharacterId,
                'tt' => 'CHARACTER',
                'tid' => $listing['seller_id'],
                'amt' => $price,
                'reason' => 'market_purchase',
                'meta' => json_encode(['listing_id' => $listingId, 'item_id' => $listing['item_id']], JSON_THROW_ON_ERROR),
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $settled = $this->getListing($listingId);
        $byondDelivery = null;
        if ($this->topicClient !== null) {
            try {
                $byondDelivery = $this->topicClient->marketDeliver([
                    'listing_id' => $listingId,
                    'seller_character_id' => (string) $listing['seller_id'],
                    'buyer_character_id' => $buyerCharacterId,
                    'item_id' => (string) $listing['item_id'],
                    'item_type' => (string) $listing['item_type'],
                    'quantity' => (int) $listing['quantity'],
                    'quality' => $listing['quality'],
                    'variant' => $listing['item_subtype'],
                ], $buyerCharacterId);
            } catch (\Throwable $e) {
                $byondDelivery = ['delivered' => false, 'detail' => $e->getMessage()];
            }
        }

        $this->audit?->record($accountId, $buyerCharacterId, 'market_listing', $listingId, 'market.buy', ['status' => 'active'], $settled);

        return [
            'listing' => $settled,
            'transaction_id' => $txId,
            'byond_delivery' => $byondDelivery,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getMarketHistory(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM market_listings WHERE status = :st ORDER BY sold_at DESC LIMIT :lim'
        );
        $stmt->bindValue(':st', 'sold');
        $stmt->bindValue(':lim', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->formatListing($row);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function getEconomyStats(): array
    {
        $charSupply = (float) ($this->pdo->query('SELECT COALESCE(SUM(wallet_wu), 0) FROM characters')->fetchColumn() ?: 0.0);
        $treasurySupply = (float) ($this->pdo->query('SELECT COALESCE(SUM(treasury_wu), 0) FROM zones')->fetchColumn() ?: 0.0);
        $txCount = (int) ($this->pdo->query('SELECT COUNT(*) FROM wu_transactions')->fetchColumn() ?: 0);
        $txVolume = (float) ($this->pdo->query('SELECT COALESCE(SUM(amount), 0) FROM wu_transactions')->fetchColumn() ?: 0.0);
        $activeListings = (int) ($this->pdo->query("SELECT COUNT(*) FROM market_listings WHERE status = 'active'")->fetchColumn() ?: 0);

        return [
            'circulating_wu' => round($charSupply, 6),
            'treasury_wu' => round($treasurySupply, 6),
            'total_wu_supply' => round($charSupply + $treasurySupply, 6),
            'transaction_count' => $txCount,
            'transaction_volume_wu' => round($txVolume, 6),
            'active_market_listings' => $activeListings,
        ];
    }

    /**
     * Escrow WU from contract owner's wallet into escrowed_contract_wages for pro-rata contributor payouts.
     *
     * @return array<string, mixed>
     */
    public function escrowContractWage(string $accountId, string $contractId, string $ownerCharacterId, float $wagePoolWu): array
    {
        $wagePoolWu = round($wagePoolWu, 6);
        if ($wagePoolWu <= 0.0) {
            throw new HttpException(400, 'INVALID_WAGE_POOL', 'wage_pool_wu must be positive.');
        }
        $owner = $this->accounts->assertCharacterOwnedBy($ownerCharacterId, $accountId);
        if ((float) $owner['wallet_wu'] < $wagePoolWu) {
            throw new HttpException(422, 'INSUFFICIENT_FUNDS', 'Insufficient WU balance to escrow contract wage pool.');
        }

        $txId = Uuid::v4();
        $this->pdo->beginTransaction();
        try {
            $debit = $this->pdo->prepare(
                'UPDATE characters SET wallet_wu = wallet_wu - :amt WHERE id = :cid AND wallet_wu >= :amt2'
            );
            $debit->execute(['amt' => $wagePoolWu, 'cid' => $ownerCharacterId, 'amt2' => $wagePoolWu]);
            if ($debit->rowCount() === 0) {
                throw new HttpException(422, 'INSUFFICIENT_FUNDS', 'Insufficient WU balance to escrow contract wage pool.');
            }

            $insEscrow = $this->pdo->prepare(
                'INSERT INTO escrowed_contract_wages (contract_id, owner_character_id, total_wu, remaining_wu, status)
                 VALUES (:cid, :oid, :tot, :rem, :st)'
            );
            $insEscrow->execute([
                'cid' => $contractId,
                'oid' => $ownerCharacterId,
                'tot' => $wagePoolWu,
                'rem' => $wagePoolWu,
                'st' => 'escrowed',
            ]);

            $insTx = $this->pdo->prepare(
                'INSERT INTO wu_transactions (id, from_type, from_id, to_type, to_id, amount, reason, contract_id, metadata_json)
                 VALUES (:id, :ft, :fid, :tt, :tid, :amt, :reason, :cid, :meta)'
            );
            $insTx->execute([
                'id' => $txId,
                'ft' => 'CHARACTER',
                'fid' => $ownerCharacterId,
                'tt' => 'MARKET',
                'tid' => 'wage_escrow:' . $contractId,
                'amt' => $wagePoolWu,
                'reason' => 'contract_wage_escrow',
                'cid' => $contractId,
                'meta' => json_encode(['owner_character_id' => $ownerCharacterId], JSON_THROW_ON_ERROR),
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'contract_id' => $contractId,
            'total_wu' => $wagePoolWu,
            'status' => 'escrowed',
            'transaction_id' => $txId,
        ];
    }

    /**
     * Pro-rata distribution of escrowed contract wages to contributors upon contract completion.
     *
     * @param list<array<string, mixed>> $contributors
     * @return list<array<string, mixed>>
     */
    public function distributeContractWages(string $contractId, array $contributors): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM escrowed_contract_wages WHERE contract_id = :cid AND status = :st');
        $stmt->execute(['cid' => $contractId, 'st' => 'escrowed']);
        $escrow = $stmt->fetch();
        if ($escrow === false) {
            return [];
        }

        $pool = (float) $escrow['remaining_wu'];
        $totalEffort = 0.0;
        $eligible = [];
        foreach ($contributors as $c) {
            $cid = (string) ($c['character_id'] ?? $c['char_id'] ?? '');
            $eff = max(0.0, (float) ($c['effort_invested'] ?? 0.0));
            if ($cid !== '' && $eff > 0.0) {
                $eligible[$cid] = ($eligible[$cid] ?? 0.0) + $eff;
                $totalEffort += $eff;
            }
        }
        if ($eligible === [] || $totalEffort <= 0.0) {
            $eligible[(string) $escrow['owner_character_id']] = 1.0;
            $totalEffort = 1.0;
        }

        $payouts = [];
        $distributed = 0.0;
        $keys = array_keys($eligible);
        $lastIdx = count($keys) - 1;
        $now = gmdate('c');

        $this->pdo->beginTransaction();
        try {
            $upd = $this->pdo->prepare(
                'UPDATE escrowed_contract_wages SET remaining_wu = 0, status = :st, settled_at = :ts WHERE contract_id = :cid AND status = :prev'
            );
            $upd->execute(['st' => 'distributed', 'ts' => $now, 'cid' => $contractId, 'prev' => 'escrowed']);
            if ($upd->rowCount() === 0) {
                $this->pdo->rollBack();

                return [];
            }

            foreach ($keys as $idx => $charId) {
                $share = ($idx === $lastIdx)
                    ? round($pool - $distributed, 6)
                    : round($pool * ($eligible[$charId] / $totalEffort), 6);
                if ($share <= 0.0) {
                    continue;
                }
                $distributed = round($distributed + $share, 6);

                $credit = $this->pdo->prepare('UPDATE characters SET wallet_wu = wallet_wu + :amt WHERE id = :cid');
                $credit->execute(['amt' => $share, 'cid' => $charId]);

                $txId = Uuid::v4();
                $insTx = $this->pdo->prepare(
                    'INSERT INTO wu_transactions (id, from_type, from_id, to_type, to_id, amount, reason, contract_id, metadata_json)
                     VALUES (:id, :ft, :fid, :tt, :tid, :amt, :reason, :cid, :meta)'
                );
                $insTx->execute([
                    'id' => $txId,
                    'ft' => 'MARKET',
                    'fid' => 'wage_escrow:' . $contractId,
                    'tt' => 'CHARACTER',
                    'tid' => $charId,
                    'amt' => $share,
                    'reason' => 'contract_wage_payout',
                    'cid' => $contractId,
                    'meta' => json_encode(['effort' => $eligible[$charId], 'total_effort' => $totalEffort], JSON_THROW_ON_ERROR),
                ]);

                $payouts[] = [
                    'character_id' => $charId,
                    'amount_wu' => $share,
                    'transaction_id' => $txId,
                ];
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $payouts;
    }

    /**
     * Refund escrowed contract wages back to the owner on contract cancellation.
     *
     * @return array<string, mixed>|null
     */
    public function refundContractWages(string $contractId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM escrowed_contract_wages WHERE contract_id = :cid AND status = :st');
        $stmt->execute(['cid' => $contractId, 'st' => 'escrowed']);
        $escrow = $stmt->fetch();
        if ($escrow === false) {
            return null;
        }

        $refund = (float) $escrow['remaining_wu'];
        $ownerId = (string) $escrow['owner_character_id'];
        $txId = Uuid::v4();
        $now = gmdate('c');

        $this->pdo->beginTransaction();
        try {
            $upd = $this->pdo->prepare(
                'UPDATE escrowed_contract_wages SET remaining_wu = 0, status = :st, settled_at = :ts WHERE contract_id = :cid AND status = :prev'
            );
            $upd->execute(['st' => 'refunded', 'ts' => $now, 'cid' => $contractId, 'prev' => 'escrowed']);
            if ($upd->rowCount() === 0) {
                $this->pdo->rollBack();

                return null;
            }

            $credit = $this->pdo->prepare('UPDATE characters SET wallet_wu = wallet_wu + :amt WHERE id = :cid');
            $credit->execute(['amt' => $refund, 'cid' => $ownerId]);

            $insTx = $this->pdo->prepare(
                'INSERT INTO wu_transactions (id, from_type, from_id, to_type, to_id, amount, reason, contract_id, metadata_json)
                 VALUES (:id, :ft, :fid, :tt, :tid, :amt, :reason, :cid, :meta)'
            );
            $insTx->execute([
                'id' => $txId,
                'ft' => 'MARKET',
                'fid' => 'wage_escrow:' . $contractId,
                'tt' => 'CHARACTER',
                'tid' => $ownerId,
                'amt' => $refund,
                'reason' => 'contract_wage_refund',
                'cid' => $contractId,
                'meta' => '{}',
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return ['contract_id' => $contractId, 'refunded_wu' => $refund, 'transaction_id' => $txId];
    }

    // -------------------------------------------------------------------------
    // Commission Buy Orders (Wave B)
    // -------------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function listCommissions(?string $status = 'open', ?string $itemType = null): array
    {
        $sql = 'SELECT * FROM commission_orders WHERE 1=1';
        $params = [];
        if ($status !== null && $status !== '') {
            $sql .= ' AND status = :st';
            $params['st'] = $status;
        }
        if ($itemType !== null && $itemType !== '') {
            $sql .= ' AND item_type = :it';
            $params['it'] = $itemType;
        }
        $sql .= ' ORDER BY created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->formatCommission($row);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createCommission(string $accountId, array $input): array
    {
        $buyerId = (string) ($input['character_id'] ?? '');
        $itemType = trim((string) ($input['item_type'] ?? ''));
        $rewardWu = round((float) ($input['reward_wu'] ?? 0.0), 6);
        $minQuality = strtoupper((string) ($input['min_quality'] ?? 'COMMON'));
        $requiredRune = isset($input['required_rune']) && is_string($input['required_rune']) && trim($input['required_rune']) !== ''
            ? trim($input['required_rune'])
            : null;
        $quantity = max(1, (int) ($input['quantity'] ?? 1));

        if ($buyerId === '' || $itemType === '' || $rewardWu <= 0.0) {
            throw new HttpException(400, 'INVALID_COMMISSION', 'character_id, item_type, and positive reward_wu are required.');
        }

        $buyer = $this->accounts->assertCharacterOwnedBy($buyerId, $accountId);
        if ((float) $buyer['wallet_wu'] < $rewardWu) {
            throw new HttpException(422, 'INSUFFICIENT_FUNDS', 'Insufficient WU to escrow commission reward.');
        }

        $commId = Uuid::v4();
        $txId = Uuid::v4();
        $this->pdo->beginTransaction();
        try {
            $debit = $this->pdo->prepare('UPDATE characters SET wallet_wu = wallet_wu - :amt WHERE id = :cid AND wallet_wu >= :amt2');
            $debit->execute(['amt' => $rewardWu, 'cid' => $buyerId, 'amt2' => $rewardWu]);
            if ($debit->rowCount() === 0) {
                throw new HttpException(422, 'INSUFFICIENT_FUNDS', 'Insufficient WU to escrow commission reward.');
            }

            $ins = $this->pdo->prepare(
                'INSERT INTO commission_orders (id, buyer_character_id, item_type, min_quality, required_rune, quantity, reward_wu, status)
                 VALUES (:id, :bid, :it, :mq, :rr, :qty, :rw, :st)'
            );
            $ins->execute([
                'id' => $commId,
                'bid' => $buyerId,
                'it' => $itemType,
                'mq' => $minQuality,
                'rr' => $requiredRune,
                'qty' => $quantity,
                'rw' => $rewardWu,
                'st' => 'open',
            ]);

            $insTx = $this->pdo->prepare(
                'INSERT INTO wu_transactions (id, from_type, from_id, to_type, to_id, amount, reason, metadata_json)
                 VALUES (:id, :ft, :fid, :tt, :tid, :amt, :reason, :meta)'
            );
            $insTx->execute([
                'id' => $txId,
                'ft' => 'CHARACTER',
                'fid' => $buyerId,
                'tt' => 'MARKET',
                'tid' => 'commission:' . $commId,
                'amt' => $rewardWu,
                'reason' => 'commission_escrow',
                'meta' => json_encode(['commission_id' => $commId, 'item_type' => $itemType], JSON_THROW_ON_ERROR),
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $res = $this->getCommission($commId);
        $this->audit?->record($accountId, $buyerId, 'commission', $commId, 'commission.created', null, $res);

        return $res;
    }

    /**
     * @return array<string, mixed>
     */
    public function fulfillCommission(string $accountId, string $commissionId, string $fulfillerCharId, string $itemId): array
    {
        $this->accounts->assertCharacterOwnedBy($fulfillerCharId, $accountId);
        $stmt = $this->pdo->prepare('SELECT * FROM commission_orders WHERE id = :id');
        $stmt->execute(['id' => $commissionId]);
        $comm = $stmt->fetch();
        if ($comm === false) {
            throw new HttpException(404, 'COMMISSION_NOT_FOUND', 'Commission order not found.');
        }
        if ((string) $comm['status'] !== 'open') {
            throw new HttpException(409, 'COMMISSION_NOT_OPEN', 'Commission order is no longer open.');
        }
        if ((string) $comm['buyer_character_id'] === $fulfillerCharId) {
            throw new HttpException(400, 'SELF_FULFILL', 'Buyer cannot fulfill their own commission.');
        }

        $itemStmt = $this->pdo->prepare('SELECT * FROM inventory_items WHERE id = :id AND owner_type = :ot AND owner_id = :oid');
        $itemStmt->execute(['id' => $itemId, 'ot' => 'character', 'oid' => $fulfillerCharId]);
        $item = $itemStmt->fetch();
        if ($item === false) {
            throw new HttpException(404, 'ITEM_NOT_FOUND', 'Item not found in crafter inventory.');
        }
        if ($item['reserved_by'] !== null) {
            throw new HttpException(409, 'ITEM_RESERVED', 'Item is currently reserved.');
        }
        if ((string) $item['item_type'] !== (string) $comm['item_type'] && (string) ($item['item_subtype'] ?? '') !== (string) $comm['item_type']) {
            throw new HttpException(422, 'ITEM_TYPE_MISMATCH', "Commission requires item_type '{$comm['item_type']}'.");
        }
        if ((int) $item['quantity'] < (int) $comm['quantity']) {
            throw new HttpException(422, 'INSUFFICIENT_QUANTITY', 'Item stack quantity does not meet commission requirement.');
        }

        $itemQuality = strtoupper((string) ($item['quality'] ?? 'COMMON'));
        $minQuality = strtoupper((string) $comm['min_quality']);
        $rankItem = $this->gamedata?->qualityRank($itemQuality) ?? 0;
        $rankMin = $this->gamedata?->qualityRank($minQuality) ?? 0;
        if ($rankItem < $rankMin) {
            throw new HttpException(422, 'QUALITY_TOO_LOW', "Commission requires minimum quality {$minQuality}, item is {$itemQuality}.");
        }

        $reqRune = $comm['required_rune'] !== null ? (string) $comm['required_rune'] : null;
        if ($reqRune !== null && $reqRune !== '') {
            $meta = json_decode((string) $item['metadata'], true) ?: [];
            $itemRunes = is_array($meta['runes'] ?? null) ? array_map('strval', $meta['runes']) : [];
            $artCheck = $this->pdo->prepare('SELECT 1 FROM artificed_items WHERE item_id = :iid AND rune_id = :rid');
            $artCheck->execute(['iid' => $itemId, 'rid' => $reqRune]);
            if (!in_array($reqRune, $itemRunes, true) && $artCheck->fetchColumn() === false) {
                throw new HttpException(422, 'MISSING_REQUIRED_RUNE', "Commission requires rune '{$reqRune}'.");
            }
        }

        $rewardWu = (float) $comm['reward_wu'];
        $txId = Uuid::v4();
        $now = gmdate('c');

        $this->pdo->beginTransaction();
        try {
            $updComm = $this->pdo->prepare(
                'UPDATE commission_orders SET status = :st, fulfiller_character_id = :fid, fulfilled_at = :ts WHERE id = :id AND status = :prev'
            );
            $updComm->execute(['st' => 'fulfilled', 'fid' => $fulfillerCharId, 'ts' => $now, 'id' => $commissionId, 'prev' => 'open']);
            if ($updComm->rowCount() === 0) {
                throw new HttpException(409, 'COMMISSION_NOT_OPEN', 'Commission was already fulfilled.');
            }

            $updItem = $this->pdo->prepare('UPDATE inventory_items SET owner_id = :bid WHERE id = :iid');
            $updItem->execute(['bid' => $comm['buyer_character_id'], 'iid' => $itemId]);

            $credit = $this->pdo->prepare('UPDATE characters SET wallet_wu = wallet_wu + :amt WHERE id = :cid');
            $credit->execute(['amt' => $rewardWu, 'cid' => $fulfillerCharId]);

            $insTx = $this->pdo->prepare(
                'INSERT INTO wu_transactions (id, from_type, from_id, to_type, to_id, amount, reason, metadata_json)
                 VALUES (:id, :ft, :fid, :tt, :tid, :amt, :reason, :meta)'
            );
            $insTx->execute([
                'id' => $txId,
                'ft' => 'MARKET',
                'fid' => 'commission:' . $commissionId,
                'tt' => 'CHARACTER',
                'tid' => $fulfillerCharId,
                'amt' => $rewardWu,
                'reason' => 'commission_fulfilled',
                'meta' => json_encode(['commission_id' => $commissionId, 'item_id' => $itemId], JSON_THROW_ON_ERROR),
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $settled = $this->getCommission($commissionId);
        $this->audit?->record($accountId, $fulfillerCharId, 'commission', $commissionId, 'commission.fulfilled', ['status' => 'open'], $settled);

        return [
            'commission' => $settled,
            'transaction_id' => $txId,
        ];
    }

    /** @return array<string, mixed> */
    private function getCommission(string $commissionId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM commission_orders WHERE id = :id');
        $stmt->execute(['id' => $commissionId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'COMMISSION_NOT_FOUND', 'Commission order not found.');
        }

        return $this->formatCommission($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatCommission(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'buyer_character_id' => (string) $row['buyer_character_id'],
            'fulfiller_character_id' => $row['fulfiller_character_id'] !== null ? (string) $row['fulfiller_character_id'] : null,
            'item_type' => (string) $row['item_type'],
            'min_quality' => (string) $row['min_quality'],
            'required_rune' => $row['required_rune'] !== null ? (string) $row['required_rune'] : null,
            'quantity' => (int) $row['quantity'],
            'reward_wu' => round((float) $row['reward_wu'], 6),
            'status' => (string) $row['status'],
            'created_at' => $row['created_at'],
            'fulfilled_at' => $row['fulfilled_at'],
        ];
    }

    /**
     * Verify double-entry conservation invariant across all wu_transactions:
     * total minted from CONTRACT sources equals net change across CHARACTER + TREASURY + MARKET escrow + GREAT_WORK balances.
     *
     * @return array{balanced: bool, minted_wu: float, net_character_wu: float, net_treasury_wu: float, net_escrow_wu: float, net_great_work_wu: float, delta: float}
     */
    public function verifyDoubleEntryInvariant(): array
    {
        $minted = (float) ($this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM wu_transactions WHERE from_type = 'CONTRACT'")->fetchColumn() ?: 0.0);
        $charCredits = (float) ($this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM wu_transactions WHERE to_type = 'CHARACTER'")->fetchColumn() ?: 0.0);
        $charDebits = (float) ($this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM wu_transactions WHERE from_type = 'CHARACTER'")->fetchColumn() ?: 0.0);
        $treasuryCredits = (float) ($this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM wu_transactions WHERE to_type = 'TREASURY'")->fetchColumn() ?: 0.0);
        $treasuryDebits = (float) ($this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM wu_transactions WHERE from_type = 'TREASURY'")->fetchColumn() ?: 0.0);
        $marketCredits = (float) ($this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM wu_transactions WHERE to_type = 'MARKET'")->fetchColumn() ?: 0.0);
        $marketDebits = (float) ($this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM wu_transactions WHERE from_type = 'MARKET'")->fetchColumn() ?: 0.0);
        $gwCredits = (float) ($this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM wu_transactions WHERE to_type = 'GREAT_WORK'")->fetchColumn() ?: 0.0);
        $gwDebits = (float) ($this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM wu_transactions WHERE from_type = 'GREAT_WORK'")->fetchColumn() ?: 0.0);

        $netChar = round($charCredits - $charDebits, 6);
        $netTreasury = round($treasuryCredits - $treasuryDebits, 6);
        $netEscrow = round($marketCredits - $marketDebits, 6);
        $netGw = round($gwCredits - $gwDebits, 6);
        $delta = round(($netChar + $netTreasury + $netEscrow + $netGw) - $minted, 6);

        return [
            'balanced' => abs($delta) < 0.0001,
            'minted_wu' => round($minted, 6),
            'net_character_wu' => $netChar,
            'net_treasury_wu' => $netTreasury,
            'net_escrow_wu' => $netEscrow,
            'net_great_work_wu' => $netGw,
            'delta' => $delta,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findIdempotentResult(string $key): ?array
    {
        $stmt = $this->pdo->prepare('SELECT response_json FROM ledger_idempotency_keys WHERE idempotency_key = :k');
        $stmt->execute(['k' => $key]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $result
     */
    public function recordIdempotentResult(string $key, string $eventType, array $result): void
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO ledger_idempotency_keys (idempotency_key, event_type, response_json)
             VALUES (:k, :et, :resp)'
        );
        $ins->execute([
            'k' => $key,
            'et' => $eventType,
            'resp' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }

    /** @return array<string, mixed> */
    private function getZoneRow(string $zoneId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM zones WHERE id = :id OR slug = :slug LIMIT 1');
        $stmt->execute(['id' => $zoneId, 'slug' => $zoneId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'ZONE_NOT_FOUND', "Zone not found: {$zoneId}");
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function getListingRow(string $listingId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM market_listings WHERE id = :id');
        $stmt->execute(['id' => $listingId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'LISTING_NOT_FOUND', 'Market listing not found.');
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function getListing(string $listingId): array
    {
        return $this->formatListing($this->getListingRow($listingId));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatListing(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'seller_id' => (string) $row['seller_id'],
            'buyer_id' => $row['buyer_id'] !== null ? (string) $row['buyer_id'] : null,
            'item_id' => (string) $row['item_id'],
            'item_type' => (string) $row['item_type'],
            'item_subtype' => $row['item_subtype'] !== null ? (string) $row['item_subtype'] : null,
            'quality' => $row['quality'] !== null ? (string) $row['quality'] : null,
            'price_wu' => round((float) $row['price_wu'], 6),
            'quantity' => (int) $row['quantity'],
            'status' => (string) $row['status'],
            'created_at' => $row['created_at'],
            'sold_at' => $row['sold_at'],
        ];
    }
}
