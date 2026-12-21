<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Classe;
use App\Models\Scopes\ChurchScope;
use App\Models\Scopes\UserTenantScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Enforces the rule that an administrative user (church admin, assistant
 * admin, stage admin) is never a class member, servant or class secretary.
 *
 * Stage ownership is an administrative responsibility, not class membership.
 * A Stage Admin must be able to manage a stage with zero class assignments,
 * and must never appear inside a class member/servant list because of a
 * leftover `users.class_id`, `class_servant` row or `classes.class_secretary_id`.
 *
 * All writes go through targeted queries instead of `$user->save()` so this
 * class can be called from a promotion flow without clobbering a role/stage
 * update that was just persisted on the same model instance.
 */
class ClassMembershipNormalizer
{
    public function __construct(
        private readonly CacheService $cacheService,
    ) {}

    /**
     * Inspect the class links currently attached to a user.
     *
     * @return array{class_id: int|null, servant_class_ids: array<int, int>, secretary_class_ids: array<int, int>}
     */
    public function inspect(User $user): array
    {
        $servantClassIds = $this->intIds($user->classes()->pluck('classes.id')->all());

        $secretaryClassIds = $this->intIds(
            Classe::withoutGlobalScope(ChurchScope::class)
                ->where('class_secretary_id', $user->id)
                ->pluck('id')
                ->all()
        );

        return [
            'class_id' => $user->class_id !== null ? (int) $user->class_id : null,
            'servant_class_ids' => $servantClassIds,
            'secretary_class_ids' => $secretaryClassIds,
        ];
    }

    /**
     * Remove every class link that is invalid for an administrative role.
     *
     * The caller is responsible for the surrounding transaction when this is
     * part of a larger mutation (role promotion). This method is itself safe
     * to run alone and is idempotent.
     *
     * @return array{class_id: int|null, servant_class_ids: array<int, int>, secretary_class_ids: array<int, int>} the links that were removed
     */
    public function normalize(User $user): array
    {
        /** @var int $userId */
        $userId = (int) $user->id;
        $before = $this->inspect($user);

        if ($before['class_id'] === null
            && $before['servant_class_ids'] === []
            && $before['secretary_class_ids'] === []) {
            return $before;
        }

        DB::transaction(function () use ($userId, $before): void {
            if ($before['class_id'] !== null) {
                User::withoutGlobalScope(UserTenantScope::class)
                    ->whereKey($userId)
                    ->update(['class_id' => null]);
            }

            if ($before['servant_class_ids'] !== []) {
                DB::table('class_servant')
                    ->where('user_id', $userId)
                    ->delete();
            }

            if ($before['secretary_class_ids'] !== []) {
                Classe::withoutGlobalScope(ChurchScope::class)
                    ->where('class_secretary_id', $userId)
                    ->update(['class_secretary_id' => null]);
            }
        });

        $user->refresh();
        $this->cacheService->invalidateUserAuth($userId);

        Log::warning('Class membership links removed from administrative user', [
            'user_id' => $userId,
            'church_id' => $user->church_id,
            'role' => $user->role?->value,
            'removed' => $before,
        ]);

        return $before;
    }

    /**
     * Normalize raw pluck output (int|string depending on the driver) to ids.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<int, int>
     */
    private function intIds(array $values): array
    {
        $ids = [];

        foreach ($values as $value) {
            if (is_int($value)) {
                $ids[] = $value;

                continue;
            }

            if (is_string($value) && $value !== '' && ctype_digit($value)) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }
}
