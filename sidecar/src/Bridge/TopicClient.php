<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Bridge;

use InAbsentia\Sidecar\Database\Uuid;
use InAbsentia\Sidecar\Security\HttpException;

final class TopicClient
{
    private int $consecutiveAuthFailures = 0;
    private int $consecutiveTransportFailures = 0;
    private ?float $circuitOpenUntil = null;

    /**
     * Circuit breaker defaults: trips after 3 consecutive auth failures (BEFORE BYOND's 5-failure 10-minute lockout)
     * or 5 consecutive transport failures.
     */
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $agentName,
        private readonly string $agentToken,
        private readonly TopicTransportInterface $transport = new TcpTopicTransport(),
        private readonly float $timeoutSeconds = 3.0,
        private readonly int $maxAuthFailuresBeforeTrip = 3,
        private readonly int $maxTransportFailuresBeforeTrip = 5,
        private readonly float $circuitCooldownSeconds = 60.0,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function callAction(string $action, array $args = [], ?string $actor = null, ?string $requestId = null): array
    {
        $now = microtime(true);
        if ($this->circuitOpenUntil !== null && $now < $this->circuitOpenUntil) {
            throw new TopicException(
                'circuit_breaker_open',
                'BYOND Topic circuit breaker is open to prevent agent_control lockout.',
                503
            );
        }

        $reqId = $requestId ?? Uuid::v4();
        $params = [
            'agent_control' => '1',
            'agent' => $this->agentName,
            'token' => $this->agentToken,
            'action' => $action,
            'args' => json_encode($args === [] ? new \stdClass() : $args, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'request_id' => $reqId,
            'swift' => '1',
        ];
        if ($actor !== null && $actor !== '') {
            $params['actor'] = substr($actor, 0, 40);
        }

        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $packet = TopicCodec::encodeRequest($query);

        try {
            $rawReply = $this->transport->sendPacket($this->host, $this->port, $packet, $this->timeoutSeconds);
        } catch (TopicException $e) {
            $this->recordTransportFailure($now);
            throw $e;
        } catch (\Throwable $e) {
            $this->recordTransportFailure($now);
            throw new TopicException('byond_transport_error', $e->getMessage(), 502);
        }

        $decodedReply = TopicCodec::decodeReply($rawReply);
        if ($decodedReply['type'] !== 'string' || !is_string($decodedReply['value'])) {
            $this->recordTransportFailure($now);
            throw new TopicException('byond_invalid_reply', 'BYOND Topic returned non-string response.', 502);
        }

        // Trim trailing swift=1 space padding
        $jsonText = trim($decodedReply['value']);
        try {
            $data = json_decode($jsonText, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->recordTransportFailure($now);
            throw new TopicException('byond_invalid_json', 'BYOND Topic returned invalid JSON: ' . $e->getMessage(), 502);
        }

        if (!is_array($data)) {
            $this->recordTransportFailure($now);
            throw new TopicException('byond_invalid_json', 'BYOND Topic JSON payload must be an object.', 502);
        }

        $this->consecutiveTransportFailures = 0;

        $ok = $data['ok'] ?? false;
        if ($ok !== true && $ok !== 1) {
            $errCode = (string) ($data['error'] ?? 'byond_error');
            $detail = (string) ($data['detail'] ?? 'BYOND rejected action.');

            if ($errCode === 'unauthorized' || $errCode === 'locked_out' || $errCode === 'address_not_allowed') {
                $this->recordAuthFailure($now);
                throw new TopicException($errCode, $detail, 502);
            }

            $status = match ($errCode) {
                'MISSING_KNOWLEDGE', 'STAT_REQUIREMENT_NOT_MET', 'MATERIALS_UNAVAILABLE',
                'WORKSTATION_OCCUPIED', 'INFRASTRUCTURE_BROKEN', 'COMMITMENT_CONFLICT',
                'PAUSE_CAP_REACHED', 'INVALID_STATE', 'invalid_args' => 422,
                'not_found', 'CHARACTER_NOT_FOUND', 'CONTRACT_NOT_FOUND', 'ZONE_NOT_FOUND' => 404,
                'forbidden', 'NOT_OWNER' => 403,
                'rate_limited' => 429,
                default => 400,
            };

            throw new HttpException($status, $errCode, $detail);
        }

        $this->consecutiveAuthFailures = 0;
        $this->circuitOpenUntil = null;

        return is_array($data['result'] ?? null) ? $data['result'] : ['value' => $data['result'] ?? null];
    }

    public function isCircuitOpen(?float $now = null): bool
    {
        $now ??= microtime(true);

        return $this->circuitOpenUntil !== null && $now < $this->circuitOpenUntil;
    }

    public function resetCircuit(): void
    {
        $this->consecutiveAuthFailures = 0;
        $this->consecutiveTransportFailures = 0;
        $this->circuitOpenUntil = null;
    }

    public function status(?string $actor = null): array
    {
        return $this->callAction('ia_status', [], $actor);
    }

    public function characterSnapshot(string $characterId, ?string $actor = null): array
    {
        return $this->callAction('ia_character_snapshot', ['character_id' => $characterId], $actor);
    }

    /** @param array<string, mixed> $payload */
    public function characterSpawn(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_character_spawn', $payload, $actor);
    }

    public function characterRetire(string $characterId, string $reason = 'voluntary', ?string $actor = null): array
    {
        return $this->callAction('ia_character_retire', [
            'character_id' => $characterId,
            'reason' => $reason,
        ], $actor);
    }

    /** @param array<string, mixed> $payload */
    public function contractCreate(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_contract_create', $payload, $actor);
    }

    public function contractGet(string $contractId, ?string $actor = null): array
    {
        return $this->callAction('ia_contract_get', ['contract_id' => $contractId], $actor);
    }

    public function contractPause(string $contractId, string $characterId, ?string $actor = null): array
    {
        return $this->callAction('ia_contract_pause', [
            'contract_id' => $contractId,
            'character_id' => $characterId,
        ], $actor);
    }

    public function contractResume(string $contractId, string $characterId, ?string $actor = null): array
    {
        return $this->callAction('ia_contract_resume', [
            'contract_id' => $contractId,
            'character_id' => $characterId,
        ], $actor);
    }

    public function contractCancel(string $contractId, string $characterId, ?string $actor = null): array
    {
        return $this->callAction('ia_contract_cancel', [
            'contract_id' => $contractId,
            'character_id' => $characterId,
        ], $actor);
    }

    public function contractContribute(string $contractId, string $characterId, ?string $actor = null): array
    {
        return $this->callAction('ia_contract_contribute', [
            'contract_id' => $contractId,
            'character_id' => $characterId,
        ], $actor);
    }

    public function contractWithdraw(string $contractId, string $characterId, ?string $actor = null): array
    {
        return $this->callAction('ia_contract_withdraw', [
            'contract_id' => $contractId,
            'character_id' => $characterId,
        ], $actor);
    }

    public function contractApprove(string $contractId, string $characterId, string $targetCharacterId, ?string $actor = null): array
    {
        return $this->callAction('ia_contract_approve', [
            'contract_id' => $contractId,
            'character_id' => $characterId,
            'target_character_id' => $targetCharacterId,
        ], $actor);
    }

    public function contractInvite(string $contractId, string $characterId, string $targetCharacterId, ?string $actor = null): array
    {
        return $this->callAction('ia_contract_invite', [
            'contract_id' => $contractId,
            'character_id' => $characterId,
            'target_character_id' => $targetCharacterId,
        ], $actor);
    }

    /** @param array<string, mixed> $parameters */
    public function researchTrial(string $contractId, string $characterId, array $parameters, ?string $actor = null): array
    {
        return $this->callAction('ia_research_trial', [
            'contract_id' => $contractId,
            'character_id' => $characterId,
            'parameters' => $parameters,
        ], $actor);
    }

    public function zoneSnapshot(string $zoneId, ?string $actor = null): array
    {
        return $this->callAction('ia_zone_snapshot', ['zone_id' => $zoneId], $actor);
    }

    /** @param array<string, mixed> $payload */
    public function governanceApply(string $zoneId, string $policyType, array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_governance_apply', [
            'zone_id' => $zoneId,
            'policy_type' => $policyType,
            'payload' => $payload,
        ], $actor);
    }

