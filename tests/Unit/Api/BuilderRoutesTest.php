<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Plugin\Api\ApiRouteCollector;
use Grav\Plugin\FlexObjects\Api\BuilderController;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjectsPlugin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RocketTheme\Toolbox\Event\Event;
use function FastRoute\simpleDispatcher;

/**
 * The builder routes register next to the plugin's other routes without FastRoute refusing them, and win over the
 * object routes they look like.
 */
class BuilderRoutesTest extends TestCase
{
    protected function tearDown(): void
    {
        Grav::resetInstance();
    }

    #[Test]
    public function builder_routes_dispatch_to_the_builder_controller(): void
    {
        $plugin = new FlexObjectsPlugin('flex-objects', $this->createMock(Grav::class), new Config([]));
        $dispatcher = simpleDispatcher(static function (RouteCollector $r) use ($plugin): void {
            $plugin->onApiRegisterRoutes(new Event(['routes' => new ApiRouteCollector($r)]));
        });

        $expect = [
            ['GET', '/flex-objects/builder/palette', BuilderController::class, 'palette', []],
            ['POST', '/flex-objects/builder/preview', BuilderController::class, 'preview', []],
            ['POST', '/flex-objects/builder', BuilderController::class, 'create', []],
            ['GET', '/flex-objects/books/builder', BuilderController::class, 'show', ['type' => 'books']],
            ['PUT', '/flex-objects/books/builder', BuilderController::class, 'save', ['type' => 'books']],
            // The object routes still answer for everything else.
            ['GET', '/flex-objects/books/hobbit', FlexApiController::class, 'show', ['type' => 'books', 'key' => 'hobbit']],
            ['POST', '/flex-objects/books', FlexApiController::class, 'create', ['type' => 'books']],
            ['GET', '/flex-objects/books/metadata', FlexApiController::class, 'metadata', ['type' => 'books']],
        ];
        foreach ($expect as [$method, $path, $class, $action, $params]) {
            $route = $dispatcher->dispatch($method, $path);
            self::assertSame(Dispatcher::FOUND, $route[0], "{$method} {$path}");
            self::assertSame([$class, $action], $route[1], "{$method} {$path}");
            self::assertSame($params, $route[2], "{$method} {$path}");
        }
    }
}
