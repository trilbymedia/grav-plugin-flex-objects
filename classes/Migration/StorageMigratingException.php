<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Migration;

use RuntimeException;

/**
 * Thrown by a save or delete of an object whose directory is being moved to another storage. The API answers 503 `flex_storage_migrating` instead (see {@see MigrationState::assertWritable()}).
 */
final class StorageMigratingException extends RuntimeException
{
    public const CODE = 'flex_storage_migrating';
    public const RETRY_AFTER = 60;

    /**
     * @param array<string, mixed> $lock what the lock file says
     */
    public function __construct(string $type, private readonly array $lock = [])
    {
        parent::__construct(sprintf('The "%s" collection is being moved to another storage, so it can\'t be changed right now. Try again in a minute.', $type), 503);
    }

    /**
     * @return array<string, mixed>
     */
    public function lock(): array
    {
        return $this->lock;
    }
}
