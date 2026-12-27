<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Bridge;

use InAbsentia\Sidecar\Database\Uuid;
use InAbsentia\Sidecar\Ledger\AccountService;
use InAbsentia\Sidecar\Ledger\ContractService;
use InAbsentia\Sidecar\Ledger\EconomyService;
use InAbsentia\Sidecar\Ledger\WorldService;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\HttpException;
use InAbsentia\Sidecar\Security\Security;
use Psr\Http\Message\ServerRequestInterface;

final class WorldEventReceiver
{
    public function __construct(
        private readonly string $webhookSecret,
        private readonly AccountService $accounts,
        private readonly EconomyService $economy,
        private readonly ContractService $contracts,
        private readonly WorldService $world,
        private readonly WebSocketHub $wsHub,
    ) {
        if (strlen($this->webhookSecret) < Security::MIN_SECRET_LENGTH) {
            throw new \InvalidArgumentException('Webhook secret must be at least 32 characters.');
        }
    }

    /**
     * Authenticate and process an inbound BYOND world event webhook (fail-closed + idempotent).
     *
     * @return array<string, mixed>
     */
    public function handleRequest(ServerRequestInterface $request): array
    {
        $rawBody = (string) $request->getBody();
        $this->authenticateWebhook($request, $rawBody);

        try {
            $body = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new HttpException(400, 'INVALID_JSON', 'Webhook body must be valid JSON.');
        }

        if (!is_array($body) || !is_string($body['event'] ?? null)) {
            throw new HttpException(400, 'INVALID_WEBHOOK_PAYLOAD', 'event string is required.');
        }

        $event = $body['event'];
        $idempotencyKey = isset($body['idempotency_key']) && is_string($body['idempotency_key']) && $body['idempotency_key'] !== ''
            ? $body['idempotency_key']
            : null;
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];

        return $this->processEvent($event, $payload, $idempotencyKey);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function processEvent(string $event, array $payload, ?string $idempotencyKey = null): array
    {
        if ($idempotencyKey !== null) {
            $existing = $this->economy->findIdempotentResult($idempotencyKey);
            if ($existing !== null) {
                return array_merge($existing, ['idempotent_replay' => true]);
            }
        }

        $result = match ($event) {
            'contract.started', 'contract.progress', 'contract.paused', 'contract.resumed', 'contract.failed', 'contract.cancelled'
                => $this->handleContractLifecycle($event, $payload),
            'contract.completed' => $this->handleContractCompleted($payload, $idempotencyKey),
            'wu.mint' => $this->handleWuMint($payload, $idempotencyKey),
            'research.trial' => $this->handleResearchTrial($payload),
            'zone.sync' => $this->handleZoneSync($payload),
            'character.died', 'character.retired' => $this->handleCharacterTermination($event, $payload),
            'raid.warning', 'raid.started', 'raid.resolved' => $this->handleRaidEvent($event, $payload),
            default => throw new HttpException(400, 'UNKNOWN_WORLD_EVENT', "Unsupported world event: {$event}"),
        };

        // Record idempotency for events that don't already store their own (wu.mint stores its own key)
        if ($idempotencyKey !== null && $event !== 'wu.mint') {
            if ($this->economy->findIdempotentResult($idempotencyKey) === null) {
                $this->economy->recordIdempotentResult($idempotencyKey, $event, $result);
            }
        }

        return array_merge($result, ['idempotent_replay' => false]);
    }

