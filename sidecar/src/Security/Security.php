<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Security;

final class Security
{
    public const MIN_SECRET_LENGTH = 32;

    public static function tokensEqual(string $provided, string $expected): bool
    {
        if ($provided === '' || $expected === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }

    public static function signHmac(string $payload, string $secret): string
    {
        return hash_hmac('sha256', $payload, $secret);
    }

    public static function verifyHmac(string $payload, string $signatureHeader, string $secret): bool
    {
        if ($signatureHeader === '' || $secret === '') {
            return false;
        }
        $normalized = str_starts_with($signatureHeader, 'sha256=')
            ? substr($signatureHeader, 7)
            : $signatureHeader;
        $expected = self::signHmac($payload, $secret);

        return hash_equals($expected, strtolower(trim($normalized)));
    }

    /**
     * @return array{raw: string, prefix: string, hash: string}
     */
    public static function generateApiKey(): array
    {
        $raw = 'ia_live_' . bin2hex(random_bytes(24));

        return [
            'raw' => $raw,
            'prefix' => substr($raw, 0, 14),
            'hash' => hash('sha256', $raw),
        ];
    }

    public static function hashApiKey(string $rawKey): string
    {
        return hash('sha256', $rawKey);
    }

    public static function normalizeByondCkey(string $raw): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $raw));
    }

    public static function isValidDiscordId(string $discordId): bool
    {
        return preg_match('/\A[0-9]{15,22}\z/', $discordId) === 1;
    }
}
