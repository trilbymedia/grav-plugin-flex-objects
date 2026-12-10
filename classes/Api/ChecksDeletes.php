<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Grav\Framework\Flex\FlexDeletePlan;
use Grav\Framework\Flex\FlexRelation;
use Grav\Framework\Flex\FlexRestrictException;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Framework\Psr7\Response;
use Grav\Plugin\Api\Response\ApiResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use function array_slice;
use function count;
use function is_string;

/**
 * Deletes and relations (`on_delete`): what a delete would change, checked before anything is written.
 *
 * Core's {@see FlexDeletePlan} works out the plan; this decides what the caller may learn of it and whether the
 * caller may run it: a blocked or too large delete is a 409, a delete that writes to a directory the caller may not
 * change is a 403, and every answer lists objects only from directories the caller may list.
 *
 * Used by {@see FlexApiController}.
 */
trait ChecksDeletes
{
    /**
     * GET /flex-objects/{type}/{key}/references — What deleting the object would change: what blocks it, what it
     * clears and what it also deletes. Needs `delete` on {type}.
     */
    public function references(ServerRequestInterface $request): ResponseInterface
    {
        $directory = $this->resolveDirectory($this->getRouteParam($request, 'type'));
        $this->requireFlexPermission($request, $directory, 'delete');
        $object = $this->resolveObject($directory, $request);

        $plan = $this->planDelete($object);
        $relations = [];
        foreach (['blockers', 'nullified', 'cascaded'] as $group) {
            foreach ($plan[$group] as $entry) {
                $relations[] = $this->describeReferrers($entry, $request, true);
            }
        }

        return ApiResponse::create(['blocked' => $plan['blocked'], 'writes' => $plan['writes'], 'relations' => $relations]);
    }

    /**
     * The delete plan of an object, as plain data.
     *
     * @return array{blocked: bool, too_large: bool, writes: int, blockers: list<array{relation: FlexRelation, keys: list<string>, count: int}>, nullified: list<array{relation: FlexRelation, keys: list<string>, count: int}>, cascaded: list<array{relation: FlexRelation, keys: list<string>, count: int}>}
     */
    protected function planDelete(FlexObjectInterface $object): array
    {
        // Nothing points at the type: nothing to plan (and no need to ask core).
        if (!class_exists(FlexDeletePlan::class) || $this->getFlex()->getRelationsTo($object->getFlexType()) === []) {
            return ['blocked' => false, 'too_large' => false, 'writes' => 0, 'blockers' => [], 'nullified' => [], 'cascaded' => []];
        }
        $plan = FlexDeletePlan::create($object);

        return [
            'blocked' => $plan->isBlocked(),
            'too_large' => $plan->isTooLarge(),
            'writes' => max(0, $plan->getWriteCount()),
            'blockers' => $plan->getBlockers(),
            'nullified' => $plan->getNullified(),
            'cascaded' => $plan->getCascaded(),
        ];
    }

    /**
     * Why the caller can't delete the object, or null when it can: the status and problem fields of the answer.
     *
     * @return array{status: int, code: string, detail: string}|null
     */
    private function deleteRefusal(FlexObjectInterface $object, ServerRequestInterface $request): ?array
    {
        $plan = $this->planDelete($object);
        $label = $this->objectLabel($object->getFlexDirectory(), $object);

        if ($plan['blocked']) {
            return $this->restrictedRefusal("{$label} can't be deleted while other items point to it.", $plan['blockers'], $request);
        }
        if ($plan['too_large']) {
            return [
                'status' => 409,
                'code' => 'flex_delete_too_large',
                'detail' => sprintf("%s can't be deleted: it would change more than %d other items.", $label, FlexDeletePlan::MAX_WRITES),
                'writes' => $plan['writes'],
            ];
        }

        // Nullified objects are saved and cascaded ones deleted through core, accounts and groups included, so the
        // caller's permissions in those directories decide, not the routes they have.
        $directories = [];
        foreach (['nullified' => 'update', 'cascaded' => 'delete'] as $group => $action) {
            foreach ($plan[$group] as $entry) {
                $type = $entry['relation']->sourceType;
                $source = $this->getFlex()->getDirectory($type);
                if (isset($directories["{$type}.{$action}"]) || ($source && $this->hasFlexPermission($request, $source, $action))) {
                    continue;
                }
                $directories["{$type}.{$action}"] = ['type' => $type, 'action' => $action, 'title' => $source ? $this->directoryTitle($source) : $type];
            }
        }
        if ($directories) {
            return [
                'status' => 403,
                'code' => 'flex_delete_forbidden',
                'detail' => "Deleting {$label} also changes items you don't have permission to change.",
                'directories' => array_values($directories),
            ];
        }

        return null;
    }

    /**
     * @param list<array{relation: FlexRelation, keys: list<string>, count: int}> $blockers
     * @return array{status: int, code: string, detail: string, blockers: list<array<string, mixed>>}
     */
    private function restrictedRefusal(string $detail, array $blockers, ServerRequestInterface $request): array
    {
        $list = [];
        foreach ($blockers as $entry) {
            $list[] = $this->describeReferrers($entry, $request);
        }

        return ['status' => 409, 'code' => 'flex_restricted', 'detail' => $detail, 'blockers' => $list];
    }

    /**
     * The answer for a refused delete, or for core refusing it while it ran (another request added a reference).
     *
     * @param array<string, mixed> $refusal
     */
    private function refusalResponse(array $refusal): ResponseInterface
    {
        $status = (int) $refusal['status'];
        $body = ['status' => $status, 'title' => $status === 403 ? 'Forbidden' : 'Conflict'] + $refusal;

        return new Response($status, ['Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store, max-age=0'], (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @return array{status: int, code: string, detail: string}
     */
    private function refusalFromException(FlexRestrictException $e, ServerRequestInterface $request): array
    {
        if ($e->getReason() === FlexRestrictException::TOO_LARGE) {
            return ['status' => 409, 'code' => 'flex_delete_too_large', 'detail' => $e->getMessage(), 'writes' => $e->getWrites()];
        }

        return $this->restrictedRefusal($e->getMessage(), $e->getBlockers(), $request);
    }

    /**
     * One relation of a delete plan: which directory and field point at the object, how many objects, and the first
     * of them by key and label when the caller may list that directory and filter it by that field (so they are
     * objects the caller could find on its own).
     *
     * @param array{relation: FlexRelation, keys: list<string>, count: int} $entry
     * @return array<string, mixed>
     */
    private function describeReferrers(array $entry, ServerRequestInterface $request, bool $details = false): array
    {
        $relation = $entry['relation'];
        $source = $this->getFlex()->getDirectory($relation->sourceType);
        $item = [
            'relation' => $relation->inverse ?? $relation->name,
            'type' => $relation->sourceType,
            'field' => $relation->field,
            'title' => $source ? $this->directoryTitle($source) : $relation->sourceType,
        ];
        if ($details) {
            $item['on_delete'] = $relation->onDelete;
            $label = $source ? ($source->getBlueprint()->schema()->get($relation->field)['label'] ?? null) : null;
            if (is_string($label) && $label !== '') {
                $item['field_label'] = $this->translateLabel($label);
            }
        }
        $item += ['count' => $entry['count'], 'items' => []];

        if ($source && $this->mayList($source, $request) && $this->mayFilterRelation($source, $relation, $request)) {
            foreach ($this->loadByKeys($source, array_slice($entry['keys'], 0, self::DELETE_ITEM_LIMIT)) as $key => $object) {
                $item['items'][] = ['key' => (string) $key, 'label' => $this->objectLabel($source, $object)];
            }
        }

        return $item;
    }
}
