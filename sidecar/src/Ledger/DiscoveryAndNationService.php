<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Ledger;

use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Database\Uuid;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\HttpException;
use PDO;

/**
 * Owns Wave A-D depth, hidden discovery, equipment/armory, Great Works,
 * procedural frontier rings, Soul Echoes, Fabled Heirlooms, and Living Chronicle.
 */
final class DiscoveryAndNationService
{
    public const VALID_STANDING_ORDERS = ['CHALICE', 'REPAIR', 'GATHER', 'REST'];
    public const VALID_EQUIP_SLOTS = ['tool', 'weapon', 'ward', 'focus', 'pack'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AccountService $accounts,
        private readonly WorldService $world,
        private readonly GameDataLoader $gamedata,
        private readonly WebSocketHub $wsHub,
        private readonly ?TopicClient $topicClient = null,
        private readonly ?AuditService $audit = null,
    ) {
    }

    // -------------------------------------------------------------------------
    // Secret Discovery Tracking (Wave C)
    // -------------------------------------------------------------------------

    /**
     * @return array<string, true>
     */
    public function getDiscoveredSecretMap(string $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT secret_category, secret_id FROM discovered_secrets WHERE account_id = :aid');
        $stmt->execute(['aid' => $accountId]);
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $cat = (string) $row['secret_category'];
            $sid = (string) $row['secret_id'];
            $map[$sid] = true;
            $map[$cat . ':' . $sid] = true;
        }

