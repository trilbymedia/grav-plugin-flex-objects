<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Builder;

use Grav\Common\Grav;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\FlexObjects\Builder\BuilderSite;
use Grav\Plugin\FlexObjects\Flex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The builder's relation targets carry each collection's title in the admin language, not the site language.
 */
#[CoversClass(BuilderSite::class)]
class BuilderSiteRelationTargetsTest extends TestCase
{
    #[Test]
    public function titles_follow_the_admin_language_chain(): void
    {
        $directory = function (string $type, string $title, string $french): FlexDirectory {
            $mock = $this->createMock(FlexDirectory::class);
            $mock->method('getFlexType')->willReturn($type);
            $mock->method('isEnabled')->willReturn(true);
            $mock->method('getTitle')->willReturn($title);
            $mock->method('getTranslatedTitle')->willReturnCallback(static fn (?array $languages = null) => ($languages[0] ?? null) === 'fr' ? $french : $title);

            return $mock;
        };
        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectories')->willReturn([$directory('books', 'Books', 'Livres'), $directory('authors', 'Authors', 'Auteurs')]);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(static fn ($key) => $key === 'flex_objects' ? $flex : null);
        $grav->method('offsetExists')->willReturnCallback(static fn ($key) => $key === 'flex_objects');

        self::assertSame(
            [['type' => 'authors', 'title' => 'Auteurs'], ['type' => 'books', 'title' => 'Livres']],
            (new BuilderSite($grav, ['fr', 'en']))->relationTargets()
        );
        self::assertSame(
            [['type' => 'authors', 'title' => 'Authors'], ['type' => 'books', 'title' => 'Books']],
            (new BuilderSite($grav))->relationTargets(),
            'without an admin language: the site language, as before'
        );
    }
}