    public function raidStatus(string $zoneId = 'ironhaven', ?string $actor = null): array
    {
        return $this->callAction('ia_raid_status', ['zone_id' => $zoneId], $actor);
    }

    public function raidTrigger(
        string $zoneId = 'ironhaven',
        ?float $threatOverride = null,
        ?string $actor = null,
        ?string $archetype = null,
        bool $resolveImmediately = false,
    ): array {
        $args = ['zone_id' => $zoneId];
        if ($threatOverride !== null) {
            $args['intensity'] = $threatOverride;
            $args['threat_override'] = $threatOverride;
        }
        if ($archetype !== null && $archetype !== '') {
            $args['archetype'] = $archetype;
        }
        if ($resolveImmediately) {
            $args['resolve_immediately'] = true;
        }

        return $this->callAction('ia_raid_trigger', $args, $actor);
    }

    /** @param array<string, mixed> $payload */
    public function artificeRune(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_artifice_rune', $payload, $actor);
    }

    /** @param array<string, mixed> $payload */
    public function teachKnowledge(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_teach_knowledge', $payload, $actor);
    }

    public function consumeItem(string $characterId, string $consumableId, int $quantity = 1, ?string $actor = null): array
    {
        return $this->callAction('ia_consume_item', [
            'character_id' => $characterId,
            'consumable_id' => $consumableId,
            'quantity' => max(1, $quantity),
        ], $actor);
    }

