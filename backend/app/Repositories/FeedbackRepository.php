<?php

namespace App\Repositories;

use App\Contracts\FeedbackRepositoryInterface;
use App\Models\Feedback;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class FeedbackRepository implements FeedbackRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Feedback
    {
        return Feedback::create($data);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Feedback>
     */
    public function paginate(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        // Every relation FeedbackResource reads is eager-loaded here so the
        // resource never issues a query per row (identity masking needs the
        // sender's class and stage).
        return $this->buildQuery($filters)
            ->with(['user', 'user.stage', 'user.classe', 'user.classe.stage', 'replies.user'])
            ->latest()
            ->paginate($perPage);
    }

    public function findById(int $id): ?Feedback
    {
        return Feedback::with(['user', 'user.stage', 'user.classe', 'user.classe.stage', 'replies.user'])->find($id);
    }

    public function markAsResolved(int $id): bool
    {
        $feedback = $this->findById($id);
        if (! $feedback) {
            return false;
        }

        return $feedback->update(['is_resolved' => true]);
    }

    /**
     * Count the unresolved records inside the exact same scope as the list.
     *
     * @param  array<string, mixed>  $filters
     */
    public function countUnresolved(array $filters = []): int
    {
        return $this->buildQuery($filters)
            ->where('is_resolved', false)
            ->count();
    }

    /**
     * Build the single feedback query used by both the list and its counter.
     *
     * Supported scope filters:
     *  - `class_year_ids` (array): class-bound records only;
     *  - `scope_stage_id` (int): also include classless records whose sender
     *    resolves to that stage. This is how a stage admin still receives the
     *    complaints of a member who registered without choosing a class.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Feedback>
     */
    private function buildQuery(array $filters = []): Builder
    {
        $query = Feedback::query();

        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        if (! empty($filters['is_resolved'])) {
            $query->where('is_resolved', $filters['is_resolved'] === 'true' || $filters['is_resolved'] === true);
        }

        if (! empty($filters['unresolved'])) {
            $query->where('is_resolved', false);
        }

        $scopeStageId = isset($filters['scope_stage_id']) && is_numeric($filters['scope_stage_id'])
            ? (int) $filters['scope_stage_id']
            : null;

        $classYearIds = [];
        if (! empty($filters['class_year_ids']) && is_array($filters['class_year_ids'])) {
            foreach ($filters['class_year_ids'] as $rawClassYearId) {
                if (is_numeric($rawClassYearId)) {
                    $classYearIds[] = (int) $rawClassYearId;
                }
            }
        } elseif (! empty($filters['class_year_id']) && is_numeric($filters['class_year_id'])) {
            $classYearIds[] = (int) $filters['class_year_id'];
        }

        if ($scopeStageId !== null) {
            // `class_year_id` is nullable: a member who registered without a
            // class files feedback with no class anchor. Those records are
            // routed to the sender's stage instead of disappearing.
            //
            // The class filter must live INSIDE the grouped predicate. Applied
            // as a top-level WHERE it would AND against `class_year_id in (...)`
            // and silently drop every classless record before the OR could
            // match, which is exactly the bug this grouping prevents.
            $query->where(function (Builder $scope) use ($classYearIds, $scopeStageId): void {
                if ($classYearIds !== []) {
                    $scope->whereIn('class_year_id', $classYearIds);
                }

                $scope->orWhere(function (Builder $classless) use ($scopeStageId): void {
                    $classless->whereNull('class_year_id')
                        ->whereHas('user', function (Builder $sender) use ($scopeStageId): void {
                            $sender->where('stage_id', $scopeStageId)
                                ->orWhereHas('classe', function (Builder $senderClass) use ($scopeStageId): void {
                                    $senderClass->where('stage_id', $scopeStageId);
                                });
                        });
                });
            });
        } elseif ($classYearIds !== []) {
            $query->whereIn('class_year_id', $classYearIds);
        }

        if (! empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        if (! empty($filters['id'])) {
            $query->where('id', $filters['id']);
        }

        return $query;
    }
}
