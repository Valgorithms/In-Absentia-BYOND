<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Bridge;

interface TopicTransportInterface
{
    /**
     * Send an encoded BYOND world/Topic packet and return the raw reply packet bytes.
     */
    public function sendPacket(string $host, int $port, string $encodedPacket, float $timeoutSeconds): string;
}