    /** @param array<string, mixed> $payload */
    public function reclaimTerritory(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_reclaim_territory', $payload, $actor);
    }

    public function regionTransfer(string $characterId, string $targetRegion, ?string $actor = null): array
    {
        return $this->callAction('ia_region_transfer', [
            'character_id' => $characterId,
            'target_region' => $targetRegion,
        ], $actor);
    }

    public function worldSave(string $reason = 'gateway_request', ?string $path = null, ?string $actor = null): array
    {
        $args = ['reason' => $reason];
        if ($path !== null && $path !== '') {
            $args['path'] = $path;
        }

        return $this->callAction('ia_world_save', $args, $actor);
    }

    /** @param array<string, mixed> $payload */
    public function marketDeliver(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_market_deliver', $payload, $actor);
    }

    /** @param array<string, mixed> $payload */
    public function standingOrdersSet(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_standing_orders_set', $payload, $actor);
    }

    /** @param array<string, mixed> $payload */
    public function equipItem(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_equip_item', $payload, $actor);
    }

    /** @param array<string, mixed> $payload */
    public function armoryDonate(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_armory_donate', $payload, $actor);
    }

    /** @param array<string, mixed> $payload */
    public function ruinExcavate(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_ruin_excavate', $payload, $actor);
    }

    public function anomalyScan(string $zoneId = 'ironhaven', ?string $characterId = null, ?string $actor = null): array
    {
        $args = ['zone_id' => $zoneId];
        if ($characterId !== null && $characterId !== '') {
            $args['character_id'] = $characterId;
        }

        return $this->callAction('ia_anomaly_scan', $args, $actor);
    }

    /** @param array<string, mixed> $payload */
    public function transmogrify(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_transmogrify', $payload, $actor);
    }

    /** @param array<string, mixed> $payload */
    public function greatWorkContribute(array $payload, ?string $actor = null): array
    {
        return $this->callAction('ia_great_work_contribute', $payload, $actor);
    }

    public function frontierRingGenerate(int $ringNumber, ?string $characterId = null, ?string $actor = null): array
    {
        $args = ['ring_number' => $ringNumber];
        if ($characterId !== null && $characterId !== '') {
            $args['character_id'] = $characterId;
        }

        return $this->callAction('ia_frontier_ring_generate', $args, $actor);
    }

    /** @param list<array<string, mixed>> $offices */
    public function officeBuffsSync(string $zoneId, array $offices, ?string $actor = null): array
    {
        return $this->callAction('ia_office_buffs_sync', [
            'zone_id' => $zoneId,
            'offices' => $offices,
        ], $actor);
    }

    public function chronicleQuery(int $limit = 50, ?string $eventType = null, ?string $actor = null): array
    {
        $args = ['limit' => $limit];
        if ($eventType !== null && $eventType !== '') {
            $args['event_type'] = $eventType;
        }

        return $this->callAction('ia_chronicle_query', $args, $actor);
    }

    private function recordAuthFailure(float $now): void
    {
        $this->consecutiveAuthFailures++;
        if ($this->consecutiveAuthFailures >= $this->maxAuthFailuresBeforeTrip) {
            $this->circuitOpenUntil = $now + $this->circuitCooldownSeconds;
        }
    }

    private function recordTransportFailure(float $now): void
    {
        $this->consecutiveTransportFailures++;
        if ($this->consecutiveTransportFailures >= $this->maxTransportFailuresBeforeTrip) {
            $this->circuitOpenUntil = $now + $this->circuitCooldownSeconds;
        }
    }
}
