<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Ledger;

use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Database\Uuid;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\HttpException;
use PDO;

final class GovernanceService
{
    public const MIN_TAX_RATE = 0.0;
    public const MAX_TAX_RATE = 0.25;
    public const MIN_VOTER_CIVIC_WU = 10.0;
    public const MIN_CANDIDATE_CIVIC_WU = 25.0;
    public const MIN_CANDIDATE_PRESTIGE = 40;

    public function __construct(
        private readonly PDO $pdo,
        private readonly AccountService $accounts,
        private readonly WebSocketHub $wsHub,
        private readonly ?TopicClient $topicClient = null,
        private readonly ?AuditService $audit = null,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listOffices(?string $zoneId = null): array
    {
        $sql = 'SELECT * FROM governance_offices';
        $params = [];
        if ($zoneId !== null && $zoneId !== '') {
            $sql .= ' WHERE zone_id = :zid';
            $params['zid'] = $zoneId;
        }
        $sql .= ' ORDER BY title ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'zone_id' => (string) $row['zone_id'],
                'title' => (string) $row['title'],
                'holder_id' => $row['holder_id'] !== null ? (string) $row['holder_id'] : null,
                'term_start' => $row['term_start'],
                'term_end' => $row['term_end'],
                'powers' => json_decode((string) $row['powers_json'], true) ?: [],
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listElections(?string $zoneId = null): array
    {
        $sql = 'SELECT * FROM elections';
        $params = [];
        if ($zoneId !== null && $zoneId !== '') {
            $sql .= ' WHERE zone_id = :zid';
            $params['zid'] = $zoneId;
        }
        $sql .= ' ORDER BY voting_start DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->formatElection($row);
        }

        return $out;
    }

    /**
     * Cast a ballot in an open election (one vote per living character per election).
     *
     * @return array<string, mixed>
     */
    public function castVote(
        string $accountId,
        string $electionId,
        string $voterCharacterId,
        string $candidateCharacterId,
    ): array {
        $voter = $this->accounts->assertCharacterOwnedBy($voterCharacterId, $accountId);
        if ((string) $voter['status'] !== 'alive') {
            throw new HttpException(422, 'CHARACTER_NOT_ALIVE', 'Only living characters may vote.');
        }
        $voterWu = (float) ($voter['wu_earned_total'] ?? 0.0);
        if ($voterWu < self::MIN_VOTER_CIVIC_WU) {
            throw new HttpException(
                422,
                'INSUFFICIENT_CIVIC_WU',
                sprintf('Voting requires at least %.1f earned civic WU (character has %.2f WU).', self::MIN_VOTER_CIVIC_WU, $voterWu)
            );
        }

        $stmt = $this->pdo->prepare('SELECT * FROM elections WHERE id = :id');
        $stmt->execute(['id' => $electionId]);
        $election = $stmt->fetch();
        if ($election === false) {
            throw new HttpException(404, 'ELECTION_NOT_FOUND', 'Election not found.');
        }
        if ((string) $election['status'] !== 'open') {
            throw new HttpException(409, 'ELECTION_NOT_OPEN', 'Voting is closed for this election.');
        }

        $candidates = json_decode((string) $election['candidates_json'], true) ?: [];
        if ($candidates !== [] && !in_array($candidateCharacterId, $candidates, true)) {
            throw new HttpException(422, 'INVALID_CANDIDATE', 'Selected candidate is not standing in this election.');
        }

        $dup = $this->pdo->prepare(
            'SELECT 1 FROM election_votes WHERE election_id = :eid AND voter_character_id = :vid'
        );
        $dup->execute(['eid' => $electionId, 'vid' => $voterCharacterId]);
        if ($dup->fetchColumn() !== false) {
            throw new HttpException(409, 'ALREADY_VOTED', 'This character has already cast a ballot in this election.');
        }

        $this->pdo->beginTransaction();
        try {
            $ins = $this->pdo->prepare(
                'INSERT INTO election_votes (election_id, voter_character_id, candidate_character_id)
                 VALUES (:eid, :vid, :cid)'
            );
            $ins->execute([
                'eid' => $electionId,
                'vid' => $voterCharacterId,
                'cid' => $candidateCharacterId,
            ]);

            $tally = $this->tallyElection($electionId);
            $upd = $this->pdo->prepare('UPDATE elections SET results_json = :res WHERE id = :eid');
            $upd->execute([
                'res' => json_encode($tally, JSON_THROW_ON_ERROR),
                'eid' => $electionId,
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'election_id' => $electionId,
            'voter_character_id' => $voterCharacterId,
            'candidate_character_id' => $candidateCharacterId,
            'tally' => $tally,
        ];
    }

    /**
     * Nominate a living character as candidate in an open election (enforces min_prestige & min_civic_wu).
     *
     * @return array<string, mixed>
     */
    public function nominateCandidate(string $accountId, string $electionId, string $characterId): array
    {
        $char = $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        if ((string) $char['status'] !== 'alive') {
            throw new HttpException(422, 'CHARACTER_NOT_ALIVE', 'Only living characters may stand for office.');
        }

        $account = $this->accounts->getAccount($accountId);
        if ((int) $account['prestige'] < self::MIN_CANDIDATE_PRESTIGE) {
            throw new HttpException(
                422,
                'INSUFFICIENT_PRESTIGE',
                sprintf('Standing for office requires at least %d account prestige.', self::MIN_CANDIDATE_PRESTIGE)
            );
        }
        $earnedWu = (float) ($char['wu_earned_total'] ?? 0.0);
        if ($earnedWu < self::MIN_CANDIDATE_CIVIC_WU) {
            throw new HttpException(
                422,
                'INSUFFICIENT_CIVIC_WU',
                sprintf('Standing for office requires at least %.1f earned civic WU.', self::MIN_CANDIDATE_CIVIC_WU)
            );
        }

        $stmt = $this->pdo->prepare('SELECT * FROM elections WHERE id = :id');
        $stmt->execute(['id' => $electionId]);
        $election = $stmt->fetch();
        if ($election === false) {
            throw new HttpException(404, 'ELECTION_NOT_FOUND', 'Election not found.');
        }
        if ((string) $election['status'] !== 'open') {
            throw new HttpException(409, 'ELECTION_NOT_OPEN', 'Nominations are closed for this election.');
        }

        $candidates = json_decode((string) $election['candidates_json'], true) ?: [];
        if (!in_array($characterId, $candidates, true)) {
            $candidates[] = $characterId;
            $this->pdo->beginTransaction();
            try {
                $ins = $this->pdo->prepare(
                    'INSERT OR IGNORE INTO election_candidates (election_id, character_id) VALUES (:eid, :cid)'
                );
                // Portable check so Postgres works cleanly too
                $chk = $this->pdo->prepare('SELECT 1 FROM election_candidates WHERE election_id = :eid AND character_id = :cid');
                $chk->execute(['eid' => $electionId, 'cid' => $characterId]);
                if ($chk->fetchColumn() === false) {
                    $ins2 = $this->pdo->prepare('INSERT INTO election_candidates (election_id, character_id) VALUES (:eid, :cid)');
                    $ins2->execute(['eid' => $electionId, 'cid' => $characterId]);
                }

                $upd = $this->pdo->prepare('UPDATE elections SET candidates_json = :cj WHERE id = :eid');
                $upd->execute(['cj' => json_encode($candidates, JSON_THROW_ON_ERROR), 'eid' => $electionId]);
                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }

        return [
            'election_id' => $electionId,
            'candidate_character_id' => $characterId,
            'candidates' => $candidates,
        ];
    }

    /**
     * Close an open election, install the winner into governance_offices, sync active office buffs to BYOND,
     * and record the milestone in the Living Chronicle.
     *
     * @return array<string, mixed>
     */
    public function closeElection(string $electionId, ?DiscoveryAndNationService $nation = null): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM elections WHERE id = :id');
        $stmt->execute(['id' => $electionId]);
        $election = $stmt->fetch();
        if ($election === false) {
            throw new HttpException(404, 'ELECTION_NOT_FOUND', 'Election not found.');
        }
        if ((string) $election['status'] !== 'open') {
            throw new HttpException(409, 'ELECTION_ALREADY_CLOSED', 'Election is already closed.');
        }

        $tally = $this->tallyElection($electionId);
        arsort($tally);
        $winnerId = $tally !== [] ? (string) array_key_first($tally) : null;
        $now = gmdate('c');
        $termEnd = gmdate('c', time() + 14 * 86400);

        $zoneStmt = $this->pdo->prepare('SELECT id, slug FROM zones WHERE id = :zid');
        $zoneStmt->execute(['zid' => $election['zone_id']]);
        $zoneRow = $zoneStmt->fetch();
        $zoneSlug = is_array($zoneRow) ? (string) $zoneRow['slug'] : 'ironhaven';

        $this->pdo->beginTransaction();
        try {
            $updEl = $this->pdo->prepare('UPDATE elections SET status = :st, results_json = :res, voting_end = :ve WHERE id = :eid');
            $updEl->execute([
                'st' => 'closed',
                'res' => json_encode($tally, JSON_THROW_ON_ERROR),
                've' => $now,
                'eid' => $electionId,
            ]);

            if ($winnerId !== null) {
                $updOff = $this->pdo->prepare(
                    'UPDATE governance_offices SET holder_id = :hid, term_start = :ts, term_end = :te WHERE id = :oid'
                );
                $updOff->execute([
                    'hid' => $winnerId,
                    'ts' => $now,
                    'te' => $termEnd,
                    'oid' => $election['office_id'],
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $offices = $this->listOffices((string) $election['zone_id']);
        $byondSync = null;
        if ($this->topicClient !== null) {
            try {
                $byondSync = $this->topicClient->officeBuffsSync($zoneSlug, $offices, $winnerId ?? 'system');
            } catch (\Throwable $e) {
                $byondSync = ['synced' => false, 'detail' => $e->getMessage()];
            }
        }

        if ($winnerId !== null && $nation !== null) {
            $nation->recordChronicle(
                (string) $election['zone_id'],
                'election_won',
                'Civic Election Concluded',
                "Character {$winnerId} won election {$electionId} with {$tally[$winnerId]} vote(s) and assumed civic office.",
                $winnerId,
                ['election_id' => $electionId, 'office_id' => $election['office_id'], 'tally' => $tally]
            );
        }

        return [
            'election_id' => $electionId,
            'status' => 'closed',
            'winner_character_id' => $winnerId,
            'tally' => $tally,
            'byond_sync' => $byondSync,
        ];
    }

    // -------------------------------------------------------------------------
    // Treasury Spending Bounties (Wave A)
    // -------------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function listBounties(?string $zoneId = null, ?string $status = 'open'): array
    {
        $sql = 'SELECT * FROM treasury_bounties WHERE 1=1';
        $params = [];
        if ($zoneId !== null && $zoneId !== '') {
            $zStmt = $this->pdo->prepare('SELECT id FROM zones WHERE id = :v OR slug = :v2 LIMIT 1');
            $zStmt->execute(['v' => $zoneId, 'v2' => $zoneId]);
            $resolved = $zStmt->fetchColumn();
            $sql .= ' AND zone_id = :zid';
            $params['zid'] = is_string($resolved) ? $resolved : $zoneId;
        }
        if ($status !== null && $status !== '') {
            $sql .= ' AND status = :st';
            $params['st'] = $status;
        }
        $sql .= ' ORDER BY created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->formatBounty($row);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createBounty(string $accountId, array $input): array
    {
        $charId = (string) ($input['character_id'] ?? '');
        $title = trim((string) ($input['title'] ?? ''));
        $rewardWu = round((float) ($input['reward_wu'] ?? 0.0), 6);
        if ($charId === '' || $title === '' || $rewardWu <= 0.0) {
            throw new HttpException(400, 'INVALID_BOUNTY', 'character_id, title, and positive reward_wu are required.');
        }
        $this->accounts->assertCharacterOwnedBy($charId, $accountId);

        $zoneRef = (string) ($input['zone_id'] ?? 'ironhaven');
        $zStmt = $this->pdo->prepare('SELECT id, treasury_wu FROM zones WHERE id = :v OR slug = :v2 LIMIT 1');
        $zStmt->execute(['v' => $zoneRef, 'v2' => $zoneRef]);
        $zone = $zStmt->fetch();
        if ($zone === false) {
            throw new HttpException(404, 'ZONE_NOT_FOUND', "Zone not found: {$zoneRef}");
        }
        $zoneId = (string) $zone['id'];

        $offStmt = $this->pdo->prepare('SELECT id FROM governance_offices WHERE zone_id = :zid AND holder_id = :cid LIMIT 1');
        $offStmt->execute(['zid' => $zoneId, 'cid' => $charId]);
        if ($offStmt->fetchColumn() === false) {
            throw new HttpException(403, 'NOT_OFFICE_HOLDER', 'Only an active civic office holder may post Treasury bounties.');
        }
        if ((float) $zone['treasury_wu'] < $rewardWu) {
            throw new HttpException(422, 'INSUFFICIENT_TREASURY', 'Civic treasury lacks sufficient WU for this bounty.');
        }

        $bountyId = Uuid::v4();
        $ins = $this->pdo->prepare(
            'INSERT INTO treasury_bounties (id, zone_id, created_by, title, description, reward_wu, target_contract_type, target_item_type, required_quantity, status)
             VALUES (:id, :zid, :by, :title, :desc, :rw, :tct, :tit, :qty, :st)'
        );
        $ins->execute([
            'id' => $bountyId,
            'zid' => $zoneId,
            'by' => $charId,
            'title' => substr($title, 0, 120),
            'desc' => substr((string) ($input['description'] ?? ''), 0, 500),
            'rw' => $rewardWu,
            'tct' => isset($input['target_contract_type']) ? (string) $input['target_contract_type'] : null,
            'tit' => isset($input['target_item_type']) ? (string) $input['target_item_type'] : null,
            'qty' => max(1, (int) ($input['required_quantity'] ?? 1)),
            'st' => 'open',
        ]);

        $bounty = $this->getBounty($bountyId);
        $this->audit?->record($accountId, $charId, 'bounty', $bountyId, 'bounty.created', null, $bounty);
        $this->wsHub->publish('zone:' . $zoneId, 'governance.bounty_posted', $bounty);

        return $bounty;
    }

    /**
     * Claim an open Treasury bounty: ACID debit from zones.treasury_wu, credit to claimant wallet_wu,
     * and immutable wu_transactions record.
     *
     * @param array<string, mixed> $evidence
     * @return array<string, mixed>
     */
    public function claimBounty(string $accountId, string $bountyId, string $claimantCharId, array $evidence = []): array
    {
        $this->accounts->assertCharacterOwnedBy($claimantCharId, $accountId);
        $bStmt = $this->pdo->prepare('SELECT * FROM treasury_bounties WHERE id = :id');
        $bStmt->execute(['id' => $bountyId]);
        $bounty = $bStmt->fetch();
        if ($bounty === false) {
            throw new HttpException(404, 'BOUNTY_NOT_FOUND', 'Treasury bounty not found.');
        }
        if ((string) $bounty['status'] !== 'open') {
            throw new HttpException(409, 'BOUNTY_NOT_OPEN', 'Treasury bounty is already claimed or closed.');
        }

        $rewardWu = (float) $bounty['reward_wu'];
        $zoneId = (string) $bounty['zone_id'];
        $txId = Uuid::v4();
        $claimId = Uuid::v4();
        $now = gmdate('c');

        $this->pdo->beginTransaction();
        try {
            $updB = $this->pdo->prepare('UPDATE treasury_bounties SET status = :st, closed_at = :ts WHERE id = :id AND status = :prev');
            $updB->execute(['st' => 'claimed', 'ts' => $now, 'id' => $bountyId, 'prev' => 'open']);
            if ($updB->rowCount() === 0) {
                throw new HttpException(409, 'BOUNTY_NOT_OPEN', 'Treasury bounty was already claimed.');
            }

            $debit = $this->pdo->prepare(
                'UPDATE zones SET treasury_wu = treasury_wu - :amt, updated_at = :ua WHERE id = :zid AND treasury_wu >= :amt2'
            );
            $debit->execute(['amt' => $rewardWu, 'ua' => $now, 'zid' => $zoneId, 'amt2' => $rewardWu]);
            if ($debit->rowCount() === 0) {
                throw new HttpException(422, 'INSUFFICIENT_TREASURY', 'Civic treasury lacks sufficient WU to pay bounty.');
            }

            $credit = $this->pdo->prepare('UPDATE characters SET wallet_wu = wallet_wu + :amt WHERE id = :cid');
            $credit->execute(['amt' => $rewardWu, 'cid' => $claimantCharId]);

            $insTx = $this->pdo->prepare(
                'INSERT INTO wu_transactions (id, from_type, from_id, to_type, to_id, amount, reason, metadata_json)
                 VALUES (:id, :ft, :fid, :tt, :tid, :amt, :reason, :meta)'
            );
            $insTx->execute([
                'id' => $txId,
                'ft' => 'TREASURY',
                'fid' => $zoneId,
                'tt' => 'CHARACTER',
                'tid' => $claimantCharId,
                'amt' => $rewardWu,
                'reason' => 'civic_bounty_payout',
                'meta' => json_encode(['bounty_id' => $bountyId, 'title' => $bounty['title']], JSON_THROW_ON_ERROR),
            ]);

            $insClaim = $this->pdo->prepare(
                'INSERT INTO bounty_claims (id, bounty_id, character_id, amount_wu, transaction_id, evidence_json)
                 VALUES (:id, :bid, :cid, :amt, :txid, :ev)'
            );
            $insClaim->execute([
                'id' => $claimId,
                'bid' => $bountyId,
                'cid' => $claimantCharId,
                'amt' => $rewardWu,
                'txid' => $txId,
                'ev' => json_encode($evidence, JSON_THROW_ON_ERROR),
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $settled = $this->getBounty($bountyId);
        $this->audit?->record($accountId, $claimantCharId, 'bounty', $bountyId, 'bounty.claimed', ['status' => 'open'], $settled);

        return [
            'claim_id' => $claimId,
            'bounty' => $settled,
            'amount_wu' => $rewardWu,
            'transaction_id' => $txId,
        ];
    }

    /** @return array<string, mixed> */
    private function getBounty(string $bountyId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM treasury_bounties WHERE id = :id');
        $stmt->execute(['id' => $bountyId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'BOUNTY_NOT_FOUND', 'Treasury bounty not found.');
        }

        return $this->formatBounty($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatBounty(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'zone_id' => (string) $row['zone_id'],
            'created_by' => (string) $row['created_by'],
            'title' => (string) $row['title'],
            'description' => (string) $row['description'],
            'reward_wu' => round((float) $row['reward_wu'], 6),
            'target_contract_type' => $row['target_contract_type'] !== null ? (string) $row['target_contract_type'] : null,
            'target_item_type' => $row['target_item_type'] !== null ? (string) $row['target_item_type'] : null,
            'required_quantity' => (int) $row['required_quantity'],
            'status' => (string) $row['status'],
            'created_at' => $row['created_at'],
            'closed_at' => $row['closed_at'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPolicies(?string $zoneId = null): array
    {
        $sql = 'SELECT * FROM governance_policies';
        $params = [];
        if ($zoneId !== null && $zoneId !== '') {
            $sql .= ' WHERE zone_id = :zid';
            $params['zid'] = $zoneId;
        }
        $sql .= ' ORDER BY created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'zone_id' => (string) $row['zone_id'],
                'office_id' => (string) $row['office_id'],
                'proposed_by' => (string) $row['proposed_by'],
                'policy_type' => (string) $row['policy_type'],
                'payload' => json_decode((string) $row['payload_json'], true) ?: [],
                'status' => (string) $row['status'],
                'created_at' => $row['created_at'],
            ];
        }

        return $out;
    }

    /**
     * Propose and enact a civic policy (office holders only; enforces 0%..25% tax bounds and syncs to BYOND).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function proposePolicy(
        string $accountId,
        string $characterId,
        string $zoneId,
        string $policyType,
        array $payload,
    ): array {
        $this->accounts->assertCharacterOwnedBy($characterId, $accountId);

        $zoneStmt = $this->pdo->prepare('SELECT id, slug FROM zones WHERE id = :v OR slug = :v2 LIMIT 1');
        $zoneStmt->execute(['v' => $zoneId, 'v2' => $zoneId]);
        $zoneRow = $zoneStmt->fetch();
        if ($zoneRow === false) {
            throw new HttpException(404, 'ZONE_NOT_FOUND', "Zone not found: {$zoneId}");
        }
        $resolvedZoneId = (string) $zoneRow['id'];
        $zoneSlug = (string) $zoneRow['slug'];

        $officeStmt = $this->pdo->prepare(
            'SELECT * FROM governance_offices WHERE zone_id = :zid AND holder_id = :cid LIMIT 1'
        );
        $officeStmt->execute(['zid' => $resolvedZoneId, 'cid' => $characterId]);
        $office = $officeStmt->fetch();
        if ($office === false) {
            throw new HttpException(403, 'NOT_OFFICE_HOLDER', 'Only an active civic office holder for this zone may enact policies.');
        }

        // Normalize policy aliases so Sidecar and BYOND agree on tax_rate/set_tax_rate, etc.
        $canonicalPolicy = match ($policyType) {
            'tax_rate' => 'set_tax_rate',
            'building_designation' => 'public_designation',
            'public_priority' => 'building_priority',
            default => $policyType,
        };

        $powers = json_decode((string) $office['powers_json'], true) ?: [];
        if (!in_array($canonicalPolicy, $powers, true) && !in_array($policyType, $powers, true) && !in_array('*', $powers, true)) {
            throw new HttpException(403, 'INSUFFICIENT_OFFICE_POWER', "Office lacks authority for policy '{$policyType}'.");
        }

        if ($canonicalPolicy === 'set_tax_rate') {
            if (!isset($payload['tax_rate']) || !is_numeric($payload['tax_rate'])) {
                throw new HttpException(400, 'INVALID_TAX_RATE', 'Numeric tax_rate is required.');
            }
            $taxRate = (float) $payload['tax_rate'];
            if ($taxRate < self::MIN_TAX_RATE || $taxRate > self::MAX_TAX_RATE) {
                throw new HttpException(
                    422,
                    'TAX_RATE_OUT_OF_BOUNDS',
                    sprintf('Tax rate must be between %.2f and %.2f (0%%-25%%).', self::MIN_TAX_RATE, self::MAX_TAX_RATE)
                );
            }
            $payload['tax_rate'] = round($taxRate, 4);
        }

        $policyId = Uuid::v4();
        $this->pdo->beginTransaction();
        try {
            if ($canonicalPolicy === 'set_tax_rate') {
                $upd = $this->pdo->prepare('UPDATE zones SET tax_rate = :rate, updated_at = :now WHERE id = :zid');
                $upd->execute([
                    'rate' => $payload['tax_rate'],
                    'now' => gmdate('c'),
                    'zid' => $resolvedZoneId,
                ]);
            }

            $ins = $this->pdo->prepare(
                'INSERT INTO governance_policies (id, zone_id, office_id, proposed_by, policy_type, payload_json, status)
                 VALUES (:id, :zid, :oid, :by, :pt, :payload, :st)'
            );
            $ins->execute([
                'id' => $policyId,
                'zid' => $resolvedZoneId,
                'oid' => $office['id'],
                'by' => $characterId,
                'pt' => $canonicalPolicy,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'st' => 'enacted',
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $byondSync = null;
        if ($this->topicClient !== null) {
            try {
                // BYOND ia_zone_get() keys zones by slug (e.g. "ironhaven")
                $byondSync = $this->topicClient->governanceApply($zoneSlug, $canonicalPolicy, $payload, $characterId);
            } catch (\Throwable $e) {
                $byondSync = ['synced' => false, 'detail' => $e->getMessage()];
            }
        }

        $policy = [
            'id' => $policyId,
            'zone_id' => $resolvedZoneId,
            'zone_slug' => $zoneSlug,
            'office_id' => (string) $office['id'],
            'proposed_by' => $characterId,
            'policy_type' => $canonicalPolicy,
            'payload' => $payload,
            'status' => 'enacted',
            'byond_sync' => $byondSync,
        ];

        $this->wsHub->publish('zone:' . $resolvedZoneId, 'governance.policy_enacted', $policy);
        $this->wsHub->publish('world', 'governance.policy_enacted', $policy);

        return $policy;
    }

    /**
     * @return array<string, int>
     */
    private function tallyElection(string $electionId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT candidate_character_id, COUNT(*) AS votes FROM election_votes WHERE election_id = :eid GROUP BY candidate_character_id'
        );
        $stmt->execute(['eid' => $electionId]);
        $tally = [];
        foreach ($stmt->fetchAll() as $row) {
            $tally[(string) $row['candidate_character_id']] = (int) $row['votes'];
        }

        return $tally;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatElection(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'office_id' => (string) $row['office_id'],
            'zone_id' => (string) $row['zone_id'],
            'status' => (string) $row['status'],
            'voting_start' => $row['voting_start'],
            'voting_end' => $row['voting_end'],
            'candidates' => json_decode((string) $row['candidates_json'], true) ?: [],
            'results' => json_decode((string) $row['results_json'], true) ?: [],
        ];
    }
}
