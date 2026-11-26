<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\User;
use App\Services\EventAuthorizationService;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Gate-facing view of {@see EventAuthorizationService}.
 *
 * The service owns the actual rules; this policy only converts the service's
 * exceptions into booleans so `Gate`/`$this->authorize()` users (and future
 * call sites) can never disagree with the middleware and controllers.
 */
class EventPolicy
{
    public function __construct(
        private readonly EventAuthorizationService $authorization,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->authorization->canViewAny($user);
    }

    public function view(User $user, Event $event): bool
    {
        if (! $this->passes(fn () => $this->authorization->assertCanAccess($user, $event))) {
            return false;
        }

        // Members only ever see published events; every other allowed role
        // keeps its existing behaviour.
        if ($user->isMember()) {
            return (bool) $event->is_active;
        }

        return true;
    }

    public function create(User $user): bool
    {
        return $this->passes(fn () => $this->authorization->assertCanCreateEvents($user));
    }

    public function update(User $user, Event $event): bool
    {
        return $this->passes(fn () => $this->authorization->assertCanUpdateEvents($user, $event));
    }

    public function delete(User $user, Event $event): bool
    {
        return $this->passes(fn () => $this->authorization->assertCanDeleteEvents($user, $event));
    }

    /** @param callable(): void $assertion */
    private function passes(callable $assertion): bool
    {
        try {
            $assertion();

            return true;
        } catch (AccessDeniedHttpException) {
            return false;
        }
    }
}
