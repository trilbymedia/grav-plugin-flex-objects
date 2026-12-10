<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Storage;

/**
 * A query {@see QueryCompiler} can't answer exactly; the message names the reason, and the field when one caused it.
 *
 * @internal
 */
final class Unanswerable extends \RuntimeException
{
}
