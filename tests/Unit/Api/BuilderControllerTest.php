<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Tests\Unit\Api;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Plugin\Api\Exceptions\ForbiddenException;
use Grav\Plugin\FlexObjects\Api\BuilderController;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Builder\BlueprintBuilder;
use Grav\Plugin\FlexObjects\Builder\BuilderSite;
use Grav\Plugin\FlexObjects\Flex;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The builder routes: super admins only, with the plugin-config save permission and the API key scope cap, and
 * refusals as problem+json with a `code`.
 */
#[CoversClass(BuilderController::class)]
class BuilderControllerTest extends TestCase
{
    private bool $super = false;
    /** @var list<string> */
    private array $granted = [];
    private string $root;
    private BuilderController&MockObject $controller;
    private BuilderSite&MockObject $site;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flex-builder-api-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/plugin', 0775, true);
        file_put_contents($this->root . '/plugin/contacts.yaml', "title: Contacts\n");

        $this->site = $this->createMock(BuilderSite::class);
        $this->site->method('relationTargets')->willReturn([['type' => 'authors', 'title' => 'Authors']]);
        $this->site->method('storages')->willReturn(['files']);
        $this->site->method('userBlueprintFolder')->willReturn($this->root . '/user');
        $this->site->method('blueprintFor')->willReturnCallback(fn (string $type) => $type === 'contacts'
            ? ['url' => 'blueprints://flex-objects/contacts.yaml', 'path' => $this->root . '/plugin/contacts.yaml', 'enabled' => true, 'managed' => true]
            : null);

        $this->controller = $this->getMockBuilder(BuilderController::class)
            ->setConstructorArgs([$this->createMock(Grav::class), new Config([])])
            ->onlyMethods(['isSuperAdmin', 'hasPermission', 'builder'])
            ->getMock();
        $this->controller->method('isSuperAdmin')->willReturnCallback(fn () => $this->super);
        $this->controller->method('hasPermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true));
        $this->controller->method('builder')->willReturnCallback(fn () => new BlueprintBuilder($this->site));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        Grav::resetInstance();
    }

    #[Test]
    public function only_super_admins_may_use_the_builder(): void
    {
        $this->granted = ['api.access', 'api.config.write'];

        foreach (['palette', 'show', 'preview', 'save', 'create'] as $action) {
            try {
                $this->controller->{$action}($this->request(['type' => 'contacts', 'model' => ['type' => 'contacts']]));
                self::fail("{$action} let a non-super admin in.");
            } catch (ForbiddenException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        self::assertFalse($this->controller->mayUseBuilder($this->request([])));

        $this->super = true;
        self::assertSame(200, $this->controller->palette($this->request([]))->getStatusCode());
        self::assertTrue($this->controller->mayUseBuilder($this->request([])));
    }

    #[Test]
    public function api_keys_are_capped_as_for_the_plugin_config(): void
    {
        $this->super = true;

        foreach ([[['admin.super'], false], [['api.config.write'], false], [['api.config'], false], [['admin.super', 'api.config.write'], true], [['*'], true], [null, true]] as [$scopes, $allowed]) {
            self::assertSame($allowed, $this->controller->mayUseBuilder($this->request([], $scopes)), json_encode($scopes) ?: '');
        }

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('API key is not authorized for: api.config.write');
        $this->controller->palette($this->request([], ['admin.super']));
    }

    #[Test]
    public function the_palette_sends_empty_settings_as_json_objects(): void
    {
        $this->super = true;

        $response = $this->controller->palette($this->request([]));
        $body = $this->json($response);

        self::assertStringContainsString('"fields":[],"extra":{}', (string) $response->getBody());
        self::assertSame([['type' => 'authors', 'title' => 'Authors']], $body['data']['directories']);
    }

    #[Test]
    public function refusals_are_problem_json_with_a_code(): void
    {
        $this->super = true;

        $response = $this->controller->show($this->request([], null, 'contacts'));
        self::assertSame(200, $response->getStatusCode());
        $data = $this->json($response)['data'];
        self::assertFalse($data['editable']);
        self::assertSame('not_user_blueprint', $data['reason']);

        $response = $this->controller->save($this->request(['model' => ['fields' => []], 'hash' => 'x'], null, 'contacts'));
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $body = $this->json($response);
        self::assertSame('flex_builder_locked', $body['code']);
        self::assertSame('not_user_blueprint', $body['reason']);

        $response = $this->controller->show($this->request([], null, 'ghost'));
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('flex_builder_not_found', $this->json($response)['code']);

        $response = $this->controller->preview($this->request(['type' => 'contacts']));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('flex_builder_invalid', $this->json($response)['code']);

        $response = $this->controller->create($this->request(['model' => ['type' => 'Bad Type'], 'enable' => true]));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('type', $this->json($response)['doctor'][0]['code']);
    }

    #[Test]
    public function the_directory_list_offers_the_builder_to_whoever_may_use_it(): void
    {
        $flex = $this->createMock(Flex::class);
        $flex->method('getDirectories')->willReturn([]);
        $flex->method('getBlueprints')->willReturn([]);
        $grav = $this->createMock(Grav::class);
        $grav->method('offsetGet')->willReturnCallback(static fn ($key) => $key === 'flex_objects' ? $flex : null);

        $controller = $this->getMockBuilder(FlexApiController::class)
            ->setConstructorArgs([$grav, new Config([])])
            ->onlyMethods(['isSuperAdmin', 'hasPermission', 'primeAdminLanguages'])
            ->getMock();
        $controller->method('isSuperAdmin')->willReturnCallback(fn () => $this->super);
        $controller->method('hasPermission')->willReturnCallback(fn ($user, string $permission) => in_array($permission, $this->granted, true));

        $this->granted = ['api.access', 'api.config.write'];
        self::assertSame(['relations', 'trash', 'database'], $this->json($controller->directories($this->request([])))['meta']['features']);

        $this->super = true;
        self::assertSame(['relations', 'trash', 'builder', 'database'], $this->json($controller->directories($this->request([])))['meta']['features']);
        self::assertSame(['relations', 'trash', 'database'], $this->json($controller->directories($this->request([], ['api.access', 'admin.super'])))['meta']['features']);
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string>|null $scopes
     */
    private function request(array $body, ?array $scopes = null, string $type = 'contacts'): ServerRequestInterface
    {
        $user = $this->createMock(UserInterface::class);
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getAttribute')->willReturnCallback(static fn (string $name, $default = null) => match ($name) {
            'route_params' => ['type' => $type],
            'json_body' => $body,
            'api_user' => $user,
            'api_key_scopes' => $scopes,
            default => $default,
        });
        $request->method('getQueryParams')->willReturn([]);

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }
}
