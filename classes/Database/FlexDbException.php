<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Database;

/**
 * A database storage problem with a message fit for the doctor and the CLI: it never carries credentials.
 */
class FlexDbException extends \RuntimeException
{
}
