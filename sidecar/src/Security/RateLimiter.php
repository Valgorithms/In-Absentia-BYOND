<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Security;

final class RateLimiter
{
    /** @var array<string, list<float>> */
    private array $hits = [];

    public function __construct(
        private readonly int $maxRequests = 120,
        private readonly float $windowSeconds = 60.0,
    ) {
    }

    public function allow(string $bucketKey, ?float $now = null): bool
    {
        $now ??= microtime(true);
        $cutoff = $now - $this->windowSeconds;
        $timestamps = $this->hits[$bucketKey] ?? [];

        $kept = [];
        foreach ($timestamps as $ts) {
            if ($ts >= $cutoff) {
                $kept[] = $ts;
            }
        }

        if (count($kept) >= $this->maxRequests) {
            $this->hits[$bucketKey] = $kept;

            return false;
        }

        $kept[] = $now;
        $this->hits[$bucketKey] = $kept;

        return true;
    }
}
