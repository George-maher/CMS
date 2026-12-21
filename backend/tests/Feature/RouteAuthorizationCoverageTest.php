<?php

namespace Tests\Feature;

use App\Enums\PermissionKey;
use App\Http\Middleware\DenyGeneralSecretary;
use App\Http\Middleware\EnsureEventScope;
use App\Http\Middleware\PermissionMiddleware;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Permission;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * `SEC-3` + `SEC-4` + `CC-5` guard.
 *
 * The audit's original wording ("only 17 of 226 routes declare authorization")
 * counted occurrences in the source file. Because Laravel applies group-level
 * middleware, the runtime number is much higher — but the gap it describes is
 * real: nothing failed when a route was added with no authorization at any
 * layer, and nothing tied the permission strings to their definitions.
 *
 * These tests make three invariants executable:
 *   1. every authenticated `/api/v1` route is guarded by route middleware or
 *      is recorded in `config/authorization.php` with its actual mechanism;
 *   2. that map cannot go stale or name the wrong controller action;
 *   3. permission strings and the `PermissionKey` enum cannot drift.
 */
class RouteAuthorizationCoverageTest extends TestCase
{
    /** @var array<string, class-string> */
    private const AUTHORIZING_MIDDLEWARE = [
        'role' => RoleMiddleware::class,
        'permission' => PermissionMiddleware::class,
        'event.scope' => EnsureEventScope::class,
        'deny.gs' => DenyGeneralSecretary::class,
    ];

    /** @var array<int, string> */
    private const MECHANISMS = [
        'self',
        'tenant-scope',
        'object-scope',
        'policy',
        'authenticated',
    ];

    /**
     * @return array<int, Route>
     */
    private function authenticatedApiRoutes(): array
    {
        $routes = [];

        /** @var Route $route */
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }

            if (! $this->routeRequiresAuthentication($route)) {
                continue;
            }

            $routes[] = $route;
        }

        return $routes;
    }

    private function routeRequiresAuthentication(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (str_starts_with((string) $middleware, 'Illuminate\Auth\Middleware\Authenticate:sanctum')
                || $middleware === 'auth:sanctum') {
                return true;
            }
        }

        return false;
    }

    private function hasRouteAuthorization(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            $middleware = (string) $middleware;

            foreach (array_keys(self::AUTHORIZING_MIDDLEWARE) as $alias) {
                if ($middleware === $alias || str_starts_with($middleware, $alias.':')) {
                    return true;
                }
            }

            foreach (self::AUTHORIZING_MIDDLEWARE as $class) {
                if (str_starts_with($middleware, $class)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function routeKey(Route $route): string
    {
        $method = 'GET';
        foreach ($route->methods() as $candidate) {
            if ($candidate !== 'HEAD') {
                $method = $candidate;

                break;
            }
        }

        return $method.' '.$route->uri();
    }

    /**
     * Short form of the route action: "Controller@method" or "Closure".
     */
    private function shortAction(Route $route): string
    {
        $action = $route->getActionName();

        if (! str_contains($action, '\\')) {
            return $action;
        }

        return substr($action, strrpos($action, '\\') + 1);
    }

    public function test_every_authenticated_route_declares_its_authorization(): void
    {
        $routes = $this->authenticatedApiRoutes();

        // Positive control: if route discovery breaks, the assertions below
        // would pass vacuously.
        $this->assertGreaterThan(
            100,
            count($routes),
            'Route discovery returned too few authenticated routes; the coverage check is not meaningful.',
        );

        /** @var array<string, array{action: string, mechanism: string, note: string}> $declared */
        $declared = config('authorization.controller_scoped', []);

        $offenders = [];

        foreach ($routes as $route) {
            $key = $this->routeKey($route);

            if ($this->hasRouteAuthorization($route) || array_key_exists($key, $declared)) {
                continue;
            }

            $offenders[] = $key.' -> '.$this->shortAction($route);
        }

        $this->assertSame(
            [],
            $offenders,
            "These authenticated routes have no route-level authorization middleware and are not\n"
            ."declared in config/authorization.php:\n  ".implode("\n  ", $offenders)
            ."\nEither add a permission:/role:/event.scope/deny.gs middleware, or document the\n"
            .'controller/service mechanism that protects the route.',
        );
    }

    public function test_authorization_map_does_not_go_stale_or_name_the_wrong_action(): void
    {
        /** @var array<string, array{action: string, mechanism: string, note: string}> $declared */
        $declared = config('authorization.controller_scoped', []);

        $this->assertNotSame([], $declared, 'The authorization map is empty.');

        /** @var array<string, array<int, string>> $actionsByKey */
        $actionsByKey = [];

        foreach ($this->authenticatedApiRoutes() as $route) {
            $actionsByKey[$this->routeKey($route)][] = $this->shortAction($route);
        }

        foreach ($declared as $key => $entry) {
            $this->assertArrayHasKey(
                $key,
                $actionsByKey,
                "config/authorization.php declares '{$key}', but no authenticated route matches it.",
            );

            $this->assertContains(
                $entry['action'],
                $actionsByKey[$key],
                "config/authorization.php maps '{$key}' to {$entry['action']}, but the route resolves to "
                .implode(', ', $actionsByKey[$key]).'.',
            );

            $this->assertContains(
                $entry['mechanism'],
                self::MECHANISMS,
                "'{$key}' uses unknown mechanism '{$entry['mechanism']}'.",
            );

            $this->assertNotSame('', trim($entry['note']), "'{$key}' has no explanatory note.");
        }
    }

    public function test_every_route_permission_argument_is_a_permission_key(): void
    {
        $valid = PermissionKey::values();
        $seen = [];

        foreach ($this->authenticatedApiRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                $middleware = (string) $middleware;

                if (! str_starts_with($middleware, PermissionMiddleware::class.':')
                    && ! str_starts_with($middleware, 'permission:')) {
                    continue;
                }

                $arguments = substr($middleware, strpos($middleware, ':') + 1);

                foreach (explode(',', $arguments) as $permission) {
                    $permission = trim($permission);
                    $seen[] = $permission;

                    $this->assertContains(
                        $permission,
                        $valid,
                        "Route '{$this->routeKey($route)}' requires permission '{$permission}', "
                        .'which is not a case of App\Enums\PermissionKey.',
                    );
                }
            }
        }

        // Positive control: the scan must actually find permission middleware.
        $this->assertNotSame([], $seen, 'No permission: middleware was found on any authenticated route.');
    }

    public function test_permission_enum_matches_the_table_definition(): void
    {
        $defined = array_column(Permission::defaultPermissions(), 'key');

        $this->assertSame(
            PermissionKey::values(),
            $defined,
            'Permission::defaultPermissions() and App\Enums\PermissionKey have drifted apart.',
        );

        foreach (PermissionKey::cases() as $permission) {
            $this->assertNotSame('', $permission->label());
            $this->assertNotSame('', $permission->group());
        }
    }

    public function test_role_defaults_only_reference_known_permission_keys(): void
    {
        $valid = PermissionKey::values();
        $defaults = Permission::defaultRolePermissions();

        $this->assertNotSame([], $defaults, 'No default role permissions are defined.');

        foreach ($defaults as $role => $permissions) {
            $unknown = array_values(array_diff($permissions, $valid));

            $this->assertSame(
                [],
                $unknown,
                "Role '{$role}' maps to permission keys that do not exist in PermissionKey: "
                .implode(', ', $unknown),
            );

            $this->assertNotSame([], $permissions, "Role '{$role}' has an empty permission set.");
        }
    }
}
