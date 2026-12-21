<?php

namespace App\Http\Controllers\Api;

use App\Contracts\ScopeResolverInterface;
use App\Contracts\StageServiceInterface;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Classe;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StructureController extends Controller
{
    public function __construct(
        private readonly StageServiceInterface $stageService,
        private readonly ScopeResolverInterface $scopeResolver,
    ) {}

    public function classes(Request $request): JsonResponse
    {
        /** @var string|null $search */
        $search = $request->input('search');

        /** @var User|null $user */
        $user = $request->user();
        if ($user !== null && ! $user->isAdmin() && ! $user->isPlatformAdmin()) {
            $allowedStages = $this->scopeResolver->allowedStageIds($user);
            $allowedClasses = $this->scopeResolver->allowedClassIds($user) ?? [];

            /** @var array<int, array<string, mixed>> $stages */
            $stages = $this->stageService->structure($search)['data'];
            $stages = array_values(array_filter(
                $stages,
                function (array $stage) use ($allowedStages): bool {
                    $stageId = $stage['id'] ?? null;

                    return is_numeric($stageId) && in_array((int) $stageId, $allowedStages, true);
                },
            ));

            return $this->success($this->filterStructureClasses($stages, $allowedClasses));
        }

        return $this->respondWithPayload($this->stageService->structure($search));
    }

    public function stagesWithClasses(Request $request): JsonResponse
    {
        /** @var string|null $search */
        $search = $request->input('search');

        /** @var User|null $user */
        $user = $request->user();
        if ($user !== null && ! $user->isAdmin() && ! $user->isPlatformAdmin()) {
            $allowedStages = $this->scopeResolver->allowedStageIds($user);
            $allowedClasses = $this->scopeResolver->allowedClassIds($user) ?? [];

            /** @var array<int, array<string, mixed>> $structure */
            $structure = $this->stageService->stagesWithClasses($search);
            $structure = array_values(array_filter(
                $structure,
                function (array $stage) use ($allowedStages): bool {
                    $stageId = $stage['stage_id'] ?? null;

                    return is_numeric($stageId) && in_array((int) $stageId, $allowedStages, true);
                },
            ));

            return $this->success($this->filterStructureClasses($structure, $allowedClasses, 'stage_id'));
        }

        return $this->success($this->stageService->stagesWithClasses($search));
    }

    public function myClasses(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isStageAdmin()) {
            $classIds = $this->scopeResolver->allowedClassIds($user) ?? [];
            $classes = $classIds === []
                ? collect()
                : Classe::byChurch()
                    ->whereIn('id', $classIds)
                    ->orderBy('display_order')
                    ->get(['id', 'name']);

            return $this->success($classes);
        }

        // Servants (including class secretaries, whose class is unioned into
        // getServantClassIds()) resolve through the same scope helper the
        // authorization layer uses, so the list can never disagree with what
        // the API will actually allow them to open.
        $classIds = $user->getServantClassIds();

        if ($classIds !== null) {
            $classes = $classIds === []
                ? collect()
                : Classe::byChurch()
                    ->whereIn('id', $classIds)
                    ->orderBy('display_order')
                    ->get(['id', 'name']);

            return $this->success($classes->values());
        }

        $classes = $user->class_id
            ? Classe::byChurch()->whereKey($user->class_id)->get(['id', 'name'])
            : collect();

        return $this->success($classes->values());
    }

    public function myClassServants(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isStageAdmin()) {
            $classIds = $this->scopeResolver->allowedClassIds($user) ?? [];

            return $this->success($this->servantsForClassIds($classIds));
        }

        $classId = $user->class_id;

        // A class secretary may not have class_id set (the responsibility is
        // stored on the class row), so resolve every class they can serve via
        // the same scope helper used by authorization.
        $classIds = $user->getServantClassIds() ?? ($classId !== null ? [(int) $classId] : []);

        return $this->success($this->servantsForClassIds($classIds));
    }

    /**
     * Servants attached to the given classes, inside the caller's church.
     *
     * The class/assignment set is supplied by the authorization layer, never
     * by the client, and the query is still wrapped in `byChurch()` so a stale
     * or malformed class id can never leak a servant of another tenant.
     *
     * The pivot is queried with a Query Builder (`DB::table`) rather than a
     * closure subquery: `whereIn($column, Closure)` hands the closure a
     * `Illuminate\Database\Query\Builder` created by `forSubQuery()`, so a
     * closure type-hinted against the Eloquent builder (as this endpoint once
     * was) throws a TypeError and turns the whole endpoint into an HTTP 500.
     * Passing a builder instance instead of a closure removes that mismatch.
     *
     * @param  array<int, int>  $classIds
     * @return Collection<int, User>
     */
    private function servantsForClassIds(array $classIds): Collection
    {
        $classIds = array_values(array_unique(array_map('intval', $classIds)));

        if ($classIds === []) {
            return new Collection;
        }

        return User::byChurch()
            ->whereIn('id', DB::table('class_servant')->select('user_id')->whereIn('class_id', $classIds))
            ->where('role', UserRole::Servant)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'phone']);
    }

    /**
     * Remove unauthorized nested classes from structure payloads. Stage visibility
     * alone must never imply access to every class in that stage.
     *
     * @param  array<int, array<string, mixed>>  $stages
     * @param  array<int, int>  $allowedClassIds
     * @return array<int, array<string, mixed>>
     */
    private function filterStructureClasses(array $stages, array $allowedClassIds, string $stageIdKey = 'id'): array
    {
        foreach ($stages as &$stage) {
            $stageClasses = $stage['classes'] ?? [];
            if (! is_iterable($stageClasses)) {
                $stageClasses = [];
            }

            // Iterate instead of collect(): the value is `mixed` and may be an
            // array, a Collection or a ResourceCollection whose items are
            // models, arrays or resources.
            $classes = [];
            foreach ($stageClasses as $classe) {
                if (is_array($classe)) {
                    $classId = $classe['id'] ?? null;
                } elseif (is_object($classe)) {
                    $classId = $classe->id ?? null;
                } else {
                    continue;
                }

                if (! is_numeric($classId) || ! in_array((int) $classId, $allowedClassIds, true)) {
                    continue;
                }

                $classes[] = $classe;
            }

            $stage['classes'] = $classes;
            if ($stageIdKey === 'id') {
                $stage['classes_count'] = count($classes);
            }
        }
        unset($stage);

        return $stages;
    }
}
