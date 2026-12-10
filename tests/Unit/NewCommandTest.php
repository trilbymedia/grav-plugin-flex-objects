<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit;

use Grav\Common\Yaml;
use Grav\Plugin\Console\NewCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once __DIR__ . '/../../cli/NewCommand.php';

/**
 * The blueprint `bin/plugin flex-objects new` writes.
 */
#[CoversClass(NewCommand::class)]
class NewCommandTest extends TestCase
{
    #[Test]
    public function a_new_blueprint_starts_with_the_trash_on_for_every_storage(): void
    {
        $method = new ReflectionMethod(NewCommand::class, 'blueprint');
        foreach (['json', 'yaml', 'folder'] as $storage) {
            $blueprint = Yaml::parse($method->invoke(new NewCommand(), 'notes', 'Notes', $storage));

            self::assertTrue($blueprint['trash'], $storage);
            self::assertSame('flex-objects', $blueprint['type']);
            self::assertArrayHasKey('name', $blueprint['form']['fields']);
        }
    }
}
