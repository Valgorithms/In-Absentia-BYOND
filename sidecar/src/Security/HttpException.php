<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Security;

use RuntimeException;

final class HttpException extends RuntimeException
{
    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly string $errorCode,
        string $detail,
        public readonly array $extra = [],
    ) {
        parent::__construct($detail);
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return array_merge(
            [
                'error' => $this->errorCode,
                'detail' => $this->getMessage(),
            ],
            $this->extra
        );
    }
}
