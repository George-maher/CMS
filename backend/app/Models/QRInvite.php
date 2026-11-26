<?php

namespace App\Models;

use App\Enums\QRInvitePurpose;
use App\Enums\QRInviteType;
use App\Enums\ServantAssignmentScope;
use App\Enums\UserRole;
use App\Models\Scopes\ChurchScope;
use App\Traits\AuditableTrait;
use App\Traits\BelongsToChurch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property QRInviteType $type
 * @property QRInvitePurpose|null $purpose
 * @property ServantAssignmentScope|null $servant_assignment
 * @property string $token
 * @property string|null $client_request_id
 * @property int|null $created_by
 * @property int|null $class_id
 * @property int|null $stage_id
 * @property int|null $class_year_id
 * @property int|null $attendance_context_id
 * @property int|null $used_by
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property bool $is_revoked
 * @property bool $is_single_use
 * @property int|null $max_uses
 * @property int $use_count
 * @property array<int, array{id: int, name: string, role: string|null, phone: string|null, member_id: string|null, class_id: int|null, class_name: string|null, stage_name: string|null, used_at: string}>|null $used_by_users
 * @property int|null $church_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $creator
 * @property-read User|null $usedBy
 * @property-read Classe|null $classe
 * @property-read Classe|null $classeYear
 * @property-read Stage|null $stage
 * @property-read AttendanceContext|null $attendanceContext
 *
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\QRInvite valid()
 */
class QRInvite extends Model
{
    use AuditableTrait, BelongsToChurch;

    protected $table = 'qr_invites';

    protected $fillable = [
        'type',
        'purpose',
        'servant_assignment',
        'token',
        'client_request_id',
        'created_by',
        'class_id',
        'stage_id',
        'class_year_id',
        'attendance_context_id',
        'used_by',
        'expires_at',
        'used_at',
        'is_revoked',
        'is_single_use',
        'max_uses',
        'use_count',
        'used_by_users',
        'church_id',
    ];

    protected function casts(): array
    {
        return [
            'type' => QRInviteType::class,
            'purpose' => QRInvitePurpose::class,
            'servant_assignment' => ServantAssignmentScope::class,
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'is_revoked' => 'boolean',
            'is_single_use' => 'boolean',
            'max_uses' => 'integer',
            'use_count' => 'integer',
            'used_by_users' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'used_by');
    }

