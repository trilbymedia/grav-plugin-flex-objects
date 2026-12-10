<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Migration;

use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Migration\MigrationState;
use Grav\Plugin\FlexObjects\Tests\Unit\Api\RelationFixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Api/RelationFixture.php';

/**
 * While `migrate-storage` holds the lock of a type, every generic write route of that type answers 503 `flex_storage_migrating` with `Retry-After: 60`; other types and reads are not affected.
 */
#[CoversClass(FlexApiController::class)]
class FrozenApiWriteTest extends TestCase
{
    use RelationFixture;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flex-frozen-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0775, true);
        MigrationState::useDirectory($this->root . '/migrate');

        $this->buildSite();
        $this->boot();
    }

    protected function tearDown(): void
    {
        MigrationState::useDirectory(null);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, array<string, mixed>}>
     */
    public static function writes(): iterable
    {
        yield 'create' => ['create', ['type' => 'authors'], ['name' => 'x']];
        yield 'update' => ['update', ['type' => 'authors', 'key' => 'tolkien'], ['name' => 'x']];
        yield 'delete' => ['delete', ['type' => 'authors', 'key' => 'tolkien'], []];
        yield 'batch' => ['batch', ['type' => 'authors'], ['action' => 'delete', 'keys' => ['tolkien']]];
        yield 'references' => ['references', ['type' => 'authors', 'key' => 'tolkien'], []];
        yield 'media upload' => ['mediaUpload', ['type' => 'authors', 'key' => 'tolkien'], []];
        yield 'media delete' => ['mediaDelete', ['type' => 'authors', 'key' => 'tolkien', 'filename' => 'photo.jpg'], []];
    }

    /**
     * @param array<string, string> $route
     * @param array<string, mixed> $body
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('writes')]
    public function a_frozen_type_answers_503_to_writes(string $method, array $route, array $body): void
    {
        MigrationState::forType('authors')->acquire('database');

        try {
            $this->call($method, $route, [], $body ?: null);
            self::fail('A write to a frozen type must be refused');
        } catch (ApiException $e) {
            self::assertSame(503, $e->getStatusCode());
            self::assertSame('flex_storage_migrating', $e->getErrorCode());
            self::assertSame('60', $e->getHeaders()['Retry-After']);
            self::assertStringContainsString('being moved to another storage', $e->getMessage());
        }
        self::assertSame([], $this->writes);
    }

    #[Test]
    public function other_types_and_reads_are_not_affected(): void
    {
        MigrationState::forType('authors')->acquire('database');

        [$status] = $this->call('index', ['type' => 'authors']);
        self::assertSame(200, $status, 'Reads of the frozen type work');

        [$status] = $this->call('delete', ['type' => 'genres', 'key' => 'fantasy']);
        self::assertNotSame(503, $status, 'A type that is not being moved can be written to');
    }

    #[Test]
    public function the_type_is_writable_again_once_the_lock_is_gone(): void
    {
        $state = MigrationState::forType('authors');
        $state->acquire('database');
        $state->release();

        [$status] = $this->call('delete', ['type' => 'genres', 'key' => 'fantasy']);
        self::assertNotSame(503, $status);
    }
}
