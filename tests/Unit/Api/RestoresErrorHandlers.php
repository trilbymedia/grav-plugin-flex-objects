<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * A controller call can create Grav's Debugger, whose constructor installs Grav's deprecation
 * handler. That is right on a site, but PHPUnit (failOnRisky) reports it as an error handler the
 * test left behind, so tests that call the controller put the handler stack back afterwards.
 */
trait RestoresErrorHandlers
{
    /** @var callable|null */
    private $errorHandlerBefore = null;

    #[Before]
    protected function rememberErrorHandler(): void
    {
        $this->errorHandlerBefore = set_error_handler(null);
        restore_error_handler();
    }

    #[After]
    protected function restoreErrorHandlers(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $current = set_error_handler(null);
            restore_error_handler();
            if ($current === $this->errorHandlerBefore) {
                return;
            }
            restore_error_handler();
        }
    }
}