    /**
     * @return BelongsTo<Classe, $this>
     */
    public function classe(): BelongsTo
    {
        return $this->belongsTo(Classe::class, 'class_id');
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

    /**
     * Resolve the role the invitation grants.
     *
     * The explicit `purpose` is the only thing that can grant Stage Admin.
     * `servant_assignment = stage` on its own is a legacy/structural marker and
     * must never promote an invitee, so a legacy row without a purpose keeps
     * creating an ordinary servant.
     */
    public function targetRole(): ?UserRole
    {
        if ($this->type === QRInviteType::AdminToServantInvite) {
            return match ($this->purpose) {
                QRInvitePurpose::StageAdminRegistration => UserRole::StageAdmin,
                QRInvitePurpose::StageSecretaryRegistration => UserRole::StageSecretary,
                default => UserRole::Servant,
            };
        }

        return $this->type->targetRole();
    }

    public function isStageAdminRegistration(): bool
    {
        return $this->type === QRInviteType::AdminToServantInvite
            && $this->purpose === QRInvitePurpose::StageAdminRegistration;
    }

    public function isStageSecretaryRegistration(): bool
    {
        return $this->type === QRInviteType::AdminToServantInvite
            && $this->purpose === QRInvitePurpose::StageSecretaryRegistration;
    }

    /**
     * Resolve how a servant invitation assigns the new account.
     *
     * New General Secretary stage invites explicitly carry `stage`; class-bound
     * invites carry `class`. A legacy row with a class is inferred as
     * class-bound because the persisted class is unambiguous. A legacy row
     * without a class returns null and must be rejected — never guessed as a
     * stage invite.
     */
    public function servantAssignmentScope(): ?ServantAssignmentScope
    {
        if ($this->type !== QRInviteType::AdminToServantInvite) {
            return null;
        }

        if ($this->servant_assignment !== null) {
            return $this->servant_assignment;
        }

        return $this->class_id !== null
            ? ServantAssignmentScope::ClassAssignment
            : null;
    }

    public function isStageAssignedServantInvite(): bool
    {
        return $this->servantAssignmentScope() === ServantAssignmentScope::StageAssignment;
    }

    /**
     * Whether the invitee must be bound to one exact class.
     *
     * Explicit-purpose invites describe their own assignment (a stage for Stage
     * Admin, an optional class for a servant), so they never demand a class.
     * Only legacy servant rows keep the old rule: classless and not marked as a
     * stage invite is ambiguous and must be rejected.
     */
    public function requiresClass(): bool
    {
        if ($this->type !== QRInviteType::AdminToServantInvite) {
            return false;
        }

        if ($this->purpose !== null) {
            return false;
        }

        return ! $this->isStageAssignedServantInvite();
    }

    /**
     * @return BelongsTo<Classe, $this>
     */
    public function classeYear(): BelongsTo
    {
        return $this->belongsTo(Classe::class, 'class_year_id');
    }

    /**
     * @return BelongsTo<AttendanceContext, $this>
     */
    public function attendanceContext(): BelongsTo
    {
        return $this->belongsTo(AttendanceContext::class, 'attendance_context_id');
    }

    public function isValid(): bool
    {
        if ($this->is_revoked || $this->expires_at->isPast()) {
            return false;
        }

        if ($this->max_uses !== null && $this->use_count >= $this->max_uses) {
            return false;
        }

        return true;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isUsed(): bool
    {
        return $this->used_at !== null;
    }

    public function markAsUsed(int $userId): bool
    {
        // The invite row is already token-authorized and the user's class FKs
        // are church-validated; load the snapshot unscoped because registration
        // runs without an authenticated tenant.
        $user = User::with([
            'classe' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
            'classe.stage' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
            'stage' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
        ])->find($userId);

        // Stage Admins are stage-scoped and have no class, so fall back to
        // their own stage when the class-derived stage is absent.
        $classStageName = $user?->classe?->stage?->name;

        $userEntry = [
            'id' => $userId,
            'name' => $user->name ?? 'Unknown',
            'role' => $user?->role?->value,
            'phone' => $user?->phone,
            'member_id' => $user?->member_id,
            'class_id' => $user?->class_id,
            'class_name' => $user?->classe?->name,
            'stage_name' => $classStageName ?? $user?->stage?->name,
            'used_at' => now()->toISOString(),
        ];

        $existingUsers = $this->used_by_users ?? [];
        $existingUsers[] = $userEntry;

        $newCount = $this->use_count + 1;
        $isFinalUse = $this->max_uses !== null && $newCount >= $this->max_uses;

        $updates = [
            'use_count' => DB::raw('use_count + 1'),
            'used_by_users' => json_encode($existingUsers),
        ];

        if ($isFinalUse) {
            $updates['used_by'] = $userId;
            $updates['used_at'] = now();
        }

        // Optimistic lock: only apply if use_count hasn't moved since we loaded it.
        // Unscoped: this row was authorized by its token; during public registration
        // no tenant is authenticated and the fail-closed scope would match 0 rows.
        $query = static::withoutGlobalScope(ChurchScope::class)
            ->where('id', $this->id)
            ->where('use_count', $this->use_count);

        if ($isFinalUse) {
            $query->whereNull('used_at');
        }

        $affected = $query->update($updates);

        if ($affected > 0) {
            $this->refresh();
        }

        return $affected > 0;
    }

    /**
     * @param  Builder<QRInvite>  $query
     * @return Builder<QRInvite>
     */
    public function scopeValid($query): Builder
    {
        return $query
            ->where('is_revoked', false)
            ->where('expires_at', '>', now())
            ->where(function ($q) {
                $q->whereNull('max_uses')
                    ->orWhereColumn('use_count', '<', 'max_uses');
            });
    }
}
