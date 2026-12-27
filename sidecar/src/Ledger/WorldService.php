<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Ledger;

use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Database\Uuid;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\HttpException;
use PDO;

final class WorldService
{
    public const DEFAULT_ZONE_ID = '00000000-0000-4000-8000-000000000001';

    public function __construct(
        private readonly PDO $pdo,
        private readonly GameDataLoader $gamedata,
    ) {
    }

    /**
     * Seeds the default Ironhaven Core zone, Town Hall Chalice, buildings, workstations, stockpile,
     * governance office/election, and next scheduled raid if the world table is empty.
     */
    public function seedDefaultWorldIfEmpty(): string
    {
        $count = (int) ($this->pdo->query('SELECT COUNT(*) FROM zones')->fetchColumn() ?: 0);
        if ($count > 0) {
            return (string) $this->pdo->query('SELECT id FROM zones ORDER BY slug ASC LIMIT 1')->fetchColumn();
        }

        $zoneId = self::DEFAULT_ZONE_ID;
        $this->pdo->beginTransaction();
        try {
            $insZone = $this->pdo->prepare(
                'INSERT INTO zones (id, slug, name, prosperity, morale, mana_level, mana_capacity, treasury_wu, tax_rate)
                 VALUES (:id, :slug, :name, 120.0, 92.0, 780.0, 1000.0, 250.0, 0.05)'
            );
            $insZone->execute(['id' => $zoneId, 'slug' => 'ironhaven', 'name' => 'Ironhaven Core']);

            $insChalice = $this->pdo->prepare(
                'INSERT INTO zone_chalice_state (zone_id, mana_charge, mana_capacity, ward_radius, miasma_pressure, resurrection_stability)
                 VALUES (:zid, 85.0, 100.0, 18.0, 0.12, 0.95)'
            );
            $insChalice->execute(['zid' => $zoneId]);

            foreach (['town_hall', 'basic_forge', 'analysis_bench', 'guild_sanctum', 'wall_segment'] as $bType) {
                $def = $this->gamedata->building($bType);
                if ($def === null) {
                    continue;
                }
                $buildingId = Uuid::v4();
                $insB = $this->pdo->prepare(
                    'INSERT INTO buildings (id, zone_id, type, name, condition, health, max_health, metadata)
                     VALUES (:id, :zid, :type, :name, :cond, :hp, :mhp, :meta)'
                );
                $insB->execute([
                    'id' => $buildingId,
                    'zid' => $zoneId,
                    'type' => $bType,
                    'name' => (string) $def['name'],
                    'cond' => 'functional',
                    'hp' => (float) $def['max_integrity'],
                    'mhp' => (float) $def['max_integrity'],
                    'meta' => json_encode(['tier' => $def['tier'] ?? 1, 'category' => $def['category'] ?? 'civic'], JSON_THROW_ON_ERROR),
                ]);

                foreach (($def['workstations'] ?? []) as $ws) {
                    $insWs = $this->pdo->prepare(
                        'INSERT INTO workstations (id, building_id, type, name, contributor_slots, min_contributors, condition)
                         VALUES (:id, :bid, :type, :name, :slots, :minc, :cond)'
                    );
                    $insWs->execute([
                        'id' => Uuid::v4(),
                        'bid' => $buildingId,
                        'type' => (string) $ws['type'],
                        'name' => (string) $ws['name'],
                        'slots' => (int) ($ws['contributor_slots'] ?? 1),
                        'minc' => (int) ($ws['min_contributors'] ?? 1),
                        'cond' => 'functional',
                    ]);
                }
            }

            foreach (['iron_ingot' => 25, 'coal' => 40, 'flux' => 10, 'leather_strip' => 10, 'mana_crystal' => 8, 'stone_block' => 20] as $mat => $qty) {
                $insInv = $this->pdo->prepare(
                    'INSERT INTO inventory_items (id, owner_type, owner_id, item_type, quantity, metadata)
                     VALUES (:id, :ot, :oid, :it, :qty, :meta)'
                );
                $insInv->execute([
                    'id' => Uuid::v4(),
                    'ot' => 'stockpile',
                    'oid' => $zoneId,
                    'it' => $mat,
                    'qty' => $qty,
                    'meta' => '{}',
                ]);
            }

            $officeId = Uuid::v4();
            $insOff = $this->pdo->prepare(
                'INSERT INTO governance_offices (id, zone_id, title, holder_id, powers_json)
                 VALUES (:id, :zid, :title, NULL, :powers)'
            );
            $insOff->execute([
                'id' => $officeId,
                'zid' => $zoneId,
                'title' => 'High Steward of Ironhaven',
                'powers' => json_encode(['set_tax_rate', 'building_priority', 'public_designation'], JSON_THROW_ON_ERROR),
            ]);

            $insEl = $this->pdo->prepare(
                'INSERT INTO elections (id, office_id, zone_id, status, voting_start, voting_end, candidates_json, results_json)
                 VALUES (:id, :oid, :zid, :st, :vs, :ve, :cand, :res)'
            );
            $insEl->execute([
                'id' => Uuid::v4(),
                'oid' => $officeId,
                'zid' => $zoneId,
                'st' => 'open',
                'vs' => gmdate('c'),
                've' => gmdate('c', time() + 604800),
                'cand' => '[]',
                'res' => '{}',
            ]);

            $insRaid = $this->pdo->prepare(
                'INSERT INTO raids (id, zone_id, scheduled_at, status, threat_level, scaling_factors_json)
                 VALUES (:id, :zid, :sched, :st, 1.25, :sf)'
            );
            $insRaid->execute([
                'id' => Uuid::v4(),
                'zid' => $zoneId,
                'sched' => gmdate('c', time() + 14400),
                'st' => 'scheduled',
                'sf' => json_encode(['chalice_charge' => 85.0, 'miasma_pressure' => 0.12], JSON_THROW_ON_ERROR),
            ]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $zoneId;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listZones(): array
    {
        $stmt = $this->pdo->query(
            'SELECT z.*, c.mana_charge, c.mana_capacity AS chalice_capacity, c.ward_radius,
                    c.miasma_pressure, c.resurrection_stability, c.open_contract_id
             FROM zones z
             LEFT JOIN zone_chalice_state c ON c.zone_id = z.id
             ORDER BY z.slug ASC'
        );
        $out = [];
        foreach (($stmt ? $stmt->fetchAll() : []) as $row) {
            $out[] = $this->formatZoneRow($row);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function getZone(string $idOrSlug): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT z.*, c.mana_charge, c.mana_capacity AS chalice_capacity, c.ward_radius,
                    c.miasma_pressure, c.resurrection_stability, c.open_contract_id
             FROM zones z
             LEFT JOIN zone_chalice_state c ON c.zone_id = z.id
             WHERE z.id = :id OR z.slug = :slug LIMIT 1'
        );
        $stmt->execute(['id' => $idOrSlug, 'slug' => $idOrSlug]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'ZONE_NOT_FOUND', "Zone not found: {$idOrSlug}");
        }

        return $this->formatZoneRow($row);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getZoneBuildings(string $idOrSlug): array
    {
        $zone = $this->getZone($idOrSlug);
        $bStmt = $this->pdo->prepare('SELECT * FROM buildings WHERE zone_id = :zid ORDER BY name ASC');
        $bStmt->execute(['zid' => $zone['id']]);
        $wsStmt = $this->pdo->prepare('SELECT * FROM workstations WHERE building_id = :bid');

        $out = [];
        foreach ($bStmt->fetchAll() as $b) {
            $wsStmt->execute(['bid' => $b['id']]);
            $out[] = [
                'id' => (string) $b['id'],
                'zone_id' => (string) $b['zone_id'],
                'type' => (string) $b['type'],
                'name' => (string) $b['name'],
                'condition' => (string) $b['condition'],
                'health' => (float) $b['health'],
                'max_health' => (float) $b['max_health'],
                'metadata' => json_decode((string) $b['metadata'], true) ?: [],
                'workstations' => $wsStmt->fetchAll(),
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getZoneStockpile(string $idOrSlug): array
    {
        $zone = $this->getZone($idOrSlug);
        $stmt = $this->pdo->prepare(
            'SELECT id, item_type, item_subtype, quality, quantity, reserved_by
             FROM inventory_items
             WHERE owner_type = :ot AND owner_id = :oid
             ORDER BY item_type ASC'
        );
        $stmt->execute(['ot' => 'stockpile', 'oid' => $zone['id']]);

        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>
     */
    public function getZoneMana(string $idOrSlug): array
    {
        $zone = $this->getZone($idOrSlug);

        return [
            'zone_id' => $zone['id'],
            'mana_level' => $zone['mana_level'],
            'mana_capacity' => $zone['mana_capacity'],
            'chalice' => $zone['chalice'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getZoneChalice(string $idOrSlug): array
    {
        $zone = $this->getZone($idOrSlug);

        return array_merge(['zone_id' => $zone['id'], 'zone_name' => $zone['name']], $zone['chalice']);
    }

    /**
     * @return array<string, mixed>
     */
    public function getZoneTreasury(string $idOrSlug): array
    {
        $zone = $this->getZone($idOrSlug);
        $stmt = $this->pdo->prepare(
            'SELECT * FROM wu_transactions
             WHERE (to_type = :t1 AND to_id = :z1) OR (from_type = :t2 AND from_id = :z2)
             ORDER BY timestamp DESC LIMIT 25'
        );
        $stmt->execute(['t1' => 'TREASURY', 'z1' => $zone['id'], 't2' => 'TREASURY', 'z2' => $zone['id']]);

        return [
            'zone_id' => $zone['id'],
            'treasury_wu' => $zone['treasury_wu'],
            'tax_rate' => $zone['tax_rate'],
            'recent_transactions' => $stmt->fetchAll(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getWorldEvents(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM world_events ORDER BY created_at DESC LIMIT :lim');
        $stmt->bindValue(':lim', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'zone_id' => $row['zone_id'] !== null ? (string) $row['zone_id'] : null,
                'event_type' => (string) $row['event_type'],
                'summary' => (string) $row['summary'],
                'payload' => json_decode((string) $row['payload_json'], true) ?: [],
                'created_at' => $row['created_at'],
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getNextRaid(?string $zoneId = null): ?array
    {
        $sql = "SELECT * FROM raids WHERE status IN ('scheduled', 'active')";
        $params = [];
        if ($zoneId !== null && $zoneId !== '') {
            $sql .= ' AND zone_id = :zid';
            $params['zid'] = $zoneId;
        }
        $sql .= ' ORDER BY scheduled_at ASC LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'id' => (string) $row['id'],
            'zone_id' => (string) $row['zone_id'],
            'scheduled_at' => $row['scheduled_at'],
            'status' => (string) $row['status'],
            'threat_level' => (float) $row['threat_level'],
            'scaling_factors' => json_decode((string) $row['scaling_factors_json'], true) ?: [],
            'outcome' => json_decode((string) $row['outcome_json'], true) ?: [],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRaids(?string $zoneIdOrSlug = null): array
    {
        $sql = 'SELECT * FROM raids';
        $params = [];
        if ($zoneIdOrSlug !== null && $zoneIdOrSlug !== '') {
            $z = $this->getZone($zoneIdOrSlug);
            $sql .= ' WHERE zone_id = :zid';
            $params['zid'] = $z['id'];
        }
        $sql .= ' ORDER BY scheduled_at DESC LIMIT 50';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'zone_id' => (string) $row['zone_id'],
                'scheduled_at' => $row['scheduled_at'],
                'status' => (string) $row['status'],
                'threat_level' => (float) $row['threat_level'],
                'scaling_factors' => json_decode((string) $row['scaling_factors_json'], true) ?: [],
                'outcome' => json_decode((string) $row['outcome_json'], true) ?: [],
                'resolved_at' => $row['resolved_at'],
            ];
        }

        return $out;
    }

    /**
     * Trigger a Demonspawn Raid on a zone (admin/gateway-secret or zone office holder),
     * dispatching ia_raid_trigger to BYOND, recording the raid row, and publishing WS/SSE events.
     *
     * @return array<string, mixed>
     */
    public function triggerRaid(
        string $zoneIdOrSlug,
        ?float $threatOverride,
        ?string $archetype,
        bool $resolveImmediately,
        ?TopicClient $topicClient,
        WebSocketHub $wsHub,
        ?AuditService $audit = null,
        ?string $actorAccountId = null,
        ?string $actorCharacterId = null,
    ): array {
        $zone = $this->getZone($zoneIdOrSlug);
        $zoneId = (string) $zone['id'];
        $zoneSlug = (string) $zone['slug'];

        $remote = $topicClient !== null
            ? $topicClient->raidTrigger($zoneSlug, $threatOverride, $actorCharacterId ?? 'admin', $archetype, $resolveImmediately)
            : [];

        $raidId = (string) ($remote['raid_id'] ?? Uuid::v4());
        $status = (string) ($remote['status'] ?? ($resolveImmediately ? 'resolved' : 'active'));
        $threat = (float) ($remote['threat_score'] ?? ($threatOverride ?? 1.5));
        $now = gmdate('c');

        $ins = $this->pdo->prepare(
            'INSERT INTO raids (id, zone_id, scheduled_at, status, threat_level, scaling_factors_json, outcome_json, resolved_at)
             VALUES (:id, :zid, :sched, :st, :tl, :sf, :out, :res)'
        );
        $ins->execute([
            'id' => $raidId,
            'zid' => $zoneId,
            'sched' => $now,
            'st' => $status,
            'tl' => $threat,
            'sf' => json_encode([
                'archetype' => $archetype,
                'chalice_charge' => $zone['chalice']['mana_charge'],
                'miasma_pressure' => $zone['chalice']['miasma_pressure'],
            ], JSON_THROW_ON_ERROR),
            'out' => json_encode($remote, JSON_THROW_ON_ERROR),
            'res' => $status === 'resolved' ? $now : null,
        ]);

        $raid = [
            'id' => $raidId,
            'zone_id' => $zoneId,
            'zone_slug' => $zoneSlug,
            'status' => $status,
            'threat_level' => $threat,
            'outcome' => $remote,
            'triggered_at' => $now,
        ];

        $eventName = $status === 'resolved' ? 'raid.resolved' : 'raid.started';
        $this->recordWorldEvent($zoneId, $eventName, "Demonspawn raid {$status} in {$zone['name']} (threat {$threat}).", $raid);
        $audit?->record($actorAccountId, $actorCharacterId, 'raid', $raidId, $eventName, null, $raid);
        $wsHub->publish('zone:' . $zoneId, $eventName, $raid);
        $wsHub->publish('world', $eventName, $raid);

        return $raid;
    }

    /**
     * List all regions from data/gamedata/regions.json merged with live zone telemetry where active.
     *
     * @return list<array<string, mixed>>
     */
    public function listRegions(): array
    {
        $zonesBySlug = [];
        foreach ($this->listZones() as $z) {
            $zonesBySlug[$z['slug']] = $z;
        }

        $out = [];
        foreach ($this->gamedata->regions() as $slug => $reg) {
            $live = $zonesBySlug[(string) $slug] ?? null;
            $out[] = array_merge($reg, [
                'active' => $live !== null,
                'live_zone' => $live,
            ]);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function syncZoneState(string $zoneId, array $payload): array
    {
        $zone = $this->getZone($zoneId);
        $zid = (string) $zone['id'];
        $now = gmdate('c');
        $chalice = is_array($payload['chalice'] ?? null) ? $payload['chalice'] : [];

        $updZone = $this->pdo->prepare(
            'UPDATE zones
             SET mana_level = COALESCE(:ml, mana_level),
                 morale = COALESCE(:mor, morale),
                 prosperity = COALESCE(:pros, prosperity),
                 updated_at = :ua
             WHERE id = :zid'
        );
        $updZone->execute([
            'ml' => isset($payload['mana_level']) ? (float) $payload['mana_level'] : null,
            'mor' => isset($payload['morale']) ? (float) $payload['morale'] : null,
            'pros' => isset($payload['prosperity']) ? (float) $payload['prosperity'] : null,
            'ua' => $now,
            'zid' => $zid,
        ]);

        $manaCharge = $payload['chalice_charge']
            ?? $payload['mana_charge']
            ?? $chalice['mana_charge']
            ?? null;
        $manaCap = $payload['chalice_capacity']
            ?? $chalice['mana_capacity']
            ?? (isset($payload['alert']) && isset($payload['mana_capacity']) ? $payload['mana_capacity'] : null);
        $wardRadius = $payload['ward_radius'] ?? $chalice['ward_radius'] ?? null;
        $miasmaPressure = $payload['miasma_pressure'] ?? $chalice['miasma_pressure'] ?? null;
        $resStability = $payload['resurrection_stability'] ?? $chalice['resurrection_stability'] ?? null;
        $openContract = $payload['open_contract_id'] ?? $chalice['open_contract_id'] ?? null;

        $updChalice = $this->pdo->prepare(
            'UPDATE zone_chalice_state
             SET mana_charge = COALESCE(:mc, mana_charge),
                 mana_capacity = COALESCE(:mcap, mana_capacity),
                 ward_radius = COALESCE(:wr, ward_radius),
                 miasma_pressure = COALESCE(:mp, miasma_pressure),
                 resurrection_stability = COALESCE(:rs, resurrection_stability),
                 open_contract_id = COALESCE(:oc, open_contract_id),
                 updated_at = :ua
             WHERE zone_id = :zid'
        );
        $updChalice->execute([
            'mc' => $manaCharge !== null ? (float) $manaCharge : null,
            'mcap' => $manaCap !== null ? (float) $manaCap : null,
            'wr' => $wardRadius !== null ? (float) $wardRadius : null,
            'mp' => $miasmaPressure !== null ? (float) $miasmaPressure : null,
            'rs' => $resStability !== null ? (float) $resStability : null,
            'oc' => $openContract !== null ? (string) $openContract : null,
            'ua' => $now,
            'zid' => $zid,
        ]);

        return $this->getZone($zid);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function recordWorldEvent(?string $zoneId, string $eventType, string $summary, array $payload = []): string
    {
        $id = Uuid::v4();
        $ins = $this->pdo->prepare(
            'INSERT INTO world_events (id, zone_id, event_type, summary, payload_json)
             VALUES (:id, :zid, :et, :sum, :pl)'
        );
        $ins->execute([
            'id' => $id,
            'zid' => $zoneId,
            'et' => $eventType,
            'sum' => $summary,
            'pl' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatZoneRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'prosperity' => (float) $row['prosperity'],
            'morale' => (float) $row['morale'],
            'mana_level' => (float) $row['mana_level'],
            'mana_capacity' => (float) $row['mana_capacity'],
            'treasury_wu' => round((float) $row['treasury_wu'], 6),
            'tax_rate' => (float) $row['tax_rate'],
            'chalice' => [
                'mana_charge' => (float) ($row['mana_charge'] ?? 0.0),
                'mana_capacity' => (float) ($row['chalice_capacity'] ?? 100.0),
                'ward_radius' => (float) ($row['ward_radius'] ?? 18.0),
                'miasma_pressure' => (float) ($row['miasma_pressure'] ?? 0.0),
                'resurrection_stability' => (float) ($row['resurrection_stability'] ?? 1.0),
                'open_contract_id' => $row['open_contract_id'] !== null ? (string) $row['open_contract_id'] : null,
            ],
        ];
    }
}
