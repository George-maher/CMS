<?php

namespace App\Models;

use App\Enums\PermissionKey;
use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string|null $group
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Permission extends Model
{
    protected $fillable = [
        'key',
        'name',
        'group',
        'description',
    ];

    protected $casts = [
        'key' => 'string',
    ];

    /**
     * @return array<int, string>
     */
    public static function getPermissionsForRole(string $roleName): array
    {
        // Short TTL (1h) so a stale/empty mapping self-heals without an
        // operator having to clear the cache or re-run the PermissionSeeder.
        return Cache::remember("permissions_role_{$roleName}", 3600, function () use ($roleName) {
            $result = DB::table('role_permission as rp')
                ->join('permissions as p', 'rp.permission_key', '=', 'p.key')
                ->where('rp.role_name', $roleName)
                ->pluck('p.key')
                ->toArray();

            /** @var array<int, string> $result */
            return $result;
        });
    }

    /**
     * Whether the role_permission mapping has been seeded at all.
     * Used to fall back to defaults when deployments forget to run the seeder.
     */
    public static function rolePermissionsSeeded(): bool
    {
        return DB::table('role_permission')->exists();
    }

    public static function userHasPermission(User $user, string $permissionKey): bool
    {
        return in_array($permissionKey, self::permissionsForUser($user), true);
    }

    /**
     * The permission set a user actually holds.
     *
     * Role mapping alone is only valid for non-assistant roles. Assistant
     * authority is `delegable ceiling ∩ principal permissions ∩ delegated
     * permissions`; a legacy `assistant_admin` — or any assistant without an
     * active assignment — resolves to the empty set.
     *
     * @return array<int, string>
     */
    public static function permissionsForUser(User $user): array
    {
        if ($user->role->isAssistant()) {
            return self::permissionsForAssistant($user);
        }

        return self::permissionsForRole($user->role->value);
    }

    /**
     * @return array<int, string>
     */
    private static function permissionsForRole(string $roleName): array
    {
        /** @var array<int, string>|null $defaults */
        $defaults = self::defaultRolePermissions()[$roleName] ?? null;

        if (! self::rolePermissionsSeeded()) {
            return $defaults ?? [];
        }

        /** @var array<int, string> $mapped */
        $mapped = self::getPermissionsForRole($roleName);

        // Defensive fallback: a partially seeded database, a corrupt
        // role_permission->permissions join, or a stale empty cache would
        // otherwise lock every user of this role out of all permission-gated
        // routes. When the DB mapping resolves empty but the role has built-in
        // defaults, prefer the defaults — the next seed/boot repairs the DB.
        if ($mapped === [] && $defaults !== null) {
            self::clearCache();

            return $defaults;
        }

        return $mapped;
    }

    /**
     * Effective delegated permissions for an assistant user.
     *
     * @return array<int, string>
     */
    private static function permissionsForAssistant(User $user): array
    {
        $assignment = $user->freshAssistantAssignment();

        if ($assignment === null) {
            return [];
        }

        // The assignment type must agree with the user's role; a legacy
        // `assistant_admin` value can never impersonate a new assistant type.
        if ($assignment->assistant_type !== $user->role->value) {
            return [];
        }

        $delegated = $assignment->delegated_permissions;
        if (! is_array($delegated) || $delegated === []) {
            return [];
        }

        $delegatedKeys = array_values(array_filter($delegated, 'is_string'));

        $ceiling = self::delegablePermissionKeys(
            $assignment->assistant_type === UserRole::AssistantGeneralSecretary->value
                ? UserRole::AssistantGeneralSecretary
                : UserRole::AssistantStageAdmin,
        );

        $effective = array_values(array_intersect($delegatedKeys, $ceiling));

        // An assistant can never exceed the principal that appointed them.
        $principal = $assignment->principal;
        if (! $principal instanceof User) {
            return [];
        }

        $principalPermissions = self::permissionsForRole($principal->role->value);

        return array_values(array_intersect($effective, $principalPermissions));
    }

    public static function clearCache(): void
    {
        foreach (UserRole::cases() as $role) {
            Cache::forget("permissions_role_{$role->value}");
        }
    }

    /**
     * Derived from `PermissionKey`, so the enum is the only place a key is
     * written as a literal. `RouteAuthorizationCoverageTest` asserts the two
     * cannot drift.
     *
     * @return array<int, array{key: string, name: string, group: string|null}>
     */
    public static function defaultPermissions(): array
    {
        return array_map(
            static fn (PermissionKey $permission): array => [
                'key' => $permission->value,
                'name' => $permission->label(),
                'group' => $permission->group(),
            ],
            PermissionKey::cases(),
        );
    }

    /** @return array<string, array<int, string>> */
    public static function defaultRolePermissions(): array
    {
        return [
            // Platform admins operate only on /platform/* endpoints and must
            // never hold church-level permissions (manage_users, etc.). They
            // deliberately have NO entry here.
            UserRole::Admin->value => self::adminPermissionKeys(),
            // Assistant roles are deliberately absent: their authority comes
            // only from an active `assistant_assignments` row
            // (`Permission::permissionsForUser()`), never from the role value.
            // `AssistantAdmin` is retained as a data value only and therefore
            // maps to the empty set.
            UserRole::StageAdmin->value => array_values(array_diff(
                self::adminPermissionKeys(),
                self::keys(PermissionKey::ManageChurchSettings, PermissionKey::ManageAttendanceContexts),
            )),
            UserRole::StageSecretary->value => array_values(array_diff(
                self::adminPermissionKeys(),
                self::keys(PermissionKey::ManageChurchSettings, PermissionKey::ManageAttendanceContexts),
            )),
            UserRole::Servant->value => self::keys(
                PermissionKey::ViewUsers,
                PermissionKey::ViewEvents,
                PermissionKey::ManageEvents,
                PermissionKey::ManageEventRegistrations,
                PermissionKey::ViewEventReports,
                PermissionKey::ViewClassYears,
                PermissionKey::RecordAttendance,
                PermissionKey::ViewAttendance,
                PermissionKey::ManageInvites,
                PermissionKey::ViewInvites,
                PermissionKey::ViewFeedback,
                PermissionKey::ViewVerses,
                PermissionKey::ManageVerses,
                PermissionKey::ManageAttendanceContexts,
                PermissionKey::ViewPoints,
            ),
            UserRole::Member->value => self::keys(
                PermissionKey::ViewEvents,
                PermissionKey::ViewClassYears,
                PermissionKey::ViewAttendance,
                PermissionKey::ViewVerses,
                PermissionKey::ViewPoints,
                PermissionKey::SubmitFeedback,
            ),
        ];
    }

    /**
     * The ceiling of permissions a principal may delegate to an assistant type.
     *
     * The effective set is this ceiling ∩ the principal's own permissions ∩
     * the explicit `delegated_permissions` stored on the assignment.
     *
     * @return array<int, string>
     */
    public static function delegablePermissionKeys(UserRole $assistantRole): array
    {
        return $assistantRole === UserRole::AssistantGeneralSecretary
            ? self::adminPermissionKeys()
            : array_values(array_diff(
                self::adminPermissionKeys(),
                self::keys(PermissionKey::ManageChurchSettings, PermissionKey::ManageAttendanceContexts),
            ));
    }

    /**
     * @return array<int, string>
     */
    private static function adminPermissionKeys(): array
    {
        return self::keys(
            PermissionKey::ManageMembers,
            PermissionKey::ManageServants,
            PermissionKey::ManageUsers,
            PermissionKey::ViewUsers,
            PermissionKey::ManageEvents,
            PermissionKey::ViewEvents,
            PermissionKey::ManageEventRegistrations,
            PermissionKey::ManageEventPayments,
            PermissionKey::ViewEventReports,
            PermissionKey::ManageClassYears,
            PermissionKey::ViewClassYears,
            PermissionKey::ManageAttendance,
            PermissionKey::RecordAttendance,
            PermissionKey::ViewAttendance,
            PermissionKey::ManageInvites,
            PermissionKey::ViewInvites,
            PermissionKey::ManageFeedback,
            PermissionKey::ViewFeedback,
            PermissionKey::ManageVerses,
            PermissionKey::ViewVerses,
            PermissionKey::ManageAttendanceContexts,
            PermissionKey::ViewAnalytics,
            PermissionKey::ManageChurchSettings,
            PermissionKey::ManagePoints,
            PermissionKey::ViewPoints,
            PermissionKey::ManageMembershipRequests,
            PermissionKey::ViewMembershipRequests,
        );
    }

    /**
     * @return array<int, string>
     */
    private static function keys(PermissionKey ...$permissions): array
    {
        $keys = [];

        foreach ($permissions as $permission) {
            $keys[] = $permission->value;
        }

        return $keys;
    }
}
