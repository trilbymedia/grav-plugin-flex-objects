<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Builder;

use RuntimeException;

/**
 * A refused builder request: an HTTP status, a stable `code` clients match on, and extra body fields
 * (`reason`, `doctor`, `warnings`, `hash`...).
 */
final class BuilderException extends RuntimeException
{
    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        private readonly int $status,
        private readonly string $errorCode,
        string $message,
        private readonly array $extra = [],
    ) {
        parent::__construct($message, $status);
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtra(): array
    {
        return $this->extra;
    }
}
