<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Ledger;

use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Database\Uuid;
use InAbsentia\Sidecar\Domain\EffortCalculator;
use InAbsentia\Sidecar\Domain\ExpertiseCalculator;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\HttpException;
use PDO;

final class ContractService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AccountService $accounts,
        private readonly GameDataLoader $gamedata,
        private readonly WebSocketHub $wsHub,
        private readonly ?TopicClient $topicClient = null,
        private readonly ?EconomyService $economy = null,
    ) {
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function listContracts(array $filters = []): array
    {
        $sql = 'SELECT * FROM contracts_read_model WHERE 1=1';
        $params = [];
        if (!empty($filters['zone_id'])) {
            $sql .= ' AND zone_id = :zid';
            $params['zid'] = (string) $filters['zone_id'];
        }
        if (!empty($filters['status'])) {
            $sql .= ' AND status = :st';
            $params['st'] = strtoupper((string) $filters['status']);
        }
        if (!empty($filters['contribution_mode'])) {
            $sql .= ' AND contribution_mode = :cm';
            $params['cm'] = strtoupper((string) $filters['contribution_mode']);
        }
        if (!empty($filters['character_id'])) {
            $sql .= ' AND owner_id = :oid';
            $params['oid'] = (string) $filters['character_id'];
        }
        $sql .= ' ORDER BY created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->formatContract($row);
        }

        return $out;
    }

    /**
     * Declare a new contract: validates ownership & gamedata, forwards mutation to BYOND via ia_contract_create,
     * upserts contracts_read_model, and fans out WebSocket event.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createContract(string $accountId, array $input): array
    {
        $characterId = (string) ($input['character_id'] ?? '');
        if ($characterId === '') {
            throw new HttpException(400, 'MISSING_CHARACTER_ID', 'character_id is required.');
        }
        $char = $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        if ((string) $char['status'] !== 'alive') {
            throw new HttpException(422, 'CHARACTER_NOT_ALIVE', 'Cannot create contracts for a dead or retired character.');
        }

        $type = strtoupper((string) ($input['type'] ?? 'CRAFT'));
        $knowledgeVariant = isset($input['knowledge_variant']) ? (string) $input['knowledge_variant'] : null;
        $targetKnowledge = isset($input['target_knowledge']) ? (string) $input['target_knowledge'] : $knowledgeVariant;
        $quantity = max(1, (int) ($input['quantity'] ?? 1));
        $recipe = $knowledgeVariant !== null ? $this->gamedata->recipe($knowledgeVariant) : null;

        $contributionMode = strtoupper((string) ($input['contribution_mode'] ?? ($recipe['default_contribution_mode'] ?? 'OWNER_ONLY')));
        $location = is_array($input['location'] ?? null) ? $input['location'] : [];
        $rawZone = (string) ($location['zone_id'] ?? ($char['zone_id'] ?? 'ironhaven'));
        $zoneUuid = $this->resolveZoneUuid($rawZone) ?? (string) ($char['zone_id'] ?? WorldService::DEFAULT_ZONE_ID);
        $zoneSlug = $this->resolveZoneSlug($rawZone) ?? 'ironhaven';
        $rpcLocation = $location;
        $rpcLocation['zone_id'] = $zoneSlug;

        $contractId = Uuid::v4();
        $rpcPayload = [
            'contract_id' => $contractId,
            'character_id' => $characterId,
            'type' => $type,
            'knowledge_variant' => $knowledgeVariant,
            'target_knowledge' => $targetKnowledge,
            'quantity' => $quantity,
            'contribution_mode' => $contributionMode,
            'location' => $rpcLocation,
        ];

        $remote = $this->topicClient !== null
            ? $this->topicClient->contractCreate($rpcPayload, $characterId)
            : [];

        $effectiveId = (string) ($remote['id'] ?? $remote['contract_id'] ?? $contractId);
        $effortRequired = (float) ($remote['effort_required'] ?? $remote['effort']['required'] ?? (($recipe['base_effort'] ?? 100) * $quantity));
        $drainRate = (float) ($remote['drain_rate'] ?? $remote['effort']['drain_rate'] ?? ($recipe['base_drain'] ?? 1.0));
        $commitment = (string) ($remote['commitment_category'] ?? ($recipe['commitment_category'] ?? 'PHYSICAL_LABOR'));

        $warnings = [];
        if ($recipe !== null) {
            $expertiseMap = $this->accounts->getCharacterExpertise($characterId);
            $disc = (string) ($recipe['discipline'] ?? 'smithing');
            $charExp = (float) ($expertiseMap[$disc] ?? 0.0);
            $diff = (float) ($recipe['difficulty'] ?? 15.0);
            $failChance = ExpertiseCalculator::estimateFailureChance($charExp, $diff);
            if ($failChance > 0.05) {
                $warnings[] = [
                    'type' => 'LOW_EXPERTISE',
                    'detail' => sprintf(
                        'Weighted expertise %.2f on difficulty-%.1f recipe. Estimated failure chance: %d%%.',
                        $charExp,
                        $diff,
                        (int) round($failChance * 100)
                    ),
                ];
            }
        }

        $contributors = is_array($remote['contributors'] ?? null) ? $remote['contributors'] : [[
            'character_id' => $characterId,
            'status' => 'ACTIVE',
            'effort_invested' => 0.0,
            'wu_generated' => 0.0,
            'current_efficiency' => 1.0,
        ]];

        $now = gmdate('c');
        $this->upsertReadModel([
            'id' => $effectiveId,
            'owner_id' => $characterId,
            'zone_id' => $zoneUuid !== '' ? $zoneUuid : null,
            'type' => $type,
            'knowledge_variant' => $knowledgeVariant,
            'target_knowledge' => $targetKnowledge,
            'commitment_category' => $commitment,
            'status' => (string) ($remote['status'] ?? 'ACTIVE'),
            'effort_required' => $effortRequired,
            'effort_invested' => (float) ($remote['effort_invested'] ?? $remote['effort']['invested'] ?? 0.0),
            'drain_rate' => $drainRate,
            'contribution_mode' => $contributionMode,
            'contributors' => $contributors,
            'infrastructure' => is_array($remote['infrastructure'] ?? null) ? $remote['infrastructure'] : ($recipe['infrastructure'] ?? []),
            'inputs' => is_array($remote['inputs'] ?? null) ? $remote['inputs'] : $this->formatRecipeInputs($recipe, $quantity),
            'output_spec' => is_array($remote['output_spec'] ?? null) ? $remote['output_spec'] : ($recipe['output'] ?? []),
            'location' => $location,
            'warnings' => $warnings,
            'started_at' => $now,
        ]);

        $contract = $this->getContract($effectiveId);

        if (isset($input['wage_pool_wu']) && is_numeric($input['wage_pool_wu']) && (float) $input['wage_pool_wu'] > 0.0 && $this->economy !== null) {
            $contract['wage_escrow'] = $this->economy->escrowContractWage(
                $accountId,
                $effectiveId,
                $characterId,
                (float) $input['wage_pool_wu']
            );
        }

        $this->wsHub->publish('character:' . $characterId, 'contract.started', $contract);
        if ($zoneUuid !== '') {
            $this->wsHub->publish('zone:' . $zoneUuid, 'contract.started', $contract);
        }

        return $contract;
    }

    /**
     * Declare an EXCAVATE_RUIN contract to excavate a buried ruin and recover unidentified relics.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createExcavateContract(string $accountId, array $input, ?AuditService $audit = null): array
    {
        $characterId = (string) ($input['character_id'] ?? '');
        $ruinId = (string) ($input['ruin_id'] ?? '');
        if ($characterId === '' || $ruinId === '') {
            throw new HttpException(400, 'MISSING_EXCAVATE_PARAMS', 'character_id and ruin_id are required.');
        }
        $char = $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        $ruin = $this->gamedata->ruin($ruinId);
        if ($ruin === null) {
            throw new HttpException(404, 'UNKNOWN_RUIN', "Unknown ruin: {$ruinId}");
        }

        $rawZone = (string) ($input['zone_id'] ?? 'ironhaven');
        $zoneSlug = $this->resolveZoneSlug($rawZone) ?? 'ironhaven';
        $zoneUuid = $this->resolveZoneUuid($rawZone) ?? (string) ($char['zone_id'] ?? WorldService::DEFAULT_ZONE_ID);
        $contractId = Uuid::v4();

        $remote = $this->topicClient !== null
            ? $this->topicClient->ruinExcavate([
                'contract_id' => $contractId,
                'character_id' => $characterId,
                'zone_id' => $zoneSlug,
                'ruin_id' => $ruinId,
                'contribution_mode' => strtoupper((string) ($input['contribution_mode'] ?? 'OPEN')),
            ], $characterId)
            : [];

        $effectiveId = (string) ($remote['id'] ?? $remote['contract_id'] ?? $contractId);
        $this->upsertReadModel([
            'id' => $effectiveId,
            'owner_id' => $characterId,
            'zone_id' => $zoneUuid,
            'type' => 'EXCAVATE_RUIN',
            'knowledge_variant' => null,
            'target_knowledge' => $ruinId,
            'commitment_category' => 'PHYSICAL_LABOR',
            'status' => (string) ($remote['status'] ?? 'ACTIVE'),
            'effort_required' => (float) ($remote['effort_required'] ?? ($ruin['effort_required'] ?? 120)),
            'effort_invested' => (float) ($remote['effort_invested'] ?? 0.0),
            'drain_rate' => (float) ($remote['drain_rate'] ?? 1.1),
            'contribution_mode' => strtoupper((string) ($input['contribution_mode'] ?? 'OPEN')),
            'output_spec' => ['type' => 'ruin_excavation', 'ruin_id' => $ruinId, 'name' => $ruin['name']],
        ]);

        $contract = $this->getContract($effectiveId);
        $audit?->record($accountId, $characterId, 'contract', $effectiveId, 'contract.excavate', null, [
            'ruin_id' => $ruinId,
            'zone_id' => $zoneUuid,
        ]);
        $this->wsHub->publish('zone:' . $zoneUuid, 'contract.started', $contract);

        return $contract;
    }

    /**
     * Declare an ARTIFICE_RUNE contract binding a rune from runes.json into a mana-infused item.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createArtificeContract(string $accountId, array $input, ?AuditService $audit = null): array
    {
        $characterId = (string) ($input['character_id'] ?? '');
        $runeId = (string) ($input['rune_id'] ?? '');
        $itemId = (string) ($input['item_id'] ?? '');
        if ($characterId === '' || $runeId === '') {
            throw new HttpException(400, 'MISSING_ARTIFICE_PARAMS', 'character_id and rune_id are required.');
        }

        $char = $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        if ((string) $char['status'] !== 'alive') {
            throw new HttpException(422, 'CHARACTER_NOT_ALIVE', 'Only living characters may artifice runes.');
        }
        $rune = $this->gamedata->rune($runeId);
        if ($rune === null) {
            throw new HttpException(404, 'UNKNOWN_RUNE', "Unknown rune: {$runeId}");
        }

        $manaAlloc = isset($input['mana_allocation']) ? (float) $input['mana_allocation'] : (float) ($rune['mana_cost'] ?? 10);
        $maxCap = (float) ($rune['effective_cap'] ?? 30);
        $instability = $maxCap > 0.0 ? round(max(0.0, ($manaAlloc / $maxCap) * (float) ($rune['instability_weight'] ?? 1.0)), 4) : 0.0;
        $contractId = Uuid::v4();

        $rpcPayload = [
            'contract_id' => $contractId,
            'character_id' => $characterId,
            'rune_id' => $runeId,
            'item_id' => $itemId !== '' ? $itemId : null,
            'mana_allocation' => $manaAlloc,
            'contribution_mode' => strtoupper((string) ($input['contribution_mode'] ?? 'OWNER_ONLY')),
        ];
        $remote = $this->topicClient !== null
            ? $this->topicClient->artificeRune($rpcPayload, $characterId)
            : [];

        $effectiveId = (string) ($remote['id'] ?? $remote['contract_id'] ?? $contractId);
        $recipe = $this->gamedata->recipe('artifice_rune:bind');
        $zoneId = (string) ($char['zone_id'] ?? WorldService::DEFAULT_ZONE_ID);

        $this->upsertReadModel([
            'id' => $effectiveId,
            'owner_id' => $characterId,
            'zone_id' => $zoneId,
            'type' => 'ARTIFICE_RUNE',
            'knowledge_variant' => 'artifice_rune:bind',
            'target_knowledge' => $runeId,
            'commitment_category' => 'MENTAL_FOCUS',
            'status' => (string) ($remote['status'] ?? 'ACTIVE'),
            'effort_required' => (float) ($remote['effort_required'] ?? ($recipe['base_effort'] ?? 110)),
            'effort_invested' => (float) ($remote['effort_invested'] ?? 0.0),
            'drain_rate' => (float) ($remote['drain_rate'] ?? ($recipe['base_drain'] ?? 1.1)),
            'contribution_mode' => strtoupper((string) ($input['contribution_mode'] ?? 'OWNER_ONLY')),
            'output_spec' => ['type' => 'rune_binding', 'rune_id' => $runeId, 'item_id' => $itemId, 'mana_allocation' => $manaAlloc],
        ]);

        $artificeId = Uuid::v4();
        $ins = $this->pdo->prepare(
            'INSERT INTO artificed_items (id, item_id, character_id, rune_id, mana_allocated, max_mana_capacity, instability, status)
             VALUES (:id, :iid, :cid, :rid, :ma, :mc, :inst, :st)'
        );
        $ins->execute([
            'id' => $artificeId,
            'iid' => $itemId !== '' ? $itemId : $effectiveId,
            'cid' => $characterId,
            'rid' => $runeId,
            'ma' => $manaAlloc,
            'mc' => $maxCap,
            'inst' => $instability,
            'st' => 'binding',
        ]);

        $contract = $this->getContract($effectiveId);
        $contract['artifice'] = [
            'id' => $artificeId,
            'rune_id' => $runeId,
            'item_id' => $itemId !== '' ? $itemId : null,
            'mana_allocated' => $manaAlloc,
            'effective_cap' => $maxCap,
            'instability_risk' => $instability,
        ];

        $audit?->record($accountId, $characterId, 'contract', $effectiveId, 'contract.artifice', null, $contract['artifice']);
        $this->wsHub->publish('character:' . $characterId, 'contract.started', $contract);

        return $contract;
    }

    /**
     * Declare a TEACH_KNOWLEDGE mentorship contract between a mentor and an apprentice.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createTeachContract(string $accountId, array $input, ?AuditService $audit = null): array
    {
        $mentorId = (string) ($input['character_id'] ?? ($input['mentor_character_id'] ?? ''));
        $apprenticeId = (string) ($input['apprentice_character_id'] ?? ($input['apprentice_char_id'] ?? ''));
        $knowledgeId = (string) ($input['knowledge_id'] ?? ($input['knowledge_variant'] ?? ''));
        if ($mentorId === '' || $apprenticeId === '' || $knowledgeId === '') {
            throw new HttpException(400, 'MISSING_TEACH_PARAMS', 'character_id, apprentice_character_id, and knowledge_id are required.');
        }
        if ($mentorId === $apprenticeId) {
            throw new HttpException(400, 'SELF_TEACH', 'A character cannot teach themselves.');
        }

        $mentor = $this->accounts->assertCharacterOwnedBy($mentorId, $accountId);
        $this->accounts->getCharacterRaw($apprenticeId);

        $mentorKnown = array_column($this->accounts->getCharacterKnowledge($mentorId), 'id');
        if (!in_array($knowledgeId, $mentorKnown, true)) {
            throw new HttpException(422, 'MISSING_KNOWLEDGE', "Mentor does not know '{$knowledgeId}'.");
        }

        $contractId = Uuid::v4();
        $rpcPayload = [
            'contract_id' => $contractId,
            'character_id' => $mentorId,
            'mentor_character_id' => $mentorId,
            'apprentice_character_id' => $apprenticeId,
            'knowledge_variant' => $knowledgeId,
            'knowledge_id' => $knowledgeId,
        ];
        $remote = $this->topicClient !== null
            ? $this->topicClient->teachKnowledge($rpcPayload, $mentorId)
            : [];

        $effectiveId = (string) ($remote['id'] ?? $remote['contract_id'] ?? $contractId);
        $recipe = $this->gamedata->recipe('teach_knowledge:mentor');
        $zoneId = (string) ($mentor['zone_id'] ?? WorldService::DEFAULT_ZONE_ID);

        $this->upsertReadModel([
            'id' => $effectiveId,
            'owner_id' => $mentorId,
            'zone_id' => $zoneId,
            'type' => 'TEACH_KNOWLEDGE',
            'knowledge_variant' => 'teach_knowledge:mentor',
            'target_knowledge' => $knowledgeId,
            'commitment_category' => 'MENTAL_FOCUS',
            'status' => (string) ($remote['status'] ?? 'ACTIVE'),
            'effort_required' => (float) ($remote['effort_required'] ?? ($recipe['base_effort'] ?? 90)),
            'effort_invested' => (float) ($remote['effort_invested'] ?? 0.0),
            'drain_rate' => (float) ($remote['drain_rate'] ?? ($recipe['base_drain'] ?? 0.9)),
            'contribution_mode' => 'INVITE_ONLY',
            'contributors' => [
                ['character_id' => $mentorId, 'status' => 'ACTIVE', 'effort_invested' => 0.0, 'wu_generated' => 0.0],
                ['character_id' => $apprenticeId, 'status' => 'ACTIVE', 'effort_invested' => 0.0, 'wu_generated' => 0.0],
            ],
            'output_spec' => ['type' => 'knowledge_transfer', 'knowledge_id' => $knowledgeId, 'apprentice_character_id' => $apprenticeId],
        ]);

        $contract = $this->getContract($effectiveId);
        $audit?->record($accountId, $mentorId, 'contract', $effectiveId, 'contract.teach', null, [
            'mentor_character_id' => $mentorId,
            'apprentice_character_id' => $apprenticeId,
            'knowledge_id' => $knowledgeId,
        ]);
        $this->wsHub->publish('character:' . $mentorId, 'contract.started', $contract);
        $this->wsHub->publish('character:' . $apprenticeId, 'contract.started', $contract);

        return $contract;
    }

    /**
     * Declare an OPEN RECLAIM_TERRITORY ward-pylon contract pushing back frontier Miasma.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createReclaimContract(string $accountId, array $input, ?AuditService $audit = null): array
    {
        $characterId = (string) ($input['character_id'] ?? '');
        if ($characterId === '') {
            throw new HttpException(400, 'MISSING_CHARACTER_ID', 'character_id is required.');
        }
        $char = $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        $targetRegion = (string) ($input['target_region'] ?? 'ashen_frontier');
        if ($this->gamedata->region($targetRegion) === null) {
            throw new HttpException(404, 'UNKNOWN_REGION', "Unknown region: {$targetRegion}");
        }

        $rawZone = (string) ($input['zone_id'] ?? 'ironhaven');
        $zoneSlug = $this->resolveZoneSlug($rawZone) ?? 'ironhaven';
        $contractId = Uuid::v4();
        $rpcPayload = [
            'contract_id' => $contractId,
            'character_id' => $characterId,
            'zone_id' => $zoneSlug,
            'target_region' => $targetRegion,
            'contribution_mode' => strtoupper((string) ($input['contribution_mode'] ?? 'OPEN')),
        ];
        $remote = $this->topicClient !== null
            ? $this->topicClient->reclaimTerritory($rpcPayload, $characterId)
            : [];

        $effectiveId = (string) ($remote['id'] ?? $remote['contract_id'] ?? $contractId);
        $recipe = $this->gamedata->recipe('guild_ward_pylon:basic');
        $zoneUuid = $this->resolveZoneUuid($zoneSlug) ?? (string) ($char['zone_id'] ?? WorldService::DEFAULT_ZONE_ID);

        $this->upsertReadModel([
            'id' => $effectiveId,
            'owner_id' => $characterId,
            'zone_id' => $zoneUuid,
            'type' => 'RECLAIM_TERRITORY',
            'knowledge_variant' => 'guild_ward_pylon:basic',
            'target_knowledge' => $targetRegion,
            'commitment_category' => 'CIVIC_DUTY',
            'status' => (string) ($remote['status'] ?? 'ACTIVE'),
            'effort_required' => (float) ($remote['effort_required'] ?? ($recipe['base_effort'] ?? 200)),
            'effort_invested' => (float) ($remote['effort_invested'] ?? 0.0),
            'drain_rate' => (float) ($remote['drain_rate'] ?? ($recipe['base_drain'] ?? 1.3)),
            'contribution_mode' => 'OPEN',
            'output_spec' => ['type' => 'territory_reclaim', 'target_region' => $targetRegion, 'structure_id' => 'guild_ward_pylon'],
        ]);

        $contract = $this->getContract($effectiveId);
        $audit?->record($accountId, $characterId, 'contract', $effectiveId, 'contract.reclaim', null, [
            'zone_id' => $zoneUuid,
            'target_region' => $targetRegion,
        ]);
        $this->wsHub->publish('zone:' . $zoneUuid, 'contract.started', $contract);
        $this->wsHub->publish('world', 'contract.started', $contract);

        return $contract;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContract(string $contractId): array
    {
        $row = $this->getContractRaw($contractId);

        return $this->formatContract($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function pauseOrResumeContract(string $accountId, string $contractId, string $action): array
    {
        $action = strtolower(trim($action));
        if (!in_array($action, ['pause', 'resume'], true)) {
            throw new HttpException(400, 'INVALID_ACTION', 'action must be pause or resume.');
        }

        $row = $this->getContractRaw($contractId);
        $ownerId = (string) $row['owner_id'];
        $this->accounts->assertCharacterOwnedBy($ownerId, $accountId);

        if ($action === 'pause') {
            if ($this->topicClient !== null) {
                $this->topicClient->contractPause($contractId, $ownerId, $ownerId);
            }
            $now = gmdate('c');
            $deadline = gmdate('c', time() + 86400);
            $upd = $this->pdo->prepare(
                'UPDATE contracts_read_model
                 SET status = :st, pause_reason = :pr, paused_at = :pa, pause_deadline = :pd, updated_at = :u
                 WHERE id = :id'
            );
            $upd->execute([
                'st' => 'PAUSED',
                'pr' => 'PLAYER_INITIATED',
                'pa' => $now,
                'pd' => $deadline,
                'u' => $now,
                'id' => $contractId,
            ]);
            $contract = $this->getContract($contractId);
            $this->wsHub->publish('character:' . $ownerId, 'contract.paused', $contract);

            return $contract;
        }

        if ($this->topicClient !== null) {
            $this->topicClient->contractResume($contractId, $ownerId, $ownerId);
        }
        $upd = $this->pdo->prepare(
            'UPDATE contracts_read_model
             SET status = :st, pause_reason = NULL, paused_at = NULL, pause_deadline = NULL, updated_at = :u
             WHERE id = :id'
        );
        $upd->execute(['st' => 'ACTIVE', 'u' => gmdate('c'), 'id' => $contractId]);
        $contract = $this->getContract($contractId);
        $this->wsHub->publish('character:' . $ownerId, 'contract.resumed', $contract);

        return $contract;
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelContract(string $accountId, string $contractId): array
    {
        $row = $this->getContractRaw($contractId);
        $ownerId = (string) $row['owner_id'];
        $this->accounts->assertCharacterOwnedBy($ownerId, $accountId);

        $remote = $this->topicClient !== null
            ? $this->topicClient->contractCancel($contractId, $ownerId, $ownerId)
            : [];

        $upd = $this->pdo->prepare(
            'UPDATE contracts_read_model SET status = :st, completed_at = :ts, updated_at = :ts2 WHERE id = :id'
        );
        $now = gmdate('c');
        $upd->execute(['st' => 'CANCELLED', 'ts' => $now, 'ts2' => $now, 'id' => $contractId]);

        $contract = $this->getContract($contractId);
        if (isset($remote['materials_recovered'])) {
            $contract['materials_recovered'] = $remote['materials_recovered'];
        }
        if ($this->economy !== null) {
            $refund = $this->economy->refundContractWages($contractId);
            if ($refund !== null) {
                $contract['wage_refund'] = $refund;
            }
        }
        $this->wsHub->publish('character:' . $ownerId, 'contract.cancelled', $contract);

        return $contract;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getContributions(string $contractId): array
    {
        $contract = $this->getContract($contractId);

        return $contract['contributors'];
    }

    /**
     * @return array<string, mixed>
     */
    public function contribute(string $accountId, string $contractId, string $characterId): array
    {
        $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        $row = $this->getContractRaw($contractId);

        if ($this->topicClient !== null) {
            $this->topicClient->contractContribute($contractId, $characterId, $characterId);
        }

        $contributors = json_decode((string) $row['contributors_json'], true) ?: [];
        $found = false;
        foreach ($contributors as &$c) {
            if (($c['character_id'] ?? null) === $characterId) {
                $c['status'] = 'ACTIVE';
                $found = true;
                break;
            }
        }
        unset($c);

        if (!$found) {
            $contributors[] = [
                'character_id' => $characterId,
                'status' => 'ACTIVE',
                'effort_invested' => 0.0,
                'wu_generated' => 0.0,
                'current_efficiency' => 1.0,
            ];
        }

        $upd = $this->pdo->prepare('UPDATE contracts_read_model SET contributors_json = :cj, updated_at = :u WHERE id = :id');
        $upd->execute([
            'cj' => json_encode($contributors, JSON_THROW_ON_ERROR),
            'u' => gmdate('c'),
            'id' => $contractId,
        ]);

        return $this->getContract($contractId);
    }

    /**
     * @return array<string, mixed>
     */
    public function withdraw(string $accountId, string $contractId, string $characterId): array
    {
        $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        $row = $this->getContractRaw($contractId);

        if ($this->topicClient !== null) {
            $this->topicClient->contractWithdraw($contractId, $characterId, $characterId);
        }

        $contributors = json_decode((string) $row['contributors_json'], true) ?: [];
        foreach ($contributors as &$c) {
            if (($c['character_id'] ?? null) === $characterId) {
                $c['status'] = 'WITHDRAWN';
            }
        }
        unset($c);

        $upd = $this->pdo->prepare('UPDATE contracts_read_model SET contributors_json = :cj, updated_at = :u WHERE id = :id');
        $upd->execute([
            'cj' => json_encode($contributors, JSON_THROW_ON_ERROR),
            'u' => gmdate('c'),
            'id' => $contractId,
        ]);

        return $this->getContract($contractId);
    }

    /**
     * @return array<string, mixed>
     */
    public function approveContributor(string $accountId, string $contractId, string $targetCharId): array
    {
        $row = $this->getContractRaw($contractId);
        $ownerId = (string) $row['owner_id'];
        $this->accounts->assertCharacterOwnedBy($ownerId, $accountId);

        if ($this->topicClient !== null) {
            $this->topicClient->contractApprove($contractId, $ownerId, $targetCharId, $ownerId);
        }

        return [
            'contract_id' => $contractId,
            'approved_character_id' => $targetCharId,
            'status' => 'approved',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function inviteContributor(string $accountId, string $contractId, string $targetCharId): array
    {
        $row = $this->getContractRaw($contractId);
        $ownerId = (string) $row['owner_id'];
        $this->accounts->assertCharacterOwnedBy($ownerId, $accountId);

        if ($this->topicClient !== null) {
            $this->topicClient->contractInvite($contractId, $ownerId, $targetCharId, $ownerId);
        }

        return [
            'contract_id' => $contractId,
            'invited_character_id' => $targetCharId,
            'status' => 'invited',
        ];
    }

    /**
     * Submit an experimental research trial via BYOND ia_research_trial and persist observations to research_trials.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    public function submitResearchTrial(
        string $accountId,
        string $contractId,
        string $characterId,
        array $parameters,
    ): array {
        $this->accounts->assertCharacterOwnedBy($characterId, $accountId);
        $row = $this->getContractRaw($contractId);
        $targetKnowledge = $row['target_knowledge'] !== null ? (string) $row['target_knowledge'] : null;

        $remote = $this->topicClient !== null
            ? $this->topicClient->researchTrial($contractId, $characterId, $parameters, $characterId)
            : $this->evaluateLocalTrialFallback($targetKnowledge, $parameters);

        $trialId = (string) ($remote['trial_id'] ?? Uuid::v4());
        $consumed = is_array($remote['materials_consumed'] ?? null) ? $remote['materials_consumed'] : [];
        $produced = is_array($remote['research_materials_produced'] ?? null)
            ? $remote['research_materials_produced']
            : (is_array($remote['drops'] ?? null) ? $remote['drops'] : []);
        $observations = is_array($remote['observations'] ?? null)
            ? $remote['observations']
            : (isset($remote['observation']) && is_string($remote['observation']) && $remote['observation'] !== ''
                ? [$remote['observation']]
                : []);

        $this->recordTrialRow($trialId, $contractId, $characterId, $targetKnowledge, $parameters, $consumed, $produced, $observations);

        return [
            'trial_id' => $trialId,
            'contract_id' => $contractId,
            'target_knowledge' => $targetKnowledge,
            'materials_consumed' => $consumed,
            'research_materials_produced' => $produced,
            'observations' => $observations,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listContractTrials(string $contractId): array
    {
        $this->getContractRaw($contractId);
        $stmt = $this->pdo->prepare('SELECT * FROM research_trials WHERE contract_id = :cid ORDER BY created_at DESC');
        $stmt->execute(['cid' => $contractId]);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'trial_id' => $row['id'],
                'contract_id' => $row['contract_id'],
                'character_id' => $row['character_id'],
                'target_knowledge' => $row['target_knowledge'],
                'parameters' => json_decode((string) $row['parameters_json'], true) ?: [],
                'materials_consumed' => json_decode((string) $row['materials_consumed_json'], true) ?: [],
                'research_materials_produced' => json_decode((string) $row['materials_produced_json'], true) ?: [],
                'observations' => json_decode((string) $row['observations_json'], true) ?: [],
                'created_at' => $row['created_at'],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $parameters
     * @param list<array<string, mixed>> $consumed
     * @param list<array<string, mixed>> $produced
     * @param list<string> $observations
     */
    public function recordTrialRow(
        string $trialId,
        string $contractId,
        string $characterId,
        ?string $targetKnowledge,
        array $parameters,
        array $consumed,
        array $produced,
        array $observations,
    ): void {
        $ins = $this->pdo->prepare(
            'INSERT INTO research_trials
             (id, contract_id, character_id, target_knowledge, parameters_json, materials_consumed_json, materials_produced_json, observations_json)
             VALUES (:id, :cid, :char_id, :tk, :params, :cons, :prod, :obs)'
        );
        $ins->execute([
            'id' => $trialId,
            'cid' => $contractId,
            'char_id' => $characterId,
            'tk' => $targetKnowledge,
            'params' => json_encode($parameters, JSON_THROW_ON_ERROR),
            'cons' => json_encode($consumed, JSON_THROW_ON_ERROR),
            'prod' => json_encode($produced, JSON_THROW_ON_ERROR),
            'obs' => json_encode($observations, JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function upsertReadModel(array $data): void
    {
        $id = (string) ($data['id'] ?? $data['contract_id'] ?? '');
        if ($id === '') {
            throw new HttpException(400, 'MISSING_CONTRACT_ID', 'Contract payload requires id or contract_id.');
        }

        $ownerId = (string) ($data['owner_id'] ?? $data['owner_char_id'] ?? '');
        $zoneId = $this->resolveZoneUuid(isset($data['zone_id']) ? (string) $data['zone_id'] : null);
        $contributors = isset($data['contributors']) && is_array($data['contributors'])
            ? self::normalizeContributors($data['contributors'])
            : null;

        $check = $this->pdo->prepare('SELECT id FROM contracts_read_model WHERE id = :id');
        $check->execute(['id' => $id]);
        $exists = $check->fetchColumn() !== false;

        $now = gmdate('c');
        if (!$exists) {
            $ins = $this->pdo->prepare(
                'INSERT INTO contracts_read_model
                 (id, owner_id, zone_id, type, knowledge_variant, target_knowledge, commitment_category,
                  status, pause_reason, pause_detail, paused_at, pause_deadline,
                  effort_required, effort_invested, drain_rate, contribution_mode,
                  contributors_json, infrastructure_json, inputs_json, output_spec_json, location_json,
                  wu_total, tax_rate, warnings_json, started_at, completed_at, updated_at)
                 VALUES (:id, :oid, :zid, :type, :kv, :tk, :cc,
                  :st, :pr, :pdet, :pa, :pd,
                  :ereq, :einv, :dr, :cm,
                  :cj, :inf, :inp, :out, :loc,
                  :wu, :tr, :warn, :sa, :ca, :ua)'
            );
            $ins->execute([
                'id' => $id,
                'oid' => $ownerId,
                'zid' => $zoneId,
                'type' => (string) ($data['type'] ?? 'CRAFT'),
                'kv' => $data['knowledge_variant'] ?? null,
                'tk' => $data['target_knowledge'] ?? null,
                'cc' => (string) ($data['commitment_category'] ?? 'PHYSICAL_LABOR'),
                'st' => (string) ($data['status'] ?? 'ACTIVE'),
                'pr' => $data['pause_reason'] ?? null,
                'pdet' => isset($data['pause_detail']) ? json_encode($data['pause_detail'], JSON_THROW_ON_ERROR) : null,
                'pa' => $data['paused_at'] ?? null,
                'pd' => $data['pause_deadline'] ?? null,
                'ereq' => (float) ($data['effort_required'] ?? 100.0),
                'einv' => (float) ($data['effort_invested'] ?? 0.0),
                'dr' => (float) ($data['drain_rate'] ?? 1.0),
                'cm' => (string) ($data['contribution_mode'] ?? 'OWNER_ONLY'),
                'cj' => json_encode($contributors ?? [], JSON_THROW_ON_ERROR),
                'inf' => json_encode($data['infrastructure'] ?? [], JSON_THROW_ON_ERROR),
                'inp' => json_encode($data['inputs'] ?? [], JSON_THROW_ON_ERROR),
                'out' => json_encode($data['output_spec'] ?? [], JSON_THROW_ON_ERROR),
                'loc' => json_encode($data['location'] ?? [], JSON_THROW_ON_ERROR),
                'wu' => (float) ($data['wu_total'] ?? 0.0),
                'tr' => (float) ($data['tax_rate'] ?? 0.05),
                'warn' => json_encode($data['warnings'] ?? [], JSON_THROW_ON_ERROR),
                'sa' => $data['started_at'] ?? $now,
                'ca' => $data['completed_at'] ?? null,
                'ua' => $now,
            ]);

            return;
        }

        $upd = $this->pdo->prepare(
            'UPDATE contracts_read_model
             SET status = COALESCE(:st, status),
                 pause_reason = :pr,
                 effort_invested = COALESCE(:einv, effort_invested),
                 contributors_json = COALESCE(:cj, contributors_json),
                 wu_total = COALESCE(:wu, wu_total),
                 completed_at = COALESCE(:ca, completed_at),
                 updated_at = :ua
             WHERE id = :id'
        );
        $upd->execute([
            'st' => $data['status'] ?? null,
            'pr' => $data['pause_reason'] ?? null,
            'einv' => isset($data['effort_invested']) ? (float) $data['effort_invested'] : null,
            'cj' => $contributors !== null ? json_encode($contributors, JSON_THROW_ON_ERROR) : null,
            'wu' => isset($data['wu_total']) ? (float) $data['wu_total'] : null,
            'ca' => $data['completed_at'] ?? null,
            'ua' => $now,
            'id' => $id,
        ]);
    }

    /**
     * @param list<mixed> $rows
     * @return list<array<string, mixed>>
     */
    public static function normalizeContributors(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $charId = (string) ($row['character_id'] ?? $row['char_id'] ?? '');
            $activeSeconds = isset($row['active_seconds']) ? (int) $row['active_seconds'] : 0;
            $wu = isset($row['wu_generated'])
                ? (float) $row['wu_generated']
                : ($activeSeconds > 0 ? round($activeSeconds / 60.0, 6) : 0.0);

            $out[] = array_merge($row, [
                'character_id' => $charId,
                'status' => (string) ($row['status'] ?? 'ACTIVE'),
                'effort_invested' => (float) ($row['effort_invested'] ?? 0.0),
                'active_seconds' => $activeSeconds,
                'wu_generated' => $wu,
                'current_efficiency' => (float) ($row['current_efficiency'] ?? 1.0),
            ]);
        }

        return $out;
    }

    private function resolveZoneUuid(?string $idOrSlug): ?string
    {
        if ($idOrSlug === null || $idOrSlug === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT id FROM zones WHERE id = :v OR slug = :v2 LIMIT 1');
        $stmt->execute(['v' => $idOrSlug, 'v2' => $idOrSlug]);
        $found = $stmt->fetchColumn();

        return $found !== false ? (string) $found : null;
    }

    private function resolveZoneSlug(?string $idOrSlug): ?string
    {
        if ($idOrSlug === null || $idOrSlug === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT slug FROM zones WHERE id = :v OR slug = :v2 LIMIT 1');
        $stmt->execute(['v' => $idOrSlug, 'v2' => $idOrSlug]);
        $found = $stmt->fetchColumn();

        return $found !== false ? (string) $found : null;
    }

    /** @return array<string, mixed> */
    private function getContractRaw(string $contractId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM contracts_read_model WHERE id = :id');
        $stmt->execute(['id' => $contractId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'CONTRACT_NOT_FOUND', 'Contract not found.');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatContract(array $row): array
    {
        $req = (float) $row['effort_required'];
        $inv = (float) $row['effort_invested'];
        $drain = (float) $row['drain_rate'];
        $eta = (string) $row['status'] === 'ACTIVE'
            ? EffortCalculator::estimateEtaSeconds($req, $inv, $drain)
            : null;

        return [
            'id' => (string) $row['id'],
            'owner_id' => (string) $row['owner_id'],
            'zone_id' => $row['zone_id'] !== null ? (string) $row['zone_id'] : null,
            'type' => (string) $row['type'],
            'knowledge_variant' => $row['knowledge_variant'] !== null ? (string) $row['knowledge_variant'] : null,
            'target_knowledge' => $row['target_knowledge'] !== null ? (string) $row['target_knowledge'] : null,
            'status' => (string) $row['status'],
            'commitment_category' => (string) $row['commitment_category'],
            'effort' => [
                'required' => $req,
                'invested' => $inv,
                'drain_rate' => $drain,
                'eta_seconds' => $eta,
            ],
            'pause' => $row['pause_reason'] !== null ? [
                'reason' => $row['pause_reason'],
                'detail' => $row['pause_detail'] !== null ? json_decode((string) $row['pause_detail'], true) : null,
                'paused_at' => $row['paused_at'],
                'deadline' => $row['pause_deadline'],
            ] : null,
            'contribution_mode' => (string) $row['contribution_mode'],
            'contributors' => json_decode((string) $row['contributors_json'], true) ?: [],
            'wu' => [
                'total_generated' => round((float) $row['wu_total'], 6),
                'tax_rate' => (float) $row['tax_rate'],
            ],
            'infrastructure' => [
                'requires' => json_decode((string) $row['infrastructure_json'], true) ?: [],
            ],
            'inputs' => json_decode((string) $row['inputs_json'], true) ?: [],
            'output_spec' => json_decode((string) $row['output_spec_json'], true) ?: [],
            'location' => json_decode((string) $row['location_json'], true) ?: [],
            'warnings' => json_decode((string) $row['warnings_json'], true) ?: [],
            'created_at' => $row['created_at'],
            'started_at' => $row['started_at'],
            'completed_at' => $row['completed_at'],
        ];
    }

    /**
     * @param array<string, mixed>|null $recipe
     * @return list<array<string, mixed>>
     */
    private function formatRecipeInputs(?array $recipe, int $quantity): array
    {
        if ($recipe === null || !is_array($recipe['materials'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ($recipe['materials'] as $item => $qty) {
            $out[] = [
                'item' => (string) $item,
                'quantity' => (int) $qty * $quantity,
                'reserved' => true,
            ];
        }

        return $out;
    }

    /**
     * Deterministic offline fallback if TopicClient is omitted in standalone unit mode.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    private function evaluateLocalTrialFallback(?string $targetKnowledge, array $parameters): array
    {
        $space = $targetKnowledge !== null ? $this->gamedata->experimentalTrialSpace($targetKnowledge) : null;
        if ($space === null) {
            return [
                'trial_id' => Uuid::v4(),
                'materials_consumed' => [],
                'research_materials_produced' => [],
                'observations' => ['Apparatus recorded baseline readings with no specific experimental target.'],
            ];
        }

        $solution = is_array($space['hidden_solution'] ?? null) ? $space['hidden_solution'] : [];
        $matches = 0;
        foreach ($solution as $k => $expected) {
            if (($parameters[$k] ?? null) === $expected) {
                $matches++;
            }
        }

        $outcomes = is_array($space['outcomes'] ?? null) ? $space['outcomes'] : [];
        $tier = 'miss';
        if ($matches >= (int) ($outcomes['close_match']['min_matches'] ?? 4)) {
            $tier = 'close_match';
        } elseif ($matches >= (int) ($outcomes['partial_match']['min_matches'] ?? 2)) {
            $tier = 'partial_match';
        }

        $outcome = is_array($outcomes[$tier] ?? null) ? $outcomes[$tier] : [];
        $consumed = [];
        foreach (($space['trial_materials'] ?? []) as $mat => $qty) {
            $consumed[] = ['item' => (string) $mat, 'quantity' => (int) $qty];
        }

        $produced = [];
        if ($tier === 'close_match') {
            foreach (($outcome['rewards'] ?? []) as $r) {
                $produced[] = [
                    'material' => (string) $r['research_material_id'],
                    'quantity' => (int) ($r['quantity'] ?? 1),
                ];
            }
        }

        return [
            'trial_id' => Uuid::v4(),
            'materials_consumed' => $consumed,
            'research_materials_produced' => $produced,
            'observations' => [(string) ($outcome['observation'] ?? 'Trial recorded.')],
        ];
    }
}
