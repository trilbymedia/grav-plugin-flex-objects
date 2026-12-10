<?php

declare(strict_types=1);

namespace Grav\Plugin\FlexObjects\Api;

use Closure;
use Grav\Common\Data\Blueprint;
use Grav\Common\User\DataUser\User;
use Grav\Common\User\Interfaces\UserInterface;

/**
 * Grav's current user while core works out a write of the API ({@see FlexApiController::withFieldDecisions()}): the
 * caller's account data, whose `authorize()` answers with the check the API reads fields with. Core's `security@`
 * check on blueprint fields then keeps exactly the fields the caller is shown, instead of dropping some of them
 * (an `api.super` account, a scoped API key) or keeping others (`admin.super` without the API grant).
 *
 * @internal
 */
final class FieldDecisionUser extends User
{
    /** Account values that have no business in a stand-in. */
    private const LEFT_OUT = ['hashed_password', 'password', 'twofa_secret', 'reset', 'activation_token'];

    /** @var Closure(string): bool */
    private Closure $decide;

    /**
     * @param Closure(string): bool $decide
     */
    public static function of(?UserInterface $user, Closure $decide): self
    {
        $items = [];
        if ($user !== null) {
            try {
                $items = array_diff_key($user->toArray(), array_flip(self::LEFT_OUT));
            } catch (\Throwable) {
                $items = [];
            }
        }
        $stand = new self($items, static fn (): Blueprint => new Blueprint());
        $stand->decide = $decide;

        return $stand;
    }

    public function authorize(string $action, ?string $scope = null): ?bool
    {
        return ($this->decide)($action);
    }
}
