<?php

namespace App\Services;

use App\Contracts\ScopeResolverInterface;
use App\Models\Classe;
use App\Models\Event;
use App\Models\Stage;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Event authorization: role gates, tenant boundary and stage ownership.
 *
 * Two rules shape every decision here:
 *
 *  1. The General Secretary (`admin`) has no event functionality at all, and
 *     neither does the legacy `assistant_admin`: that role is inert by
 *     architecture (it derives no authority from its value and cannot hold an
 *     `assistant_assignments` row), so letting it reach the church-wide event
 *     list would recreate the implicit privilege the delegation model removed.
 *     The check is enforced server-side — hiding the navigation entry is only
 *     UX.
 *
 *  2. Stage ownership comes from an explicit `users.stage_id` assignment that
 *     resolves inside the actor's own church. It is never inferred from a
 *     class, a QR invitation or any other relationship, and it fails closed:
 *     an actor without a valid assignment cannot create, list or manage
 *     stage-scoped events.
 *
 * "Fail closed" also covers legacy events: a nullable `events.stage_id` means
 * "created before stage ownership existed", so stage-scoped actors never see
 * or touch those rows. They are never re-assigned to a guessed stage.
 */
class EventAuthorizationService
{
    public function __construct(
        private readonly ScopeResolverInterface $scopeResolver,
    ) {}

