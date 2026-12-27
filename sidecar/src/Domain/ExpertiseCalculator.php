<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Domain;

final class ExpertiseCalculator
{
    /**
     * @param list<array{effort: float|int, expertise: float|int}> $contributors
     */
    public static function weightedExpertise(array $contributors): float
    {
        $totalEffort = 0.0;
        foreach ($contributors as $c) {
            $totalEffort += (float) ($c['effort'] ?? 0.0);
        }

        if ($totalEffort <= 0.0) {
            return 0.0;
        }

        $weighted = 0.0;
        foreach ($contributors as $c) {
            $effort = (float) ($c['effort'] ?? 0.0);
            $expertise = (float) ($c['expertise'] ?? 0.0);
            $weighted += ($effort / $totalEffort) * $expertise;
        }

        return $weighted;
    }

    /**
     * Estimate failure chance (0.0 .. 0.85) when weighted expertise is below recipe difficulty.
     */
    public static function estimateFailureChance(float $weightedExpertise, float $difficulty): float
    {
        if ($difficulty <= 0.0) {
            return 0.0;
        }
        $ratio = $weightedExpertise / $difficulty;
        if ($ratio >= 1.0) {
            return 0.0;
        }

        return round(min(0.85, max(0.0, (1.0 - $ratio) * 0.55)), 4);
    }

    /**
     * Diminishing expertise gain per tick.
     */
    public static function expertiseGain(float $effort, float $difficulty, float $currentExpertise): float
    {
        if ($effort <= 0.0 || $difficulty <= 0.0) {
            return 0.0;
        }
        $baseRate = 0.05 * ($difficulty / 15.0);
        $diminishing = 1.0 / (1.0 + max(0.0, $currentExpertise) / max(10.0, $difficulty));

        return round($effort * $baseRate * $diminishing, 6);
    }
}
