<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Grav\Framework\Psr7\Response;
use Grav\Plugin\Api\Controllers\AbstractApiController;
use Grav\Plugin\Api\Controllers\TranslatesAdminLabels;
use Grav\Plugin\Api\Exceptions\ApiException;
use Grav\Plugin\Api\Response\ApiResponse;
use Grav\Plugin\FlexObjects\Builder\BlueprintBuilder;
use Grav\Plugin\FlexObjects\Builder\BuilderException;
use Grav\Plugin\FlexObjects\Builder\BuilderSite;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use function is_array;
use function is_string;

/**
 * The collection builder's API: read, preview, save and create flat, short-form blueprints in
 * `user/blueprints/flex-objects/`.
 *
 * Super admins only (`api.super`, with the API key scope cap: a scoped key needs `admin.super`), who must also hold
 * `api.config.write`, the permission the API plugin's plugin-config save asks for, since the builder can enable
 * collections and writes files Grav loads as configuration.
 *
 * Refusals are problem+json bodies with a stable `code` (`flex_builder_locked`, `flex_builder_changed`,
 * `flex_builder_invalid`, `flex_builder_exists`, `flex_builder_not_found`, `flex_builder_write`) and the fields
 * that go with it (`reason`, `hash`, `doctor`, `warnings`).
 */
class BuilderController extends AbstractApiController
{
    use TranslatesAdminLabels;

    /** The request the builder runs for: collection titles are given in its admin language. */
    private ?ServerRequestInterface $builderRequest = null;
    private const TITLES = [400 => 'Bad Request', 404 => 'Not Found', 409 => 'Conflict', 422 => 'Unprocessable Entity', 500 => 'Internal Server Error'];

    /**
     * Register the builder routes. Call before the `/flex-objects/{type}/{key}` routes: FastRoute matches the
     * variable routes in the order they were added.
     *
     * @param object $routes The API plugin's route collector.
     */
    public static function registerRoutes(object $routes): void
    {
        $controller = self::class;
        $routes->get('/flex-objects/builder/palette', [$controller, 'palette']);
        $routes->post('/flex-objects/builder/preview', [$controller, 'preview']);
        $routes->post('/flex-objects/builder', [$controller, 'create']);
        $routes->get('/flex-objects/{type}/builder', [$controller, 'show']);
        $routes->put('/flex-objects/{type}/builder', [$controller, 'save']);
    }

    /**
     * GET /flex-objects/builder/palette
     */
    public function palette(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireBuilder($request);

        return ApiResponse::create(self::forJson($this->builder()->palette()));
    }

    /**
     * GET /flex-objects/{type}/builder
     */
    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireBuilder($request);

        return $this->run(fn (): ResponseInterface => ApiResponse::create(self::forJson($this->builder()->load((string) $this->getRouteParam($request, 'type')))));
    }

    /**
     * POST /flex-objects/builder/preview, body `{ type, model, new? }`.
     */
    public function preview(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireBuilder($request);
        $body = $this->getRequestBody($request);
        $model = $body['model'] ?? null;
        $type = $body['type'] ?? (is_array($model) ? ($model['type'] ?? null) : null);
        if (!is_string($type) || $type === '' || !is_array($model)) {
            return $this->refused(new BuilderException(400, 'flex_builder_invalid', 'Send `type` and `model`.'));
        }

        return $this->run(fn (): ResponseInterface => ApiResponse::create(self::forJson($this->builder()->preview($type, $model, !empty($body['new'])))));
    }

    /**
     * PUT /flex-objects/{type}/builder, body `{ model, hash }`.
     */
    public function save(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireBuilder($request);
        $type = (string) $this->getRouteParam($request, 'type');
        $body = $this->getRequestBody($request);
        if (!is_array($body['model'] ?? null)) {
            return $this->refused(new BuilderException(400, 'flex_builder_invalid', 'Send `model` and `hash`.'));
        }

        return $this->run(fn (): ResponseInterface => ApiResponse::create(
            self::forJson($this->builder()->save($type, $body['model'], $body['hash'] ?? null)),
            200,
            $this->invalidationHeaders(['flex-objects:' . $type . ':builder', 'flex-objects:' . $type . ':metadata'])
        ));
    }

    /**
     * POST /flex-objects/builder, body `{ model, enable }`.
     */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireBuilder($request);
        $body = $this->getRequestBody($request);
        if (!is_array($body['model'] ?? null)) {
            return $this->refused(new BuilderException(400, 'flex_builder_invalid', 'Send `model` and `enable`.'));
        }
        $enable = !empty($body['enable']);

        return $this->run(function () use ($body, $enable, $request): ResponseInterface {
            $data = $this->builder()->create($body['model'], $enable, $request);
            $tags = ['flex-objects:' . $data['type'] . ':builder'];
            if ($enable) {
                array_push($tags, 'flex-objects:' . $data['type'] . ':create', 'plugins:update:flex-objects', 'plugins:list');
            }

            return ApiResponse::create(self::forJson($data), 201, $this->invalidationHeaders($tags));
        });
    }

    /**
     * Whether the caller may use the builder (super within the key scope, plus the plugin-config save permission).
     */
    public function mayUseBuilder(ServerRequestInterface $request): bool
    {
        try {
            $this->requireBuilder($request);

            return true;
        } catch (ApiException) {
            return false;
        }
    }

    protected function requireBuilder(ServerRequestInterface $request): void
    {
        $this->requireSuper($request);
        $this->requirePermission($request, 'api.config.write');
        $this->builderRequest = $request;
    }

    protected function builder(): BlueprintBuilder
    {
        $languages = null;
        if ($this->builderRequest !== null) {
            try {
                $languages = $this->primeAdminLanguages($this->builderRequest);
            } catch (\Throwable) {
                // The site language, as before.
            }
        }

        return new BlueprintBuilder(new BuilderSite($this->grav, $languages));
    }

    /**
     * Empty `extra` maps go out as JSON objects (`{}`), not lists, in `model` and the palette's `defaults`.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function forJson(array $data): array
    {
        foreach (['model', 'defaults'] as $key) {
            $model = $data[$key] ?? null;
            if (!is_array($model)) {
                continue;
            }
            if (($model['extra'] ?? null) === []) {
                $model['extra'] = new \stdClass();
            }
            foreach ((array) ($model['fields'] ?? []) as $i => $field) {
                if (($field['extra'] ?? null) === []) {
                    $model['fields'][$i]['extra'] = new \stdClass();
                }
            }
            $data[$key] = $model;
        }

        return $data;
    }

    /**
     * @param callable(): ResponseInterface $action
     */
    private function run(callable $action): ResponseInterface
    {
        try {
            return $action();
        } catch (BuilderException $e) {
            return $this->refused($e);
        }
    }

    private function refused(BuilderException $e): ResponseInterface
    {
        $status = $e->getStatus();
        $body = [
            'status' => $status,
            'title' => self::TITLES[$status] ?? 'Error',
            'detail' => $e->getMessage(),
            'code' => $e->getErrorCode(),
        ] + $e->getExtra();

        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return new Response($status, [
            'Content-Type' => 'application/problem+json',
            'Cache-Control' => 'no-store, max-age=0',
        ], $json === false ? '{"status":' . $status . ',"title":"Error"}' : $json);
    }
}