    /**
     * `admin` is the only General Secretary.
     *
     * The legacy `assistant_admin` value is deliberately **not** included: it
     * is an inert role under the assistant-delegation model and must never be
     * treated as an administrator (or as one of its splits).
     */
    public function isGeneralSecretary(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Whether the role is barred from the event API entirely.
     *
     *  - `admin` (General Secretary): events are stage business, never
     *    church-wide administration.
     *  - `assistant_admin` (legacy, collapsed assistant role): the role grants
     *    no authority of its own. The `assistant_assignments` table only
     *    admits the two split assistant types, and its validating trigger
     *    rejects every other role/type combination, so no assignment can exist
     *    for this role. Without an explicit delegation the actor has no
     *    organizational scope, and `EventService::list()` would otherwise fall
     *    through to a church-wide read.
     */
    public function isEventAccessDenied(User $user): bool
    {
        return $this->isGeneralSecretary($user) || $user->isLegacyAssistantAdmin();
    }

    /**
     * Every event endpoint — read or write — rejects the denied roles.
     */
    public function assertRoleMayUseEvents(User $user): void
    {
        if ($this->isEventAccessDenied($user)) {
            throw new AccessDeniedHttpException('Forbidden.');
        }
    }

    public function canViewAny(User $user): bool
    {
        return ! $this->isEventAccessDenied($user);
    }

    /**
     * The actor's authorized stage, or null when they have none.
     *
     * Stage Admins, Servants and an active Assistant Stage Admin are the
     * stage-bound roles, and only an explicit `stage_id` belonging to their
     * church counts. No class fallback.
     */
    public function authorizedStageId(User $user): ?int
    {
        if (! $user->isStageAdmin() && ! $user->isServant() && ! $user->isActiveAssistantStageAdmin()) {
            return null;
        }

        if ($user->church_id === null || $user->stage_id === null) {
            return null;
        }

        $stageId = Stage::query()
            ->where('church_id', $user->church_id)
            ->whereKey($user->stage_id)
            ->value('id');

        return is_numeric($stageId) ? (int) $stageId : null;
    }

    /**
     * Whether the role is stage-scoped for event purposes.
     *
     * This is the *management* gate (`assertCanManageEvents`), so the assistant
     * roles deliberately stay out of it: a delegation narrows reads, it never
     * grants event writes.
     */
    public function isStageScoped(User $user): bool
    {
        return $user->isStageAdmin() || $user->isServant();
    }

    /**
     * Whether event *reads* are confined to the actor's own stage.
     *
     * Stage Admins and Servants already were. An active Assistant Stage Admin
     * is added here because the role model binds it to the stage carried by
     * its assignment (`Stage (via assignment) — Stage-level, restricted to
     * assigned stage`); without this branch the list endpoint fell through to
     * the church-wide read.
     */
    public function isReadStageScoped(User $user): bool
    {
        return $this->isStageScoped($user) || $user->isActiveAssistantStageAdmin();
    }

    public function assertCanAccess(User $user, Event $event): void
    {
        $this->assertRoleMayUseEvents($user);

        if ($user->isPlatformAdmin()) {
            return;
        }

        if ($event->church_id !== $user->church_id) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        if (! $this->isReadStageScoped($user)) {
            // Members keep their existing behaviour (active/inactive is decided
            // by the controller) and so does every other role.
            return;
        }

        $stageId = $this->authorizedStageId($user);
        $eventStageId = $event->stage_id;

        if ($stageId === null || $eventStageId === null || (int) $eventStageId !== $stageId) {
            throw new AccessDeniedHttpException('Forbidden.');
        }
    }

    /**
     * Stage Admins and Servants are the only roles that manage events.
     *
     * Platform Admins keep their previous effective behaviour: they hold no
     * `manage_events` permission, so they were already rejected by the route
     * permission middleware and are rejected here as well.
     */
    public function assertCanManageEvents(User $user): void
    {
        $this->assertRoleMayUseEvents($user);

        if (! $this->isStageScoped($user)) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        if ($this->authorizedStageId($user) === null) {
            throw new AccessDeniedHttpException('Forbidden.');
        }
    }

    public function assertCanCreateEvents(User $user): void
    {
        $this->assertCanManageEvents($user);
    }

    /**
     * Editing is stage-wide for both stage roles: any event owned by the
     * actor's authorized stage may be edited, and nothing else.
     */
    public function assertCanUpdateEvents(User $user, Event $event): void
    {
        $this->assertCanManageEvents($user);
        $this->assertCanAccess($user, $event);
    }

    /**
     * Deletion keeps the pre-existing policy, bounded by the stage:
     *
     *  - Stage Admin: events of their stage (today's effective behaviour,
     *    which was derived from class scope).
     *  - Servant: only events that already targeted one of their classes, or
     *    where they are the responsible servant. Editing stays broader, as
     *    required; deletion does not grow.
     */
    public function assertCanDeleteEvents(User $user, Event $event): void
    {
        $this->assertCanManageEvents($user);
        $this->assertCanAccess($user, $event);

        if (! $user->isServant()) {
            return;
        }

        if ($event->responsible_servant_id !== null
            && (int) $event->responsible_servant_id === (int) $user->id) {
            return;
        }

        /** @var array<int, int> $servantClassIds */
        $servantClassIds = $user->getServantClassIds() ?? [];
        $hasAllClasses = $event->is_all_classes
            || $event->targets()->where('is_all_classes', true)->exists();

        if ($hasAllClasses) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        /** @var array<int, int> $targetClassIds */
        $targetClassIds = [];

        foreach ($event->targets()->where('is_all_classes', false)->pluck('class_id') as $targetClassId) {
            // A malformed/legacy value must never be coerced into a class the
            // servant happens to own; it is dropped instead.
            if (is_numeric($targetClassId)) {
                $targetClassIds[] = (int) $targetClassId;
            }
        }

        if (array_intersect($servantClassIds, $targetClassIds) !== []) {
            return;
        }

        if ($event->class_year_id !== null
            && in_array((int) $event->class_year_id, $servantClassIds, true)) {
            return;
        }

        throw new AccessDeniedHttpException('Forbidden.');
    }

    /**
     * Lifecycle and other management actions: role gate plus edition scope.
     */
    public function assertCanManageEvent(User $user, Event $event): void
    {
        $this->assertCanUpdateEvents($user, $event);
    }

    /**
     * Whether the actor may retarget the event at the given classes.
     *
     * Kept here next to the event-specific scope rules so the controller never
     * re-implements tenant logic.
     *
     * Servants (and Stage Admins) are stage-scoped for events: an activity may
     * target any class of the actor's authorized stage even when the actor is
     * not personally assigned to that class. The stage is always the one
     * derived from the authenticated user's assignment — never a value coming
     * from the request.
     *
     * @param  array<int, int>  $classIds
     */
    public function assertCanTargetClasses(User $user, array $classIds): void
    {
        if ($user->isPlatformAdmin()) {
            return;
        }

        $authorizedStageId = $this->authorizedStageId($user);

        foreach (array_unique($classIds) as $classId) {
            $classe = Classe::query()->find($classId);

            if ($classe === null) {
                throw new AccessDeniedHttpException('Forbidden.');
            }

            if ($authorizedStageId !== null && (int) $classe->stage_id === $authorizedStageId) {
                continue;
            }

            if (! $this->scopeResolver->canAccessClass($user, $classe)) {
                throw new AccessDeniedHttpException('Forbidden.');
            }
        }
    }
}
