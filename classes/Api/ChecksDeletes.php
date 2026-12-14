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
     * clears and what it also deletes. Needs what the delete needs: `delete` on {type}, through the generic routes
     * (never the account and group directories, whose deletes have their own endpoints).
     */
    public function references(ServerRequestInterface $request): ResponseInterface
    {
        $directory = $this->resolveDirectory($this->getRouteParam($request, 'type'));
        $this->assertGenericWriteAllowed($directory);
        $this->requireFlexPermission($request, $directory, 'delete');
        $object = $this->resolveObject($directory, $request);

        $plan = $this->planDelete($object);
        $relations = array_merge(...$this->describeReferrerGroups([$plan['blockers'], $plan['nullified'], $plan['cascaded']], $request, true));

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
     * How a delete answer names the object: its label as the caller sees it ({@see labeler()}), the key for a
     * caller who may not list the directory.
     */
    private function deleteLabel(FlexObjectInterface $object, ServerRequestInterface $request): string
    {
        return $this->labeler($object->getFlexDirectory(), $request)($object);
    }

    /**
     * Why the caller can't delete the object, or null when it can: the status and problem fields of the answer.
     *
     * The writes a delete makes elsewhere need the caller's permissions there: `update` for the objects it clears a
     * relation on, `delete` for the ones it deletes, a super admin for any account it changes, and a relation field
     * the caller may not see (`security@`, a secret) is never cleared on its behalf.
     *
     * With `$describe` false a `flex_restricted` refusal keeps the plan's blocker entries, for
     * {@see describeReferrerGroups()} to describe several refusals in one go.
     *
     * @param array<string, mixed>|null $plan The plan of the object when the caller has it already.
     * @return array{status: int, code: string, detail: string}|null
     */
    private function deleteRefusal(FlexObjectInterface $object, ServerRequestInterface $request, ?array $plan = null, bool $describe = true): ?array
    {
        $plan ??= $this->planDelete($object);
        $label = $this->deleteLabel($object, $request);

        if ($plan['blocked']) {
            $detail = "{$label} can't be deleted while other items point to it.";

            return $describe ? $this->restrictedRefusal($detail, $plan['blockers'], $request) : ['status' => 409, 'code' => 'flex_restricted', 'detail' => $detail, 'blockers' => $plan['blockers']];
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
        $super = null;
        foreach (['nullified' => 'update', 'cascaded' => 'delete'] as $group => $action) {
            foreach ($plan[$group] as $entry) {
                $type = $entry['relation']->sourceType;
                $id = "{$type}.{$action}";
                if (isset($directories[$id])) {
                    continue;
                }
                $source = $this->getFlex()->getDirectory($type);
                $allowed = $source !== null && $this->hasFlexPermission($request, $source, $action);
                // Accounts: only a super admin changes them this way, as the accounts API decides who may change
                // a super admin's account.
                if ($allowed && $type === 'user-accounts') {
                    $allowed = $super ??= $this->isSuperWithinScope($request);
                }
                // A relation field the caller can not see is not cleared on its behalf.
                if ($allowed && $action === 'update' && $this->fieldInfo($source, $request)['access']->isBlocked($entry['relation']->field)) {
                    $allowed = false;
                }
                if (!$allowed) {
                    $directories[$id] = ['type' => $type, 'action' => $action, 'title' => $source ? $this->directoryTitle($source) : $type];
                }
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
        return ['status' => 409, 'code' => 'flex_restricted', 'detail' => $detail, 'blockers' => $this->describeReferrerGroups([$blockers], $request)[0]];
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
     * The refusal for core refusing a delete while it ran. Core's message names the object by its full label, so the
     * detail is written again with the label this caller may see.
     *
     * @return array{status: int, code: string, detail: string}
     */
    private function refusalFromException(FlexRestrictException $e, FlexObjectInterface $object, ServerRequestInterface $request, bool $describe = true): array
    {
        $label = $this->deleteLabel($object, $request);
        if ($e->getReason() === FlexRestrictException::TOO_LARGE) {
            return [
                'status' => 409,
                'code' => 'flex_delete_too_large',
                'detail' => sprintf("%s can't be deleted: it would change more than %d other items.", $label, FlexDeletePlan::MAX_WRITES),
                'writes' => $e->getWrites(),
            ];
        }

        $detail = "{$label} can't be deleted while other items point to it.";

        return $describe ? $this->restrictedRefusal($detail, $e->getBlockers(), $request) : ['status' => 409, 'code' => 'flex_restricted', 'detail' => $detail, 'blockers' => $e->getBlockers()];
    }

    /**
     * Relations of delete plans, described for the caller: which directory and field point at the object, how many
     * objects, and the first of them by key and label when the caller may list that directory and filter it by that
     * field (so they are objects the caller could find on its own). The objects of every group are loaded in one
     * batch per directory.
     *
     * @param list<list<array{relation: FlexRelation, keys: list<string>, count: int}>> $groups
     * @return list<list<array<string, mixed>>> The groups in the same order.
     */
    private function describeReferrerGroups(array $groups, ServerRequestInterface $request, bool $details = false): array
    {
        // Which sources may show their objects, and the keys to load from each.
        $visible = [];
        $wanted = [];
        foreach ($groups as $entries) {
            foreach ($entries as $entry) {
                $relation = $entry['relation'];
                $id = $relation->sourceType . '.' . $relation->field;
                if (!isset($visible[$id])) {
                    $source = $this->getFlex()->getDirectory($relation->sourceType);
                    $visible[$id] = $source && $this->mayList($source, $request) && $this->mayFilterRelation($source, $relation, $request);
                }
                if ($visible[$id]) {
                    foreach (array_slice($entry['keys'], 0, self::DELETE_ITEM_LIMIT) as $key) {
                        $wanted[$relation->sourceType][(string) $key] = true;
                    }
                }
            }
        }

        $loaded = [];
        $labels = [];
        foreach ($wanted as $type => $keys) {
            $source = $this->getFlex()->getDirectory($type);
            $loaded[$type] = $this->loadByKeys($source, array_map('strval', array_keys($keys)));
            $labels[$type] = $this->labeler($source, $request);
        }

        $result = [];
        foreach ($groups as $entries) {
            $list = [];
            foreach ($entries as $entry) {
                $relation = $entry['relation'];
                $type = $relation->sourceType;
                $source = $this->getFlex()->getDirectory($type);
                $item = [
                    'relation' => $relation->inverse ?? $relation->name,
                    'type' => $type,
                    'field' => $relation->field,
                    'title' => $source ? $this->directoryTitle($source) : $type,
                ];
                if ($details) {
                    $item['on_delete'] = $relation->onDelete;
                    $fieldLabel = $source ? ($source->getBlueprint()->schema()->get($relation->field)['label'] ?? null) : null;
                    if (is_string($fieldLabel) && $fieldLabel !== '') {
                        $item['field_label'] = $this->flexFieldLabel($type, (string) $relation->field, 'LABEL', $fieldLabel);
                    }
                }
                $item += ['count' => $entry['count'], 'items' => []];

                if ($visible[$type . '.' . $relation->field]) {
                    foreach (array_slice($entry['keys'], 0, self::DELETE_ITEM_LIMIT) as $key) {
                        $object = $loaded[$type][(string) $key] ?? null;
                        if ($object !== null) {
                            $item['items'][] = ['key' => (string) $key, 'label' => $labels[$type]($object)];
                        }
                    }
                }
                $list[] = $item;
            }
            $result[] = $list;
        }

        return $result;
    }
}
