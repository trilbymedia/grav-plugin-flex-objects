<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Migration;

use RuntimeException;

/**
 * A migration that can't start: bad arguments, a lock held by another run, keys or rows the target can't take, a target that isn't empty. Nothing was written. The command exits with 2.
 */
final class MigrationRefused extends RuntimeException
{
    /**
     * @param list<string> $reasons one line each
     */
    public function __construct(private readonly array $reasons)
    {
        parent::__construct(implode("\n", $reasons));
    }

    /**
     * @return list<string>
     */
    public function reasons(): array
    {
        return $this->reasons;
    }
}