        return $map;
    }

    public function recordSecretDiscovery(
        string $accountId,
        string $category,
        string $secretId,
        ?string $characterId = null,
        string $via = 'EXPLORATION',
    ): void {
        $check = $this->pdo->prepare(
            'SELECT 1 FROM discovered_secrets WHERE account_id = :aid AND secret_category = :cat AND secret_id = :sid'
        );
        $check->execute(['aid' => $accountId, 'cat' => $category, 'sid' => $secretId]);
        if ($check->fetchColumn() !== false) {
            return;
        }
        $ins = $this->pdo->prepare(
            'INSERT INTO discovered_secrets (account_id, secret_category, secret_id, discovered_by, discovered_via)
             VALUES (:aid, :cat, :sid, :cid, :via)'
        );
        $ins->execute([
            'aid' => $accountId,
            'cat' => $category,
            'sid' => $secretId,
            'cid' => $characterId,
            'via' => $via,
        ]);
    }

    // -------------------------------------------------------------------------
    // Standing Orders (Wave A)
    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function getStandingOrders(string $accountId, string $characterId): array
    {
        $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        $stmt = $this->pdo->prepare('SELECT * FROM standing_orders WHERE character_id = :cid');
        $stmt->execute(['cid' => $characterId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return [
                'character_id' => $characterId,
                'priority_list' => self::VALID_STANDING_ORDERS,
                'rest_stamina_threshold' => 25.0,
                'miasma_retreat_threshold' => 0.65,
                'updated_at' => null,
            ];
        }

        return [
            'character_id' => $characterId,
            'priority_list' => json_decode((string) $row['priority_list_json'], true) ?: self::VALID_STANDING_ORDERS,
            'rest_stamina_threshold' => (float) $row['rest_stamina_threshold'],
            'miasma_retreat_threshold' => (float) $row['miasma_retreat_threshold'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function setStandingOrders(string $accountId, string $characterId, array $input): array
    {
        $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        $rawList = is_array($input['priority_list'] ?? null) ? $input['priority_list'] : self::VALID_STANDING_ORDERS;
        $priorityList = [];
        foreach ($rawList as $entry) {
            $up = strtoupper(trim((string) $entry));
            if (in_array($up, self::VALID_STANDING_ORDERS, true) && !in_array($up, $priorityList, true)) {
                $priorityList[] = $up;
            }
        }
        if ($priorityList === []) {
            throw new HttpException(400, 'INVALID_STANDING_ORDERS', 'priority_list must include at least one of: CHALICE, REPAIR, GATHER, REST.');
        }

        $restThreshold = max(5.0, min(95.0, (float) ($input['rest_stamina_threshold'] ?? 25.0)));
        $miasmaThreshold = max(0.1, min(1.0, (float) ($input['miasma_retreat_threshold'] ?? 0.65)));
        $now = gmdate('c');

        $check = $this->pdo->prepare('SELECT 1 FROM standing_orders WHERE character_id = :cid');
        $check->execute(['cid' => $characterId]);
        if ($check->fetchColumn() === false) {
            $ins = $this->pdo->prepare(
                'INSERT INTO standing_orders (character_id, priority_list_json, rest_stamina_threshold, miasma_retreat_threshold, updated_at)
                 VALUES (:cid, :pl, :rt, :mt, :ua)'
            );
            $ins->execute([
                'cid' => $characterId,
                'pl' => json_encode($priorityList, JSON_THROW_ON_ERROR),
                'rt' => $restThreshold,
                'mt' => $miasmaThreshold,
                'ua' => $now,
            ]);
        } else {
            $upd = $this->pdo->prepare(
                'UPDATE standing_orders
                 SET priority_list_json = :pl, rest_stamina_threshold = :rt, miasma_retreat_threshold = :mt, updated_at = :ua
                 WHERE character_id = :cid'
            );
            $upd->execute([
                'pl' => json_encode($priorityList, JSON_THROW_ON_ERROR),
                'rt' => $restThreshold,
                'mt' => $miasmaThreshold,
                'ua' => $now,
                'cid' => $characterId,
            ]);
        }

        $byond = null;
        if ($this->topicClient !== null) {
            $byond = $this->topicClient->standingOrdersSet([
                'character_id' => $characterId,
                'priority_list' => $priorityList,
                'rest_stamina_threshold' => $restThreshold,
                'miasma_retreat_threshold' => $miasmaThreshold,
                'minuteman_garrison' => !empty($input['minuteman_garrison']),
            ], $characterId);
        }

        $res = $this->getStandingOrders($accountId, $characterId);
        $res['byond'] = $byond;
        $this->audit?->record($accountId, $characterId, 'standing_orders', $characterId, 'standing_orders.updated', null, $res);

        return $res;
    }

    // -------------------------------------------------------------------------
    // Equipment & Civic Armory (Wave B)
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function equipItem(string $accountId, string $characterId, array $input): array
    {
        $char = $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        if ((string) $char['status'] !== 'alive') {
            throw new HttpException(422, 'CHARACTER_NOT_ALIVE', 'Only living characters may equip gear.');
        }

        $itemId = (string) ($input['item_id'] ?? '');
        $slot = isset($input['slot']) ? strtolower(trim((string) $input['slot'])) : null;
        $unequip = !empty($input['unequip']);

        if (!$unequip && $itemId === '') {
            throw new HttpException(400, 'MISSING_ITEM_ID', 'item_id is required unless unequip=true.');
        }
        if ($slot !== null && $slot !== '' && !in_array($slot, self::VALID_EQUIP_SLOTS, true)) {
            throw new HttpException(400, 'INVALID_SLOT', 'slot must be one of: tool, weapon, ward, focus, pack.');
        }

        $matDef = $itemId !== '' ? $this->gamedata->material($itemId) : null;
        if (($slot === null || $slot === '') && is_array($matDef) && !empty($matDef['equip_slot'])) {
            $slot = (string) $matDef['equip_slot'];
        }

        $byond = $this->topicClient !== null
            ? $this->topicClient->equipItem([
                'character_id' => $characterId,
                'item_id' => $itemId !== '' ? $itemId : null,
                'slot' => $slot,
                'unequip' => $unequip,
            ], $characterId)
            : ['character_id' => $characterId, 'slot' => $slot ?? 'tool', 'equipped' => $unequip ? null : ['item_id' => $itemId]];

        $this->audit?->record($accountId, $characterId, 'character', $characterId, 'character.equip', null, $byond);

        return array_merge(['character_id' => $characterId, 'slot' => $slot ?? ($byond['slot'] ?? 'tool')], $byond);
    }

    /**
     * @return array<string, mixed>
     */
    public function getZoneArmory(string $zoneIdOrSlug): array
    {
        $zone = $this->world->getZone($zoneIdOrSlug);
        $stmt = $this->pdo->prepare('SELECT * FROM zone_armory WHERE zone_id = :zid ORDER BY donated_at DESC');
        $stmt->execute(['zid' => $zone['id']]);
        $rows = $stmt->fetchAll();

        $defenseRating = 0.0;
        $minutemen = [];
        $items = [];
        foreach ($rows as $row) {
            $dp = (float) $row['defense_power'];
            $dur = (float) $row['durability'];
            $defenseRating += $dp * max(0.1, min(1.0, $dur / 100.0));
            if ((int) $row['minuteman_opt_in'] === 1) {
                $minutemen[(string) $row['donor_character_id']] = true;
            }
            $items[] = [
                'id' => (string) $row['id'],
                'donor_character_id' => (string) $row['donor_character_id'],
                'item_id' => (string) $row['item_id'],
                'item_type' => (string) $row['item_type'],
                'quality' => (string) $row['quality'],
                'defense_power' => $dp,
                'durability' => $dur,
                'minuteman_opt_in' => (int) $row['minuteman_opt_in'] === 1,
                'donated_at' => $row['donated_at'],
            ];
        }

        return [
            'zone_id' => $zone['id'],
            'zone_slug' => $zone['slug'],
            'defense_rating' => round($defenseRating, 2),
            'minutemen_count' => count($minutemen),
            'items' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function donateToArmory(string $accountId, string $zoneIdOrSlug, array $input): array
    {
        $zone = $this->world->getZone($zoneIdOrSlug);
        $characterId = (string) ($input['character_id'] ?? '');
        $itemId = (string) ($input['item_id'] ?? '');
        if ($characterId === '' || $itemId === '') {
            throw new HttpException(400, 'MISSING_ARMORY_PARAMS', 'character_id and item_id are required.');
        }
        $this->accounts->assertCharacterOwnedBy($characterId, $accountId);

        $itemType = (string) ($input['item_type'] ?? $itemId);
        $quality = strtoupper((string) ($input['quality'] ?? 'COMMON'));
        $matDef = $this->gamedata->material($itemType);
        $defensePower = isset($input['defense_power'])
            ? max(1.0, (float) $input['defense_power'])
            : (float) ($matDef['defense_power'] ?? 12.0);
        $minuteman = !empty($input['minuteman_opt_in']) ? 1 : 0;

        $byond = $this->topicClient !== null
            ? $this->topicClient->armoryDonate([
                'zone_id' => $zone['slug'],
                'character_id' => $characterId,
                'item_id' => $itemId,
                'item_type' => $itemType,
                'quality' => $quality,
                'defense_power' => $defensePower,
                'minuteman_opt_in' => $minuteman === 1,
            ], $characterId)
            : [];

        $armoryEntryId = Uuid::v4();
        $ins = $this->pdo->prepare(
            'INSERT INTO zone_armory (id, zone_id, donor_character_id, item_id, item_type, quality, defense_power, durability, minuteman_opt_in)
             VALUES (:id, :zid, :cid, :iid, :it, :q, :dp, 100.0, :mm)'
        );
        $ins->execute([
            'id' => $armoryEntryId,
            'zid' => $zone['id'],
            'cid' => $characterId,
            'iid' => $itemId,
            'it' => $itemType,
            'q' => $quality,
            'dp' => $defensePower,
            'mm' => $minuteman,
        ]);

        $armory = $this->getZoneArmory($zone['id']);
        $armory['donated_entry_id'] = $armoryEntryId;
        $armory['byond'] = $byond;

        $this->audit?->record($accountId, $characterId, 'zone_armory', $armoryEntryId, 'armory.donated', null, [
            'zone_id' => $zone['id'],
            'item_id' => $itemId,
            'defense_power' => $defensePower,
        ]);
        $this->wsHub->publish('zone:' . $zone['id'], 'zone.update', ['armory' => $armory]);

        return $armory;
    }

    // -------------------------------------------------------------------------
    // Ruins, Anomalies, Transmogrification, Soul Echoes, Heirlooms (Wave C)
    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function listZoneRuins(string $zoneIdOrSlug): array
    {
        $zone = $this->world->getZone($zoneIdOrSlug);
        $regionDef = $this->gamedata->region($zone['slug']) ?? ['role' => 'core'];
        $role = (string) ($regionDef['role'] ?? 'core');

        $ruins = [];
        foreach ($this->gamedata->ruins() as $ruin) {
            $roles = is_array($ruin['region_roles'] ?? null) ? $ruin['region_roles'] : [];
            if ($roles === [] || in_array($role, $roles, true)) {
                $ruins[] = $ruin;
            }
        }

        return [
            'zone_id' => $zone['id'],
            'zone_slug' => $zone['slug'],
            'ruins' => $ruins,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listZoneAnomalies(string $zoneIdOrSlug, ?string $characterId = null): array
    {
        $zone = $this->world->getZone($zoneIdOrSlug);
        $byond = null;
        if ($this->topicClient !== null) {
            try {
                $byond = $this->topicClient->anomalyScan($zone['slug'], $characterId, $characterId);
            } catch (\Throwable) {
                $byond = null;
            }
        }

        if (is_array($byond) && isset($byond['anomalies']) && is_array($byond['anomalies'])) {
            return [
                'zone_id' => $zone['id'],
                'zone_slug' => $zone['slug'],
                'anomalies' => $byond['anomalies'],
                'scout_bonus' => (bool) ($byond['scout_bonus'] ?? false),
            ];
        }

        $miasma = (float) ($zone['chalice']['miasma_pressure'] ?? 0.15);
        $active = [];
        foreach ($this->gamedata->miasmaAnomalies() as $anom) {
            $active[] = array_merge($anom, [
                'active_in_zone' => $miasma >= (float) ($anom['min_miasma'] ?? 0.3),
            ]);
        }

        return [
            'zone_id' => $zone['id'],
            'zone_slug' => $zone['slug'],
            'anomalies' => $active,
            'scout_bonus' => false,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function startTransmogrification(string $accountId, string $characterId, array $input): array
    {
        $char = $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        if ((string) $char['status'] !== 'alive') {
            throw new HttpException(422, 'CHARACTER_NOT_ALIVE', 'Only living characters may undergo transmogrification.');
        }
        $targetSpecies = (string) ($input['target_species'] ?? '');
        $ritual = $this->gamedata->transmogrificationRitual($targetSpecies);
        if ($ritual === null) {
            throw new HttpException(404, 'UNKNOWN_RITUAL', "No transmogrification ritual exists for species '{$targetSpecies}'.");
        }

        $discovered = $this->getDiscoveredSecretMap($accountId);
        if (($ritual['visibility'] ?? 'public') === 'secret' && !$this->gamedata->isSecretDiscovered($targetSpecies, 'species', $discovered)) {
            throw new HttpException(403, 'SECRET_NOT_DISCOVERED', 'This lineage ritual has not yet been discovered by your legacy.');
        }

        $contractId = Uuid::v4();
        $remote = $this->topicClient !== null
            ? $this->topicClient->transmogrify([
                'contract_id' => $contractId,
                'character_id' => $characterId,
                'target_species' => $targetSpecies,
                'reagents' => is_array($input['reagents'] ?? null) ? $input['reagents'] : ($ritual['reagents'] ?? []),
            ], $characterId)
            : [
                'contract_id' => $contractId,
                'type' => 'TRANSMOGRIFY',
                'target_species' => $targetSpecies,
                'status' => 'ACTIVE',
            ];

        $this->audit?->record($accountId, $characterId, 'character', $characterId, 'character.transmogrify', [
            'species' => $char['species'],
        ], [
            'target_species' => $targetSpecies,
            'contract_id' => $remote['contract_id'] ?? $contractId,
        ]);

        return [
            'contract_id' => (string) ($remote['contract_id'] ?? $contractId),
            'character_id' => $characterId,
            'target_species' => $targetSpecies,
            'ritual' => [
                'min_chalice_stability' => $ritual['min_chalice_stability'],
                'base_success_chance' => $ritual['base_success_chance'],
                'mutation_risk' => $ritual['mutation_risk'],
                'death_risk' => $ritual['death_risk'],
            ],
            'byond' => $remote,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSoulEchoes(string $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM soul_echoes WHERE account_id = :aid ORDER BY created_at DESC');
        $stmt->execute(['aid' => $accountId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'account_id' => (string) $row['account_id'],
                'source_character_id' => $row['source_character_id'] !== null ? (string) $row['source_character_id'] : null,
                'source_character_name' => (string) $row['source_character_name'],
                'discipline' => (string) $row['discipline'],
                'bonus_type' => (string) $row['bonus_type'],
                'bonus_value' => (float) $row['bonus_value'],
                'epitaph' => (string) $row['epitaph'],
                'created_at' => $row['created_at'],
            ];
        }

        return $out;
    }

    public function recordSoulEcho(
        string $accountId,
        ?string $sourceCharacterId,
        string $sourceName,
        string $discipline,
        string $bonusType = 'efficiency_bonus',
        float $bonusValue = 0.05,
        string $epitaph = '',
    ): string {
        $id = Uuid::v4();
        $ins = $this->pdo->prepare(
            'INSERT INTO soul_echoes (id, account_id, source_character_id, source_character_name, discipline, bonus_type, bonus_value, epitaph)
             VALUES (:id, :aid, :cid, :name, :disc, :bt, :bv, :ep)'
        );
        $ins->execute([
            'id' => $id,
            'aid' => $accountId,
            'cid' => $sourceCharacterId,
            'name' => $sourceName,
            'disc' => $discipline,
            'bt' => $bonusType,
            'bv' => $bonusValue,
            'ep' => $epitaph,
        ]);

        return $id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listHeirlooms(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM heirloom_records ORDER BY awakened_at DESC LIMIT 100');
        $out = [];
        foreach (($stmt ? $stmt->fetchAll() : []) as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'item_id' => (string) $row['item_id'],
                'item_name' => (string) $row['item_name'],
                'item_type' => (string) $row['item_type'],
                'quality' => (string) $row['quality'],
                'forged_by_character_id' => $row['forged_by_character_id'] !== null ? (string) $row['forged_by_character_id'] : null,
                'forged_by_name' => (string) $row['forged_by_name'],
                'owners' => json_decode((string) $row['owners_json'], true) ?: [],
                'contracts_completed' => (int) $row['contracts_completed'],
                'raids_defended' => (int) $row['raids_defended'],
                'fabled_bonus' => json_decode((string) $row['fabled_bonus_json'], true) ?: [],
                'awakened_at' => $row['awakened_at'],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function recordHeirloom(array $payload): string
    {
        $itemId = (string) ($payload['item_id'] ?? Uuid::v4());
        $check = $this->pdo->prepare('SELECT id FROM heirloom_records WHERE item_id = :iid');
        $check->execute(['iid' => $itemId]);
        $existing = $check->fetchColumn();
        if (is_string($existing)) {
            $upd = $this->pdo->prepare(
                'UPDATE heirloom_records
                 SET contracts_completed = COALESCE(:cc, contracts_completed),
                     raids_defended = COALESCE(:rd, raids_defended),
                     fabled_bonus_json = COALESCE(:fb, fabled_bonus_json)
                 WHERE id = :id'
            );
            $upd->execute([
                'cc' => isset($payload['contracts_completed']) ? (int) $payload['contracts_completed'] : null,
                'rd' => isset($payload['raids_defended']) ? (int) $payload['raids_defended'] : null,
                'fb' => isset($payload['fabled_bonus']) || isset($payload['bonus'])
                    ? json_encode($payload['fabled_bonus'] ?? $payload['bonus'], JSON_THROW_ON_ERROR)
                    : null,
                'id' => $existing,
            ]);

            return $existing;
        }

        $id = Uuid::v4();
        $ins = $this->pdo->prepare(
            'INSERT INTO heirloom_records
             (id, item_id, item_name, item_type, quality, forged_by_character_id, forged_by_name, owners_json, contracts_completed, raids_defended, fabled_bonus_json)
             VALUES (:id, :iid, :name, :it, :q, :fbc, :fbn, :owners, :cc, :rd, :fb)'
        );
        $ins->execute([
            'id' => $id,
            'iid' => $itemId,
            'name' => (string) ($payload['item_name'] ?? ($payload['name'] ?? $itemId)),
            'it' => (string) ($payload['item_type'] ?? 'crafted_item'),
            'q' => (string) ($payload['quality'] ?? 'SUPERIOR'),
            'fbc' => isset($payload['forged_by_character_id']) ? (string) $payload['forged_by_character_id'] : null,
            'fbn' => (string) ($payload['forged_by_name'] ?? ($payload['forged_by'] ?? 'Unknown Artisan')),
            'owners' => json_encode($payload['owners'] ?? [], JSON_THROW_ON_ERROR),
            'cc' => (int) ($payload['contracts_completed'] ?? 0),
            'rd' => (int) ($payload['raids_defended'] ?? 0),
            'fb' => json_encode($payload['fabled_bonus'] ?? ($payload['bonus'] ?? []), JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    // -------------------------------------------------------------------------
    // Great Works (Wave D)
    // -------------------------------------------------------------------------

    public function seedGreatWorksIfEmpty(?string $zoneId = null): void
    {
        $zoneId ??= WorldService::DEFAULT_ZONE_ID;
        foreach ($this->gamedata->greatWorks() as $gwId => $def) {
            $check = $this->pdo->prepare('SELECT 1 FROM great_works_progress WHERE id = :id');
            $check->execute(['id' => $gwId]);
            if ($check->fetchColumn() !== false) {
                continue;
            }
            $ins = $this->pdo->prepare(
                'INSERT INTO great_works_progress
                 (id, zone_id, current_stage, total_stages, treasury_wu_funded, treasury_wu_required, effort_invested, effort_required, status)
                 VALUES (:id, :zid, 0, :ts, 0, :twr, 0, :er, :st)'
            );
            $ins->execute([
                'id' => $gwId,
                'zid' => $zoneId,
                'ts' => (int) ($def['stages'] ?? 3),
                'twr' => (float) ($def['treasury_wu_cost'] ?? 500),
                'er' => (float) ($def['effort_required'] ?? 1200),
                'st' => 'planned',
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listGreatWorks(): array
    {
        $this->seedGreatWorksIfEmpty();
        $stmt = $this->pdo->query('SELECT * FROM great_works_progress ORDER BY id ASC');
        $out = [];
        foreach (($stmt ? $stmt->fetchAll() : []) as $row) {
            $def = $this->gamedata->greatWork((string) $row['id']) ?? [];
            $out[] = [
                'id' => (string) $row['id'],
                'name' => (string) ($def['name'] ?? $row['id']),
                'description' => (string) ($def['description'] ?? ''),
                'zone_id' => $row['zone_id'] !== null ? (string) $row['zone_id'] : null,
                'current_stage' => (int) $row['current_stage'],
                'total_stages' => (int) $row['total_stages'],
                'treasury_wu_funded' => round((float) $row['treasury_wu_funded'], 6),
                'treasury_wu_required' => round((float) $row['treasury_wu_required'], 6),
                'effort_invested' => round((float) $row['effort_invested'], 4),
                'effort_required' => round((float) $row['effort_required'], 4),
                'materials_required' => $def['materials'] ?? [],
                'materials_contributed' => json_decode((string) $row['materials_contributed_json'], true) ?: [],
                'national_bonus' => $def['national_bonus'] ?? [],
                'era_unlock' => $def['era_unlock'] ?? null,
                'status' => (string) $row['status'],
                'completed_at' => $row['completed_at'],
            ];
        }

        return $out;
    }

    /**
     * Office-holder ACID co-funding of a National Great Work from zone Civic Treasury.
     *
     * @return array<string, mixed>
     */
    public function fundGreatWork(
        string $accountId,
        string $greatWorkId,
        string $characterId,
        string $zoneIdOrSlug,
        float $amountWu,
    ): array {
        $this->seedGreatWorksIfEmpty();
        $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        $amountWu = round($amountWu, 6);
        if ($amountWu <= 0.0) {
            throw new HttpException(400, 'INVALID_AMOUNT', 'amount_wu must be positive.');
        }

        $zone = $this->world->getZone($zoneIdOrSlug);
        $officeStmt = $this->pdo->prepare('SELECT id FROM governance_offices WHERE zone_id = :zid AND holder_id = :cid LIMIT 1');
        $officeStmt->execute(['zid' => $zone['id'], 'cid' => $characterId]);
        if ($officeStmt->fetchColumn() === false) {
            throw new HttpException(403, 'NOT_OFFICE_HOLDER', 'Only an active civic office holder may allocate Treasury WU to a Great Work.');
        }

        $gwStmt = $this->pdo->prepare('SELECT * FROM great_works_progress WHERE id = :id');
        $gwStmt->execute(['id' => $greatWorkId]);
        $gw = $gwStmt->fetch();
        if ($gw === false) {
            throw new HttpException(404, 'GREAT_WORK_NOT_FOUND', "Great Work not found: {$greatWorkId}");
        }

        $txId = Uuid::v4();
        $now = gmdate('c');
        $this->pdo->beginTransaction();
        try {
            $debit = $this->pdo->prepare(
                'UPDATE zones SET treasury_wu = treasury_wu - :amt, updated_at = :ua WHERE id = :zid AND treasury_wu >= :amt2'
            );
            $debit->execute(['amt' => $amountWu, 'ua' => $now, 'zid' => $zone['id'], 'amt2' => $amountWu]);
            if ($debit->rowCount() === 0) {
                throw new HttpException(422, 'INSUFFICIENT_TREASURY', 'Zone civic treasury lacks sufficient WU.');
            }

            $insTx = $this->pdo->prepare(
                'INSERT INTO wu_transactions (id, from_type, from_id, to_type, to_id, amount, reason, metadata_json)
                 VALUES (:id, :ft, :fid, :tt, :tid, :amt, :reason, :meta)'
            );
            $insTx->execute([
                'id' => $txId,
                'ft' => 'TREASURY',
                'fid' => $zone['id'],
                'tt' => 'GREAT_WORK',
                'tid' => $greatWorkId,
                'amt' => $amountWu,
                'reason' => 'great_work_treasury_funding',
                'meta' => json_encode(['funded_by' => $characterId, 'great_work_id' => $greatWorkId], JSON_THROW_ON_ERROR),
            ]);

            $newFunded = (float) $gw['treasury_wu_funded'] + $amountWu;
            $newStatus = (string) $gw['status'] === 'planned' ? 'in_progress' : (string) $gw['status'];
            $updGw = $this->pdo->prepare(
                'UPDATE great_works_progress SET treasury_wu_funded = :f, status = :st, updated_at = :ua WHERE id = :id'
            );
            $updGw->execute(['f' => $newFunded, 'st' => $newStatus, 'ua' => $now, 'id' => $greatWorkId]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->audit?->record($accountId, $characterId, 'great_work', $greatWorkId, 'great_work.funded', null, [
            'amount_wu' => $amountWu,
            'transaction_id' => $txId,
        ]);

        return [
            'great_work' => $this->getGreatWork($greatWorkId),
            'transaction_id' => $txId,
            'amount_wu' => $amountWu,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function contributeGreatWork(string $accountId, string $greatWorkId, array $input): array
    {
        $this->seedGreatWorksIfEmpty();
        $characterId = (string) ($input['character_id'] ?? '');
        if ($characterId === '') {
            throw new HttpException(400, 'MISSING_CHARACTER_ID', 'character_id is required.');
        }
        $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        $gw = $this->getGreatWork($greatWorkId);
        $zone = $this->world->getZone((string) ($input['zone_id'] ?? 'ironhaven'));
        $effort = max(0.0, (float) ($input['effort'] ?? 25.0));

        $byond = $this->topicClient !== null
            ? $this->topicClient->greatWorkContribute([
                'contract_id' => Uuid::v4(),
                'great_work_id' => $greatWorkId,
                'character_id' => $characterId,
                'zone_id' => $zone['slug'],
                'stage' => max(1, (int) $gw['current_stage'] + 1),
                'effort' => $effort,
            ], $characterId)
            : [];

        $newEffort = (float) $gw['effort_invested'] + $effort;
        $totalStages = max(1, (int) $gw['total_stages']);
        $effortReq = max(1.0, (float) $gw['effort_required']);
        $stage = min($totalStages, (int) floor(($newEffort / $effortReq) * $totalStages));
        $completed = $newEffort >= $effortReq && (float) $gw['treasury_wu_funded'] >= (float) $gw['treasury_wu_required'];
        $status = $completed ? 'completed' : 'in_progress';
        $now = gmdate('c');

        $upd = $this->pdo->prepare(
            'UPDATE great_works_progress
             SET effort_invested = :e, current_stage = :cs, status = :st, completed_at = COALESCE(completed_at, :ca), updated_at = :ua
             WHERE id = :id'
        );
        $upd->execute([
            'e' => $newEffort,
            'cs' => $stage,
            'st' => $status,
            'ca' => $completed ? $now : null,
            'ua' => $now,
            'id' => $greatWorkId,
        ]);

        $updated = $this->getGreatWork($greatWorkId);
        if ($completed && $gw['status'] !== 'completed') {
            $this->recordChronicle(
                $zone['id'],
                'great_work_completed',
                $updated['name'] . ' Completed',
                "Citizens completed {$updated['name']}, ushering in {$updated['era_unlock']}.",
                $characterId,
                ['great_work_id' => $greatWorkId, 'national_bonus' => $updated['national_bonus']]
            );
            $this->wsHub->publish('world', 'great_work.completed', $updated);
        }

        return [
            'great_work' => $updated,
            'byond' => $byond,
        ];
    }

    /** @return array<string, mixed> */
    private function getGreatWork(string $greatWorkId): array
    {
        foreach ($this->listGreatWorks() as $gw) {
            if ($gw['id'] === $greatWorkId) {
                return $gw;
            }
        }
        throw new HttpException(404, 'GREAT_WORK_NOT_FOUND', "Great Work not found: {$greatWorkId}");
    }

    // -------------------------------------------------------------------------
    // Procedural Frontier Rings (Wave D)
    // -------------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function listFrontierRings(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM frontier_rings ORDER BY ring_number ASC');
        $out = [];
        foreach (($stmt ? $stmt->fetchAll() : []) as $row) {
            $out[] = [
                'ring_number' => (int) $row['ring_number'],
                'slug' => (string) $row['slug'],
                'name' => (string) $row['name'],
                'seed' => (string) $row['seed'],
                'miasma_baseline' => (float) $row['miasma_baseline'],
                'mana_baseline' => (float) $row['mana_baseline'],
                'ruin_density' => (float) $row['ruin_density'],
                'pylons_active' => (int) $row['pylons_active'],
                'pylons_required' => (int) $row['pylons_required'],
                'status' => (string) $row['status'],
                'metadata' => json_decode((string) $row['metadata_json'], true) ?: [],
                'created_at' => $row['created_at'],
            ];
        }

        return $out;
    }

    /**
     * Deterministically generate (or return existing) Frontier Ring N >= 4 matching regions.json rules.
     *
     * @return array<string, mixed>
     */
    public function generateFrontierRing(?int $ringNumber = null, ?string $characterId = null): array
    {
        $cfg = $this->gamedata->proceduralFrontierRings();
        $startRing = max(4, (int) ($cfg['start_ring'] ?? 4));
        if ($ringNumber === null) {
            $maxExisting = (int) ($this->pdo->query('SELECT COALESCE(MAX(ring_number), 0) FROM frontier_rings')->fetchColumn() ?: 0);
            $ringNumber = max($startRing, $maxExisting + 1);
        }
        if ($ringNumber < $startRing) {
            throw new HttpException(400, 'INVALID_RING_NUMBER', "Procedural frontier rings start at Ring {$startRing}.");
        }

        $check = $this->pdo->prepare('SELECT * FROM frontier_rings WHERE ring_number = :rn');
        $check->execute(['rn' => $ringNumber]);
        $existing = $check->fetch();
        if ($existing !== false) {
            return [
                'ring_number' => (int) $existing['ring_number'],
                'slug' => (string) $existing['slug'],
                'name' => (string) $existing['name'],
                'seed' => (string) $existing['seed'],
                'miasma_baseline' => (float) $existing['miasma_baseline'],
                'mana_baseline' => (float) $existing['mana_baseline'],
                'ruin_density' => (float) $existing['ruin_density'],
                'pylons_active' => (int) $existing['pylons_active'],
                'pylons_required' => (int) $existing['pylons_required'],
                'status' => (string) $existing['status'],
                'created' => false,
            ];
        }

        $delta = $ringNumber - $startRing;
        $salt = (string) ($cfg['seed_salt'] ?? 'in_absentia_frontier_v1');
        $seed = substr(hash('sha256', "{$salt}:ring:{$ringNumber}"), 0, 16);
        $miasma = min((float) ($cfg['miasma_cap'] ?? 2.5), round((float) ($cfg['miasma_base'] ?? 0.95) + ($delta * (float) ($cfg['miasma_per_ring'] ?? 0.12)), 4));
        $mana = round((float) ($cfg['mana_base'] ?? 120) + ($delta * (float) ($cfg['mana_per_ring'] ?? 20)), 2);
        $ruinDensity = min((float) ($cfg['ruin_density_cap'] ?? 0.95), round((float) ($cfg['ruin_density_base'] ?? 0.35) + ($delta * (float) ($cfg['ruin_density_per_ring'] ?? 0.08)), 4));
        $pylonsReq = (int) ($cfg['pylons_base'] ?? 3) + ($delta * (int) ($cfg['pylons_per_ring'] ?? 1));
        $slug = "frontier_ring_{$ringNumber}";
        $name = "Outer Frontier Ring {$ringNumber}";

        $byond = null;
        if ($this->topicClient !== null) {
            try {
                $byond = $this->topicClient->frontierRingGenerate($ringNumber, $characterId, $characterId);
            } catch (\Throwable) {
                $byond = null;
            }
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO frontier_rings (ring_number, slug, name, seed, miasma_baseline, mana_baseline, ruin_density, pylons_active, pylons_required, status, metadata_json)
             VALUES (:rn, :slug, :name, :seed, :mb, :mana, :rd, 0, :pr, :st, :meta)'
        );
        $ins->execute([
            'rn' => $ringNumber,
            'slug' => $slug,
            'name' => $name,
            'seed' => $seed,
            'mb' => $miasma,
            'mana' => $mana,
            'rd' => $ruinDensity,
            'pr' => $pylonsReq,
            'st' => 'miasma_choked',
            'meta' => json_encode(['byond' => $byond], JSON_THROW_ON_ERROR),
        ]);

        $this->recordChronicle(
            WorldService::DEFAULT_ZONE_ID,
            'frontier_ring_charted',
            "{$name} Charted",
            "Scouts charted {$name} (Miasma {$miasma}, Mana {$mana}, {$pylonsReq} ward pylons required).",
            $characterId,
            ['ring_number' => $ringNumber, 'seed' => $seed]
        );

        return [
            'ring_number' => $ringNumber,
            'slug' => $slug,
            'name' => $name,
            'seed' => $seed,
            'miasma_baseline' => $miasma,
            'mana_baseline' => $mana,
            'ruin_density' => $ruinDensity,
            'pylons_active' => 0,
            'pylons_required' => $pylonsReq,
            'status' => 'miasma_choked',
            'created' => true,
            'byond' => $byond,
        ];
    }

    // -------------------------------------------------------------------------
    // Living Nation Chronicle (Wave D)
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $metadata
     */
    public function recordChronicle(
        ?string $zoneId,
        string $eventType,
        string $title,
        string $narrative,
        ?string $actorCharacterId = null,
        array $metadata = [],
    ): string {
        $id = Uuid::v4();
        $ins = $this->pdo->prepare(
            'INSERT INTO world_chronicle (id, zone_id, event_type, title, narrative, actor_character_id, metadata_json)
             VALUES (:id, :zid, :et, :title, :nar, :actor, :meta)'
        );
        $ins->execute([
            'id' => $id,
            'zid' => $zoneId,
            'et' => $eventType,
            'title' => $title,
            'nar' => $narrative,
            'actor' => $actorCharacterId,
            'meta' => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function listChronicle(array $filters = []): array
    {
        $sql = 'SELECT * FROM world_chronicle WHERE 1=1';
        $params = [];
        if (!empty($filters['event_type'])) {
            $sql .= ' AND event_type = :et';
            $params['et'] = (string) $filters['event_type'];
        }
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 50)));
        $sql .= ' ORDER BY recorded_at DESC LIMIT ' . $limit;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (string) $row['id'],
                'zone_id' => $row['zone_id'] !== null ? (string) $row['zone_id'] : null,
                'event_type' => (string) $row['event_type'],
                'title' => (string) $row['title'],
                'narrative' => (string) $row['narrative'],
                'actor_character_id' => $row['actor_character_id'] !== null ? (string) $row['actor_character_id'] : null,
                'metadata' => json_decode((string) $row['metadata_json'], true) ?: [],
                'recorded_at' => $row['recorded_at'],
            ];
        }

        return $out;
    }

    /**
     * Render the Living Nation Chronicle as a Markdown chapter ready for mdBook Wiki or Discord File export.
     *
     * @param array<string, mixed> $filters
     */
    public function renderChronicleMarkdown(array $filters = []): string
    {
        $entries = $this->listChronicle($filters);
        $lines = [
            '# The Living Chronicle of Ironhaven',
            '',
            '_Generated automatically from the authoritative In Absentia ledger._',
            '',
        ];

        if ($entries === []) {
            $lines[] = '> The annals await the first recorded deeds of Ironhaven\'s citizens.';
            $lines[] = '';
        } else {
            foreach ($entries as $e) {
                $ts = (string) ($e['recorded_at'] ?? gmdate('c'));
                $type = strtoupper((string) $e['event_type']);
                $lines[] = "## [{$type}] {$e['title']}";
                $lines[] = "*Recorded: {$ts}*";
                $lines[] = '';
                $lines[] = (string) $e['narrative'];
                $lines[] = '';
            }
        }

        return implode("\n", $lines);
    }
}
