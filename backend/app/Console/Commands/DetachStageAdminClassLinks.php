<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\Scopes\UserTenantScope;
use App\Models\User;
use App\Services\ClassMembershipNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Finds and removes invalid class links held by Stage Admins.
 *
 * The business rule is that a Stage Admin manages a stage and is not a member,
 * servant or secretary of any class inside it. Older data may still contain a
 * `users.class_id`, a `class_servant` pivot row or a `classes.class_secretary_id`
 * pointing at a stage admin.
 *
 * Safe by design:
 *  - dry run by default (`--apply` is required to write),
 *  - never deletes users or classes,
 *  - only touches rows owned by users whose role is exactly `stage_admin`,
 *  - idempotent and re-runnable,
 *  - logs every removed link.
 */
class DetachStageAdminClassLinks extends Command
{
    protected $signature = 'stage-admins:detach-class-links
        {--apply : Persist the cleanup (default is a dry run)}
        {--church= : Only process Stage Admins of this church id}';

    protected $description = 'Remove invalid class membership/secretary links from Stage Admins';

    public function handle(ClassMembershipNormalizer $normalizer): int
    {
        $apply = (bool) $this->option('apply');
        $churchOption = $this->option('church');

        $query = User::withoutGlobalScope(UserTenantScope::class)
            ->where('role', UserRole::StageAdmin->value)
            ->orderBy('id');

        if (is_numeric($churchOption)) {
            $query->where('church_id', (int) $churchOption);
        }

        /** @var Collection<int, User> $stageAdmins */
        $stageAdmins = $query->get();
        $rows = [];
        $affected = 0;

        foreach ($stageAdmins as $stageAdmin) {
            $links = $normalizer->inspect($stageAdmin);

            if ($links['class_id'] === null
                && $links['servant_class_ids'] === []
                && $links['secretary_class_ids'] === []) {
                continue;
            }

            $affected++;
            $rows[] = [
                'id' => $stageAdmin->id,
                'name' => $stageAdmin->name,
                'church_id' => $stageAdmin->church_id,
                'class_id' => $links['class_id'] ?? '-',
                'servant_classes' => implode(',', $links['servant_class_ids']),
                'secretary_classes' => implode(',', $links['secretary_class_ids']),
            ];

            if ($apply) {
                $normalizer->normalize($stageAdmin);
            }
        }

        if ($rows !== []) {
            $this->table(
                ['User', 'Name', 'Church', 'class_id', 'class_servant', 'class_secretary_id'],
                $rows,
            );
        }

        $this->info($affected === 0
            ? 'No invalid Stage Admin class links found.'
            : ($apply
                ? "Normalized {$affected} Stage Admin(s)."
                : "Found {$affected} Stage Admin(s) with invalid class links (dry run). Re-run with --apply to fix."));

        Log::info('Stage Admin class link audit', [
            'applied' => $apply,
            'church_id' => is_numeric($churchOption) ? (int) $churchOption : null,
            'affected' => $affected,
        ]);

        return self::SUCCESS;
    }
}
