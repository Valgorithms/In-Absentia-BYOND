<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Bridge;

use RuntimeException;

final class TopicException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 502,
    ) {
        parent::__construct($message);
    }
}
