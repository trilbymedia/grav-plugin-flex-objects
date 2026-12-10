<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Trash;

use RuntimeException;

/**
 * A trash action that can't go ahead: an HTTP status, a stable code and the details a client needs
 * (`conflicts`, `missing`, `types`, `restored`).
 */
final class TrashException extends RuntimeException
{
    public const NOT_FOUND = 'flex_trash_not_found';
    public const CONFLICT = 'flex_trash_conflict';
    public const DANGLING = 'flex_trash_dangling';
    public const FORBIDDEN = 'flex_trash_forbidden';
    public const UNAVAILABLE = 'flex_trash_unavailable';
    public const RESTORE_FAILED = 'flex_trash_restore_failed';

    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        private readonly int $status,
        private readonly string $errorCode,
        string $message,
        private readonly array $details = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public static function notFound(string $type, string $id): self
    {
        return new self(404, self::NOT_FOUND, "Trash entry '{$id}' not found in '{$type}'.");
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
    public function getDetails(): array
    {
        return $this->details;
    }
}
