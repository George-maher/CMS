<?php

namespace App\Http\Middleware;

use App\Models\Event;
use App\Services\EventAuthorizationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Role, tenant and stage gate for every event endpoint.
 *
 * The role gate runs even when the route has no `{id}` (for example
 * `POST /events`), which is what keeps the General Secretary out of every
 * event API — not just the ones that operate on an existing event.
 *
 * When the route does carry an id, the event is resolved through the tenant
 * scope and checked against the caller's stage. A row hidden by the global
 * church scope stays hidden: the middleware lets it through and the
 * controller answers 404, so a foreign id is never disclosed.
 */
class EnsureEventScope
{
    public function __construct(
        private readonly EventAuthorizationService $eventAuthorization,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null) {
            $this->eventAuthorization->assertRoleMayUseEvents($user);
        }

        $eventId = $request->route('id');
        if (! is_numeric($eventId)) {
            return $next($request);
        }

        /** @var Event|null $event */
        $event = Event::query()->find((int) $eventId);
        if (! $event) {
            return $next($request);
        }

        if ($user !== null) {
            $this->eventAuthorization->assertCanAccess($user, $event);
        }

        return $next($request);
    }
}
