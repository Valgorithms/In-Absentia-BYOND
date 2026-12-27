<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Ledger;

use InAbsentia\Sidecar\Database\Uuid;
use PDO;

final class AuditService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Record an immutable audit trail event with optional before/after JSON snapshots.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function record(
        ?string $accountId,
        ?string $characterId,
        string $entityType,
        string $entityId,
        string $eventType,
        ?array $before = null,
        ?array $after = null,
    ): string {
        $id = Uuid::v4();
        $ins = $this->pdo->prepare(
            'INSERT INTO audit_events (id, account_id, character_id, entity_type, entity_id, event_type, before_json, after_json)
             VALUES (:id, :aid, :cid, :et, :eid, :ev, :bj, :aj)'
        );
        $ins->execute([
            'id' => $id,
            'aid' => $accountId,
            'cid' => $characterId,
            'et' => $entityType,
            'eid' => $entityId,
            'ev' => $eventType,
            'bj' => $before !== null ? json_encode($before, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null,
            'aj' => $after !== null ? json_encode($after, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null,
        ]);

        return $id;
    }

    /**
     * Query audit events scoped to an account, optionally filtered by character, entity, or event type.
     *
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function listEvents(string $accountId, array $filters = []): array
    {
        $sql = 'SELECT * FROM audit_events WHERE account_id = :aid';
        $params = ['aid' => $accountId];

        if (!empty($filters['character_id'])) {
            $sql .= ' AND character_id = :cid';
            $params['cid'] = (string) $filters['character_id'];
        }
        if (!empty($filters['entity_id'])) {
            $sql .= ' AND entity_id = :eid';
            $params['eid'] = (string) $filters['entity_id'];
        }
        if (!empty($filters['entity_type'])) {
            $sql .= ' AND entity_type = :et';
            $params['et'] = (string) $filters['entity_type'];
        }
        if (!empty($filters['event_type'])) {
            $sql .= ' AND event_type = :ev';
            $params['ev'] = (string) $filters['event_type'];
        }

        $limit = max(1, min(200, (int) ($filters['limit'] ?? 50)));
        $sql .= ' ORDER BY created_at DESC LIMIT ' . $limit;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'account_id' => $row['account_id'] !== null ? (string) $row['account_id'] : null,
                'character_id' => $row['character_id'] !== null ? (string) $row['character_id'] : null,
                'entity_type' => (string) $row['entity_type'],
                'entity_id' => (string) $row['entity_id'],
                'event_type' => (string) $row['event_type'],
                'before' => $row['before_json'] !== null ? json_decode((string) $row['before_json'], true) : null,
                'after' => $row['after_json'] !== null ? json_decode((string) $row['after_json'], true) : null,
                'created_at' => $row['created_at'],
            ];
        }

        return $out;
    }
}
