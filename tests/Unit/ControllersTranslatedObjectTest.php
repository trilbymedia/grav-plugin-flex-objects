<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Framework\Flex\FlexObject;
use Grav\Plugin\FlexObjects\Controllers\MediaController;
use Grav\Plugin\FlexObjects\Controllers\ObjectController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionProperty;

/**
 * On a frontend request in a language other than the source, a translatable directory loads translated objects. A
 * translated object saves its own language's values only and can't be deleted, so the frontend tasks that delete an
 * object or change its media (shared across languages) work on the base object.
 */
class ControllersTranslatedObjectTest extends TestCase
{
    #[Test]
    public function delete_removes_the_base_object(): void
    {
        $base = $this->createMock(FlexObject::class);
        $base->method('isAuthorized')->willReturn(true);
        $base->expects(self::once())->method('delete');

        $translated = $this->createMock(FlexObject::class);
        $translated->method('isAuthorized')->willReturn(true);
        $translated->method('getTranslationBase')->willReturn($base);
        $translated->expects(self::never())->method('delete');

        $controller = new ObjectController();
        (new ReflectionProperty($controller, 'object'))->setValue($controller, $translated);
        (new ReflectionProperty($controller, 'type'))->setValue($controller, 'books');
        (new ReflectionProperty($controller, 'key'))->setValue($controller, 'hobbit');
        (new ReflectionProperty($controller, 'grav'))->setValue($controller, $this->createMock(\Grav\Common\Grav::class));

        try {
            $controller->taskDelete($this->createMock(ServerRequestInterface::class));
        } catch (\Throwable $e) {
            // The test has no session or route, so it stops after the delete.
            self::assertStringNotContainsString('translated', $e->getMessage());
        }
    }

    #[Test]
    public function media_tasks_work_on_the_base_object(): void
    {
        $base = $this->createMock(FlexObject::class);
        $translated = $this->createMock(FlexObject::class);
        $translated->method('getTranslationBase')->willReturn($base);

        $controller = new MediaController();
        (new ReflectionProperty($controller, 'object'))->setValue($controller, $translated);

        self::assertSame($base, $controller->getObject());
    }
}
