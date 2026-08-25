<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class ManualSyncException extends RuntimeException
{
    /** @param array<string, mixed> $context */
    public function __construct(
        string $message,
        protected array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return $this->context;
    }
}
