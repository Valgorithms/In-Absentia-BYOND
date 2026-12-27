<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Domain;

use InvalidArgumentException;

final class EffortCalculator
{
    public static function calculateEfficiency(float $relevantStat, float $referenceValue): float
    {
        if ($referenceValue <= 0.0) {
            throw new InvalidArgumentException('referenceValue must be > 0');
        }
        if ($relevantStat < 0.0) {
            throw new InvalidArgumentException('relevantStat must be non-negative');
        }

        return $relevantStat / $referenceValue;
    }

    public static function generateEffort(float $staminaDrained, float $efficiency): float
    {
        if ($staminaDrained < 0.0 || $efficiency < 0.0) {
            throw new InvalidArgumentException('Values must be non-negative');
        }

        return $staminaDrained * $efficiency;
    }

    /**
     * Cosmetic ETA in seconds given remaining effort, aggregate drain rate, and weighted efficiency.
     */
    public static function estimateEtaSeconds(
        float $effortRequired,
        float $effortInvested,
        float $drainRatePerSecond,
        float $efficiency = 1.0,
    ): ?int {
        $remaining = max(0.0, $effortRequired - $effortInvested);
        if ($remaining <= 0.0) {
            return 0;
        }
        $rate = $drainRatePerSecond * $efficiency;
        if ($rate <= 0.0) {
            return null;
        }

        return (int) ceil($remaining / $rate);
    }
}
