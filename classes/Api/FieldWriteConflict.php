<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

/**
 * A write changes a list whose entries hold values the caller is not sent, in a way that leaves no telling which
 * stored entry each sent entry is ({@see FieldAccess::writable()}).
 */
final class FieldWriteConflict extends \RuntimeException
{
    public function __construct(public readonly string $field)
    {
        parent::__construct(sprintf(
            'The entries of `%s` hold values that are not sent to you (passwords, or fields you can not see), so in one save its entries can either be edited in place, or be added, removed and moved, not both.',
            $field
        ));
    }
}