    private function authenticateWebhook(ServerRequestInterface $request, string $rawBody): void
    {
        $token = $request->getHeaderLine('X-Webhook-Token');
        $sig = $request->getHeaderLine('X-Webhook-Signature');

        if ($sig !== '' && Security::verifyHmac($rawBody, $sig, $this->webhookSecret)) {
            return;
        }
        if ($token !== '' && Security::tokensEqual($token, $this->webhookSecret)) {
            return;
        }

        throw new HttpException(401, 'UNAUTHORIZED_WEBHOOK', 'Valid X-Webhook-Signature or X-Webhook-Token is required.');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handleContractLifecycle(string $event, array $payload): array
    {
        $contractId = (string) ($payload['id'] ?? $payload['contract_id'] ?? '');
        if ($contractId === '') {
            throw new HttpException(400, 'MISSING_CONTRACT_ID', 'Contract payload requires id or contract_id.');
        }

        $payload['id'] = $contractId;
        if (!isset($payload['owner_id']) && isset($payload['owner_char_id'])) {
            $payload['owner_id'] = (string) $payload['owner_char_id'];
        }

        $this->contracts->upsertReadModel($payload);
        $contract = $this->contracts->getContract($contractId);

        $this->wsHub->publish('character:' . $contract['owner_id'], $event, $contract);
        if (!empty($contract['zone_id'])) {
            $this->wsHub->publish('zone:' . $contract['zone_id'], $event, $contract);
        }

        return ['ok' => true, 'event' => $event, 'contract_id' => $contract['id']];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handleContractCompleted(array $payload, ?string $idempotencyKey): array
    {
        $contractId = (string) ($payload['id'] ?? $payload['contract_id'] ?? '');
        if ($contractId === '') {
            throw new HttpException(400, 'MISSING_CONTRACT_ID', 'Contract payload requires id or contract_id.');
        }

        $payload['id'] = $contractId;
        if (!isset($payload['owner_id']) && isset($payload['owner_char_id'])) {
            $payload['owner_id'] = (string) $payload['owner_char_id'];
        }
        $payload['status'] = 'COMPLETED';
        $payload['completed_at'] = $payload['completed_at'] ?? gmdate('c');

        $normalizedContributors = ContractService::normalizeContributors(
            is_array($payload['contributors'] ?? null) ? $payload['contributors'] : []
        );
        $payload['contributors'] = $normalizedContributors;

        if (!isset($payload['wu_total'])) {
            $sumWu = 0.0;
            foreach ($normalizedContributors as $nc) {
                $sumWu += (float) ($nc['wu_generated'] ?? 0.0);
            }
            $payload['wu_total'] = round($sumWu, 6);
        }

        $this->contracts->upsertReadModel($payload);
        $contract = $this->contracts->getContract($contractId);

        // Use canonical BYOND key "[contract_id]:[character_id]" so wu.mint + contract.completed NEVER double-mint!
        $minted = [];
        $zoneId = (string) ($payload['zone_id'] ?? $contract['zone_id'] ?? WorldService::DEFAULT_ZONE_ID);
        foreach ($normalizedContributors as $contrib) {
            $charId = (string) ($contrib['character_id'] ?? '');
            $wu = (float) ($contrib['wu_generated'] ?? 0.0);
            if ($charId !== '' && $wu > 0.0) {
                $mintKey = $contract['id'] . ':' . $charId;
                $minted[] = $this->economy->mintContractWu($mintKey, $contract['id'], $charId, $zoneId, $wu);
            }
            if ($charId !== '' && is_array($contrib['expertise_gained'] ?? null)) {
                foreach ($contrib['expertise_gained'] as $disc => $delta) {
                    $this->accounts->addCharacterExpertise($charId, (string) $disc, (float) $delta);
                }
            }
        }

        // Knowledge Completion grants knowledge to both character and Account Knowledge Library
        if (($contract['type'] ?? '') === 'KNOWLEDGE_COMPLETION' && !empty($contract['target_knowledge'])) {
            $this->accounts->grantCharacterKnowledge(
                (string) $contract['target_knowledge'],
                (string) $contract['owner_id'],
                'RESEARCH'
            );
        }

        // Physical outputs & passive research material drops (supports both Sidecar `items_created` and BYOND `output_summary`)
        $itemsToRecord = is_array($payload['items_created'] ?? null) ? $payload['items_created'] : [];
        if ($itemsToRecord === [] && is_array($payload['output_summary'] ?? null)) {
            $summary = $payload['output_summary'];
            foreach (($summary['produced'] ?? []) as $prod) {
                if (is_array($prod) && isset($prod['item_id'])) {
                    $itemsToRecord[] = [
                        'owner_type' => 'character',
                        'owner_id' => $contract['owner_id'],
                        'item_type' => (string) $prod['item_id'],
                        'item_subtype' => isset($prod['variant']) ? ($prod['item_id'] . ':' . $prod['variant']) : null,
                        'quality' => isset($prod['quality']) ? (string) $prod['quality'] : null,
                        'quantity' => max(1, (int) ($prod['quantity'] ?? 1)),
                    ];
                }
            }
            foreach (($summary['passive_drops'] ?? []) as $drop) {
                if (is_array($drop) && isset($drop['research_material_id'])) {
                    $itemsToRecord[] = [
                        'owner_type' => 'character',
                        'owner_id' => $contract['owner_id'],
                        'item_type' => 'research_material',
                        'item_subtype' => (string) $drop['research_material_id'],
                        'quantity' => max(1, (int) ($drop['quantity'] ?? 1)),
                    ];
                }
            }
        }

        foreach ($itemsToRecord as $item) {
            $ownerId = (string) ($item['owner_id'] ?? $contract['owner_id']);
            $this->accounts->addInventoryItem(
                (string) ($item['owner_type'] ?? 'character'),
                $ownerId,
                (string) ($item['item_type'] ?? 'crafted_item'),
                max(1, (int) ($item['quantity'] ?? 1)),
                isset($item['item_subtype']) ? (string) $item['item_subtype'] : null,
                isset($item['quality']) ? (string) $item['quality'] : null,
                is_array($item['metadata'] ?? null) ? $item['metadata'] : []
            );
            if (($item['item_type'] ?? '') === 'research_material') {
                $this->wsHub->publish('character:' . $ownerId, 'contract.research_material_drop', $item);
            }
        }

        $this->wsHub->publish('character:' . $contract['owner_id'], 'contract.completed', $contract);
        if (!empty($contract['zone_id'])) {
            $this->wsHub->publish('zone:' . $contract['zone_id'], 'contract.completed', $contract);
        }

        return [
            'ok' => true,
            'event' => 'contract.completed',
            'contract_id' => $contract['id'],
            'wu_mints' => $minted,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handleWuMint(array $payload, ?string $idempotencyKey): array
    {
        $contractId = (string) ($payload['contract_id'] ?? Uuid::v4());
        $characterId = (string) ($payload['character_id'] ?? $payload['char_id'] ?? '');
        $key = $idempotencyKey ?? (string) ($payload['idempotency_key'] ?? ($characterId !== '' ? "{$contractId}:{$characterId}" : ''));
        if ($key === '') {
            throw new HttpException(400, 'MISSING_IDEMPOTENCY_KEY', 'wu.mint requires idempotency_key.');
        }

        $grossWu = (float) ($payload['gross_wu'] ?? $payload['wu_gross'] ?? 0.0);

        return $this->economy->mintContractWu(
            $key,
            $contractId,
            $characterId,
            (string) ($payload['zone_id'] ?? WorldService::DEFAULT_ZONE_ID),
            $grossWu
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handleResearchTrial(array $payload): array
    {
        $trialId = (string) ($payload['trial_id'] ?? Uuid::v4());
        $contractId = (string) ($payload['contract_id'] ?? '');
        $characterId = (string) ($payload['character_id'] ?? $payload['char_id'] ?? '');
        if ($contractId === '' || $characterId === '') {
            throw new HttpException(400, 'INVALID_TRIAL_PAYLOAD', 'contract_id and character_id are required.');
        }

        $targetKnowledge = isset($payload['target_knowledge'])
            ? (string) $payload['target_knowledge']
            : (isset($payload['knowledge_id']) ? (string) $payload['knowledge_id'] : null);

        $produced = is_array($payload['research_materials_produced'] ?? null)
            ? $payload['research_materials_produced']
            : (is_array($payload['drops'] ?? null) ? $payload['drops'] : []);

        $observations = is_array($payload['observations'] ?? null)
            ? $payload['observations']
            : (isset($payload['observation']) && is_string($payload['observation']) && $payload['observation'] !== ''
                ? [$payload['observation']]
                : []);

        $this->contracts->recordTrialRow(
            $trialId,
            $contractId,
            $characterId,
            $targetKnowledge,
            is_array($payload['parameters'] ?? null) ? $payload['parameters'] : [],
            is_array($payload['materials_consumed'] ?? null) ? $payload['materials_consumed'] : [],
            $produced,
            $observations
        );

        $this->wsHub->publish('character:' . $characterId, 'contract.research_material_drop', $payload);

        return ['ok' => true, 'trial_id' => $trialId];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handleZoneSync(array $payload): array
    {
        $zoneId = (string) ($payload['zone_id'] ?? WorldService::DEFAULT_ZONE_ID);
        $zone = $this->world->syncZoneState($zoneId, $payload);
        $this->wsHub->publish('zone:' . $zone['id'], 'zone.update', $zone);
        $this->wsHub->publish('world', 'zone.update', $zone);

        return ['ok' => true, 'zone' => $zone];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handleCharacterTermination(string $event, array $payload): array
    {
        $characterId = (string) ($payload['character_id'] ?? '');
        if ($characterId === '') {
            throw new HttpException(400, 'MISSING_CHARACTER_ID', 'character_id is required.');
        }

        $mode = $event === 'character.died' ? 'dead' : 'retired';
        $res = $this->accounts->retireOrKillCharacter($characterId, $mode);
        $this->wsHub->publish('character:' . $characterId, $event, $res);

        return $res;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function handleRaidEvent(string $event, array $payload): array
    {
        $zoneId = isset($payload['zone_id']) ? (string) $payload['zone_id'] : null;
        $summary = (string) ($payload['summary'] ?? "Raid event: {$event}");
        $eventId = $this->world->recordWorldEvent($zoneId, $event, $summary, $payload);

        if ($zoneId !== null) {
            $this->wsHub->publish('zone:' . $zoneId, $event, $payload);
        }
        $this->wsHub->publish('world', $event, $payload);

        return ['ok' => true, 'event_id' => $eventId, 'event' => $event];
    }
}
