<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Domain;

use InvalidArgumentException;

final class WorkUnit
{
    public static function fromActiveSeconds(int $seconds): float
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('seconds must be non-negative');
        }

        return round($seconds / 60.0, 6);
    }

    /**
     * Splits gross WU into net citizen reward and civic treasury tax.
     *
     * @return array{gross: float, tax: float, net: float}
     */
    public static function splitTax(float $grossWu, float $taxRate): array
    {
        if ($grossWu < 0.0) {
            throw new InvalidArgumentException('grossWu must be non-negative');
        }
        if ($taxRate < 0.0 || $taxRate > 0.25) {
            throw new InvalidArgumentException('taxRate must be between 0.0 and 0.25');
        }

        $tax = round($grossWu * $taxRate, 6);
        $net = round($grossWu - $tax, 6);

        return [
            'gross' => round($grossWu, 6),
            'tax' => $tax,
            'net' => $net,
        ];
    }
}
