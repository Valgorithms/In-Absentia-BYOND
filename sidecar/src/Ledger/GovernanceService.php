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

    public function __construct(
        private readonly PDO $pdo,
        private readonly AccountService $accounts,
        private readonly WebSocketHub $wsHub,
        private readonly ?TopicClient $topicClient = null,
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
