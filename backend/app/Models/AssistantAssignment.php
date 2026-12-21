<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An explicit delegation from a principal administrator to an assistant.
 *
 * The row is the *only* source of an assistant's authority. A user holding an
 * assistant role without an active row here is inert: no scope, no delegated
 * permissions, no fallback to the legacy church-wide behaviour.
 *
 * Invariants (enforced by `2026_12_14_000002_harden_assistant_assignments` and
 * mirrored by `App\Services\RoleAssignmentService` before writing):
 *
 *  - `principal_user_id` and `church_id` are mandatory;
 *  - `assistant_general_secretary` assists an `admin`, has no stage;
 *  - `assistant_stage_admin` assists a `stage_admin`, must have its stage;
 *  - principal, assistant and stage all belong to the assignment's church;
 *  - one *active* assignment per assistant per type (history is preserved);
 *  - `revoked_at` is set exactly when the assignment is no longer active.
 */
class AssistantAssignment extends Model
{
    use SoftDeletes;

    protected $table = 'assistant_assignments';

    protected $fillable = [
        'assistant_user_id',
        'principal_user_id',
        'assistant_type',
        'church_id',
        'stage_id',
        'delegated_permissions',
        'assignment_status',
        'assigned_by',
        'notes',
        'revoked_at',
        'revoked_by',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'delegated_permissions' => 'array',
        'assigned_at' => 'datetime',
        'revoked_at' => 'datetime',
        'church_id' => 'integer',
        'stage_id' => 'integer',
    ];

    public $timestamps = true;

    /**
     * The principal administrator who delegated this authority.
     *
     * Church/tenant global scopes are intentionally bypassed: the assignment
     * itself is already constrained to the principal's church, and permission
     * intersection must work in CLI/test contexts where no authenticated
     * principal exists.
     *
     * @return BelongsTo<User, $this>
     */
    public function principal(): BelongsTo
    {
        return $this->belongsTo(User::class, 'principal_user_id')->withoutGlobalScopes();
    }

    /**
     * The assistant who received this authority.
     *
     * @return BelongsTo<User, $this>
     */
    public function assistant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assistant_user_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Stage, $this>
     */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class, 'stage_id');
    }

    /**
     * @return BelongsTo<Church, $this>
     */
    public function church(): BelongsTo
    {
        return $this->belongsTo(Church::class, 'church_id');
    }

    public function isActive(): bool
    {
        return $this->assignment_status === 'active' && $this->deleted_at === null;
    }

    /**
     * Whether a delegated permission was explicitly granted.
     */
    public function delegates(string $permissionKey): bool
    {
        $permissions = $this->delegated_permissions;

        return is_array($permissions) && in_array($permissionKey, $permissions, true);
    }

    public function getEffectiveScope(): UserScope
    {
        return match ($this->assistant_type) {
            'assistant_general_secretary' => UserScope::Church,
            'assistant_stage_admin' => UserScope::Stage,
            default => UserScope::Self,
        };
    }

    /**
     * @param  Builder<AssistantAssignment>  $query
     * @return Builder<AssistantAssignment>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('assignment_status', 'active')->whereNull('deleted_at');
    }

    /**
     * @param  Builder<AssistantAssignment>  $query
     * @return Builder<AssistantAssignment>
     */
    public function scopeForType(Builder $query, string $assistantType): Builder
    {
        return $query->where('assistant_type', $assistantType);
    }
}
