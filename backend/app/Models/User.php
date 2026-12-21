<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Models\Scopes\UserTenantScope;
use App\Notifications\ResetPasswordNotification;
use App\Traits\AuditableTrait;
use App\Traits\HasPermissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * @property int|null $id
 * @property string|null $member_id
 * @property int|null $church_id
 * @property int|null $church_application_id
 * @property string $application_status
 * @property string $name
 * @property string $email
 * @property Carbon|null $birthday
 * @property string $password
 * @property string $remember_token
 * @property UserRole $role
 * @property int|null $class_year_id
 * @property int|null $class_id
 * @property int|null $stage_id
 * @property UserScope $scope
 * @property int|null $invite_id
 * @property int|null $servant_id
 * @property string|null $phone
 * @property string|null $avatar
 * @property string|null $address
 * @property string|null $member_address
 * @property bool $is_active
 * @property int|null $created_by
 * @property string|null $attendance_qr_token
 * @property string|null $email_verification_token
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Church|null $church
 * @property-read ChurchApplication|null $churchApplication
 * @property-read Classe|null $classe
 * @property-read Collection<int, Classe> $classes
 * @property-read Stage|null $stage
 * @property-read QRInvite|null $invite
 * @property-read User|null $createdBy
 * @property-read User|null $servant
 * @property-read Collection<int, User> $assignedMembers
 * @property-read Collection<int, User> $servants
 * @property-read Collection<int, Attendance> $attendances
 * @property-read Collection<int, Attendance> $recordedAttendances
 * @property-read int|null $total_points
 * @property-read int|null $attendance_count
 * @property-read Collection<int, Point> $points
 * @property-read Collection<int, QRInvite> $createdQrInvites
 * @property-read Collection<int, QRInvite> $usedQrInvites
 * @property-read Collection<int, DailySpiritualRecord> $dailySpiritualRecords
 * @property-read int $total_points
 * @property Carbon|null $viewed_at
 * @property int $assigned_members_count
 * @property-read Collection<int, PersonalAccessToken> $tokens
 *
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\User byRole(\App\Enums\UserRole $role)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\User active()
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\User byAttendanceQrToken(string $token)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\User byMemberId(string $memberId)
 * @method static \Illuminate\Database\Eloquent\Builder|\App\Models\User search(string $term)
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use AuditableTrait, HasApiTokens, HasFactory, HasPermissions, Notifiable, SoftDeletes;

    /** @return HasMany<AuthSession, $this> */
    public function authSessions(): HasMany
    {
        return $this->hasMany(AuthSession::class);
    }

    protected $fillable = [
        'member_id',
        'church_id',
        'church_application_id',
        'application_status',
        'name',
        'email',
        'birthday',
        'password',
        'role',
        'class_year_id',
        'class_id',
        'stage_id',
        'scope',
        'invite_id',
        'servant_id',
        'phone',
        'avatar',
        'address',
        'member_address',
        'is_active',
        'created_by',
        'attendance_qr_token',
        'email_verification_token',
        'email_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_verification_token_expires_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'role' => UserRole::class,
            'scope' => UserScope::class,
            'birthday' => 'date:Y-m-d',
            'application_status' => 'string',
        ];
    }

    /**
     * @return BelongsTo<Church, $this>
     */
    public function church(): BelongsTo
    {
        return $this->belongsTo(Church::class);
    }

    /**
     * @return BelongsTo<ChurchApplication, $this>
     */
    public function churchApplication(): BelongsTo
    {
        return $this->belongsTo(ChurchApplication::class);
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
     * @return BelongsToMany<Classe, $this, Pivot, 'pivot'>
     */
    public function classes(): BelongsToMany
    {
        return $this->belongsToMany(Classe::class, 'class_servant', 'user_id', 'class_id')
            ->withTimestamps();
    }

    /**
     * Classes this user leads as class secretary (أمين الفصل).
     *
     * Class secretary is a class-level responsibility, not a role: the user
     * keeps their existing role and only gains visibility of the classes
     * returned here.
     *
     * @return HasMany<Classe, $this>
     */
    public function secretaryClasses(): HasMany
    {
        return $this->hasMany(Classe::class, 'class_secretary_id');
    }

    /**
     * @return BelongsTo<QRInvite, $this>
     */
    public function invite(): BelongsTo
    {
        return $this->belongsTo(QRInvite::class, 'invite_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function servant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'servant_id');
    }

    /**
     * @return HasMany<User, $this>
     */
    public function assignedMembers(): HasMany
    {
        return $this->hasMany(User::class, 'servant_id');
    }

    /**
     * @return HasMany<User, $this>
     */
    public function servants(): HasMany
    {
        return $this->hasMany(User::class, 'created_by');
    }

    /**
     * @return HasMany<Attendance, $this>
     */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    /**
     * @return HasMany<Attendance, $this>
     */
    public function recordedAttendances(): HasMany
    {
        return $this->hasMany(Attendance::class, 'recorded_by');
    }

    /**
     * @return HasMany<Point, $this>
     */
    public function points(): HasMany
    {
        return $this->hasMany(Point::class);
    }

    /**
     * @return HasMany<QRInvite, $this>
     */
    public function createdQrInvites(): HasMany
    {
        return $this->hasMany(QRInvite::class, 'created_by');
    }

    /**
     * @return HasMany<QRInvite, $this>
     */
    public function usedQrInvites(): HasMany
    {
        return $this->hasMany(QRInvite::class, 'used_by');
    }

    /**
     * @return HasMany<DailySpiritualRecord, $this>
     */
    public function dailySpiritualRecords(): HasMany
    {
        return $this->hasMany(DailySpiritualRecord::class);
    }

    /**
     * @return array<int, int>|null
     */
    public function getServantClassIds(): ?array
    {
        if ($this->isServant()) {
            /** @var array<int, int> $classIds */
            $classIds = $this->classes()->pluck('classes.id')->toArray();

            // A class secretary keeps the `servant` role and gains no global
            // permission; the class they lead is simply added to the set of
            // classes they may read. This is the single place where the
            // class-secretary responsibility widens scope, and it widens it by
            // exactly one class (or the classes they were explicitly given).
            /** @var array<int, int> $secretaryClassIds */
            $secretaryClassIds = $this->secretaryClasses()->pluck('classes.id')->toArray();

            $classIds = array_values(array_unique([...$classIds, ...$secretaryClassIds]));

            if (! empty($classIds)) {
                return $classIds;
            }

            return $this->class_id ? [(int) $this->class_id] : null;
        }

        return null;
    }

    public function isPlatformAdmin(): bool
    {
        return $this->role === UserRole::PlatformAdmin;
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isAssistantGeneralSecretary(): bool
    {
        return $this->role === UserRole::AssistantGeneralSecretary;
    }

    public function isAssistantStageAdmin(): bool
    {
        return $this->role === UserRole::AssistantStageAdmin;
    }

    public function isLegacyAssistantAdmin(): bool
    {
        return $this->role === UserRole::AssistantAdmin;
    }

    public function isStageAdmin(): bool
    {
        return $this->role === UserRole::StageAdmin || $this->role === UserRole::StageSecretary;
    }

    public function isStageSecretary(): bool
    {
        return $this->role === UserRole::StageSecretary;
    }

    public function isMember(): bool
    {
        return $this->role === UserRole::Member;
    }

    public function isServant(): bool
    {
        return $this->role === UserRole::Servant;
    }

    public function isGeneralSecretary(): bool
    {
        return $this->role->isGeneralSecretary();
    }

    public function isAssistantAdmin(): bool
    {
        return $this->role === UserRole::AssistantAdmin;
    }

    /**
     * Effective organizational scope, derived from the role and active
     * assignments.
     *
     * The stored `scope` column is a denormalized annotation and is never
     * trusted for access decisions. Scope is derived from the user's role
     * and explicitly assigned permissions, which is the authoritative source
     * that the authorization system enforces.
     */
    public function getScope(): UserScope
    {
        $role = $this->role;

        // Platform admin has church-wide authority
        if ($role === UserRole::PlatformAdmin) {
            return UserScope::Church;
        }

        // Admin has church-wide authority
        if ($role === UserRole::Admin) {
            return UserScope::Church;
        }

        // Stage admin and stage secretary have stage scope
        // The role itself implies stage authority; stage_id is supplementary
        if ($role === UserRole::StageAdmin || $role === UserRole::StageSecretary) {
            return UserScope::Stage;
        }

        // Servant scope is always ClassScope
        if ($role === UserRole::Servant) {
            return UserScope::ClassScope;
        }

        // Member scope is Self
        if ($role === UserRole::Member) {
            return UserScope::Self;
        }

        // Assistant roles
        if ($role->isAssistant()) {
            // AssistantAdmin base scope is Church (assists Church Admin)
            if ($role === UserRole::AssistantAdmin) {
                return UserScope::Church;
            }

            // Check for active assistant assignment
            $assignment = $this->freshAssistantAssignment();

            if ($assignment !== null) {
                if ($assignment->assistant_type === UserRole::AssistantGeneralSecretary->value) {
                    return UserScope::Church;
                }

                if ($assignment->assistant_type === UserRole::AssistantStageAdmin->value) {
                    return $this->stage_id
                        ? UserScope::Stage
                        : UserScope::Self;
                }
            }

            // Without active assignment, use role base scope
            if ($role === UserRole::AssistantGeneralSecretary) {
                return UserScope::Self;
            }

            return UserScope::Self;
        }

        // Fallback to default scope
        return $role->defaultScope();
    }

    /**
     * The assistant assignments this user received.
     *
     * Kept as a real relation (not an ad-hoc query) so it can be eager loaded
     * and so the foreign key/local key pair is declared once.
     *
     * @return HasMany<AssistantAssignment, $this>
     */
    public function assistantAssignments(): HasMany
    {
        return $this->hasMany(AssistantAssignment::class, 'assistant_user_id');
    }

    /**
     * The assignments this user delegated to an assistant.
     *
     * @return HasMany<AssistantAssignment, $this>
     */
    public function delegatedAssignments(): HasMany
    {
        return $this->hasMany(AssistantAssignment::class, 'principal_user_id');
    }

    /**
     * The most recent active assistant assignment for this user.
     *
     * A legacy `assistant_admin` without a row here is deliberately inert: the
     * role value is preserved for data compatibility but grants no authority.
     *
     * @return HasOne<AssistantAssignment, $this>
     */
    public function assistantAssignment(): HasOne
    {
        return $this->hasOne(AssistantAssignment::class, 'assistant_user_id')
            ->where('assignment_status', 'active')
            ->latest('assigned_at');
    }

    public function freshAssistantAssignment(): ?AssistantAssignment
    {
        if ($this->getKey() === null) {
            return null;
        }

        return $this->assistantAssignment()->first();
    }

    public function hasActiveAssistantAssignment(): bool
    {
        return $this->freshAssistantAssignment() !== null;
    }

    /**
     * Whether this user holds an active Assistant General Secretary delegation.
     *
     * This is the only way a user with an assistant role inherits
     * General-Secretary-tier helpers; the role value alone is not enough.
     */
    public function isActiveAssistantGeneralSecretary(): bool
    {
        $assignment = $this->freshAssistantAssignment();

        return $this->role === UserRole::AssistantGeneralSecretary
            && $assignment !== null
            && $assignment->assistant_type === UserRole::AssistantGeneralSecretary->value;
    }

    /**
     * Whether this user holds an active Assistant Stage Admin delegation.
     */
    public function isActiveAssistantStageAdmin(): bool
    {
        $assignment = $this->freshAssistantAssignment();

        return $this->role === UserRole::AssistantStageAdmin
            && $assignment !== null
            && $assignment->assistant_type === UserRole::AssistantStageAdmin->value
            && $assignment->stage_id !== null;
    }

    /**
     * General-Secretary-tier helper used by policies and request classes.
     *
     * Historically this returned true for the legacy `assistant_admin` value,
     * which made every caller treat an assistant as a church administrator
     * without a principal or a delegated permission set. The legacy value now
     * grants nothing; only an explicit, active Assistant General Secretary
     * assignment reaches this tier.
     */
    public function isAdminOrAssistantAdmin(): bool
    {
        return $this->isAdmin() || $this->isActiveAssistantGeneralSecretary();
    }

    public function getTotalPointsAttribute(): int
    {
        if (isset($this->attributes['points_sum'])) {
            /** @var string|int|float $val */
            $val = $this->attributes['points_sum'];

            return (int) $val;
        }

        return (int) $this->points()->sum('points');
    }

    public function getAgeAttribute(): ?int
    {
        if (! $this->birthday) {
            return null;
        }

        return $this->birthday->age;
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeByRole($query, UserRole $role): Builder
    {
        return $query->where('role', $role->value);
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeActive($query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeByAttendanceQrToken($query, string $token): Builder
    {
        return $query->where('attendance_qr_token', $token);
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeByMemberId($query, string $memberId): Builder
    {
        return $query->where('member_id', $memberId);
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeSearch($query, string $term): Builder
    {
        return $query->where(function ($q) use ($term) {
            $q->where('name', 'like', "%{$term}%")
                ->orWhere('email', 'like', "%{$term}%")
                ->orWhere('phone', 'like', "%{$term}%")
                ->orWhere('member_id', 'like', "%{$term}%");
        });
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeByChurch($query, ?int $churchId = null): Builder
    {
        $churchId = $churchId ?? auth()->user()?->church_id;
        if ($churchId) {
            return $query->where('users.church_id', $churchId);
        }

        // Fail closed for an authenticated non-platform principal without a
        // church (audit AUD-0004): falling through to an unfiltered query
        // turned every `User::byChurch()` caller — the /users directory, the
        // attendance QR/member lookup, attendance history — into a
        // cross-tenant read. This mirrors ChurchScope, which already refuses
        // to resolve a church for such a principal. The platform admin keeps
        // its intentional global visibility, and unauthenticated contexts
        // (CLI, queue workers, seeders) resolve no principal and keep their
        // existing behavior.
        $actor = auth()->user();
        if ($actor !== null && ! $actor->isPlatformAdmin()) {
            return $query->whereRaw('1 = 0');
        }

        return $query;
    }

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeApproved($query): Builder
    {
        return $query->where('application_status', 'approved');
    }

    public function isApproved(): bool
    {
        return $this->application_status === 'approved';
    }

    public function isPending(): bool
    {
        return $this->application_status === 'pending';
    }

    public function isRejected(): bool
    {
        return $this->application_status === 'rejected';
    }

    /**
     * Redirect Laravel's password broker to the in-app notification.
     *
     * The broker's default implementation mails a token-bearing URL. This
     * project routes password resets through the admin-approved
     * PasswordResetRequest flow instead, so the queued mail is replaced by
     * the in-app notification and no reset token ever leaves the system.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function preferredLocale(): string
    {
        return 'en';
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new UserTenantScope);

        static::creating(function (User $user) {
            if (empty($user->attendance_qr_token)) {
                $user->attendance_qr_token = User::generateAttendanceQrToken();
            }
        });

        static::created(function (User $user) {
            if ($user->role === UserRole::Member && empty($user->member_id)) {
                $num = str_pad((string) $user->id, 6, '0', STR_PAD_LEFT);
                $memberId = 'MBR-'.$num;
                $user->forceFill(['member_id' => $memberId])->saveQuietly();
            }
        });
    }

    public static function generateAttendanceQrToken(): string
    {
        do {
            $token = Str::random(64);
        } while (
            static::withoutGlobalScope(UserTenantScope::class)
                ->where('attendance_qr_token', $token)
                ->exists()
        );

        return $token;
    }
}
