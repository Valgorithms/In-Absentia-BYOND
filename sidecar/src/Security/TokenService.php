<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Security;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

final class TokenService
{
    public const MIN_SECRET_LENGTH = 32;

    public function __construct(
        private readonly string $secret,
        private readonly string $algo = 'HS256',
    ) {
        if (strlen($this->secret) < self::MIN_SECRET_LENGTH) {
            throw new \InvalidArgumentException('JWT secret must be at least 32 characters.');
        }
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function createToken(array $claims, int $ttlSeconds = 3600): string
    {
        $now = time();
        $payload = array_merge($claims, [
            'iat' => $now,
            'exp' => $now + $ttlSeconds,
        ]);

        return JWT::encode($payload, $this->secret, $this->algo);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function verifyToken(string $token): ?array
    {
        if (trim($token) === '') {
            return null;
        }
        try {
            $decoded = JWT::decode($token, new Key($this->secret, $this->algo));
            $arr = json_decode(json_encode($decoded, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

            return is_array($arr) ? $arr : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
