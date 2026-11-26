<?php

namespace App\Models;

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
        $roleName = $user->role->value;
        /** @var array<int, string>|null $defaults */
        $defaults = self::defaultRolePermissions()[$roleName] ?? null;

        if (! self::rolePermissionsSeeded()) {
            return $defaults !== null && in_array($permissionKey, $defaults, true);
        }

        /** @var array<int, string> $mapped */
        $mapped = self::getPermissionsForRole($roleName);

        // Defensive fallback: a partially seeded database, a corrupt
        // role_permission→permissions join, or a stale empty cache would
        // otherwise lock every user of this role out of all permission-gated
        // routes. When the DB mapping resolves empty but the role has built-in
        // defaults, prefer the defaults — the next seed/boot repairs the DB.
        if ($mapped === [] && $defaults !== null) {
            self::clearCache();

            return in_array($permissionKey, $defaults, true);
        }

        return in_array($permissionKey, $mapped, true);
    }

    public static function clearCache(): void
    {
        foreach (UserRole::cases() as $role) {
            Cache::forget("permissions_role_{$role->value}");
        }
    }

    /** @return array<int, array{key: string, name: string, group: string|null}> */
    public static function defaultPermissions(): array
    {
        return [
            ['key' => 'manage_members', 'name' => 'Manage Members', 'group' => 'users'],
            ['key' => 'manage_servants', 'name' => 'Manage Servants', 'group' => 'users'],
            ['key' => 'manage_users', 'name' => 'Manage All Users', 'group' => 'users'],
            ['key' => 'view_users', 'name' => 'View Users', 'group' => 'users'],
            ['key' => 'manage_events', 'name' => 'Manage Events', 'group' => 'events'],
            ['key' => 'view_events', 'name' => 'View Events', 'group' => 'events'],
            ['key' => 'manage_event_registrations', 'name' => 'Manage Event Registrations', 'group' => 'events'],
            ['key' => 'manage_event_payments', 'name' => 'Manage Event Payments', 'group' => 'events'],
            ['key' => 'view_event_reports', 'name' => 'View Event Reports', 'group' => 'events'],
            ['key' => 'manage_class_years', 'name' => 'Manage Class Years', 'group' => 'classes'],
            ['key' => 'view_class_years', 'name' => 'View Class Years', 'group' => 'classes'],
            ['key' => 'manage_attendance', 'name' => 'Manage Attendance', 'group' => 'attendance'],
            ['key' => 'record_attendance', 'name' => 'Record Attendance', 'group' => 'attendance'],
            ['key' => 'view_attendance', 'name' => 'View Attendance', 'group' => 'attendance'],
            ['key' => 'manage_invites', 'name' => 'Manage Invites', 'group' => 'invites'],
            ['key' => 'view_invites', 'name' => 'View Invites', 'group' => 'invites'],
            ['key' => 'manage_feedback', 'name' => 'Manage Feedback', 'group' => 'feedback'],
            ['key' => 'view_feedback', 'name' => 'View Feedback', 'group' => 'feedback'],
            ['key' => 'manage_verses', 'name' => 'Manage Daily Verses', 'group' => 'verses'],
            ['key' => 'view_verses', 'name' => 'View Daily Verses', 'group' => 'verses'],
            ['key' => 'manage_attendance_contexts', 'name' => 'Manage Attendance Contexts', 'group' => 'attendance'],
            ['key' => 'view_analytics', 'name' => 'View Analytics', 'group' => 'analytics'],
            ['key' => 'manage_church_settings', 'name' => 'Manage Church Settings', 'group' => 'settings'],
            ['key' => 'manage_points', 'name' => 'Manage Points', 'group' => 'points'],
            ['key' => 'view_points', 'name' => 'View Points', 'group' => 'points'],
            ['key' => 'manage_membership_requests', 'name' => 'Manage Membership Requests', 'group' => 'users'],
            ['key' => 'view_membership_requests', 'name' => 'View Membership Requests', 'group' => 'users'],
            ['key' => 'submit_feedback', 'name' => 'Submit Feedback', 'group' => 'feedback'],
        ];
    }

    /** @return array<string, array<int, string>> */
    public static function defaultRolePermissions(): array
    {
        return [
            // Platform admins operate only on /platform/* endpoints and must
            // never hold church-level permissions (manage_users, etc.). They
            // deliberately have NO entry here.
            UserRole::Admin->value => self::adminPermissionKeys(),
            UserRole::AssistantAdmin->value => self::adminPermissionKeys(),
            UserRole::StageAdmin->value => array_values(array_diff(
                self::adminPermissionKeys(),
                ['manage_church_settings', 'manage_attendance_contexts'],
            )),
            UserRole::StageSecretary->value => array_values(array_diff(
                self::adminPermissionKeys(),
                ['manage_church_settings', 'manage_attendance_contexts'],
            )),
            UserRole::Servant->value => [
                'view_users',
                'view_events', 'manage_events',
                'manage_event_registrations', 'view_event_reports',
                'view_class_years',
                'record_attendance', 'view_attendance',
                'manage_invites', 'view_invites',
                'view_feedback',
                'view_verses', 'manage_verses',
                'manage_attendance_contexts',
                'view_points',
            ],
            UserRole::Member->value => [
                'view_events',
                'view_class_years',
                'view_attendance',
                'view_verses',
                'view_points',
                'submit_feedback',
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function adminPermissionKeys(): array
    {
        return [
            'manage_members', 'manage_servants', 'manage_users', 'view_users',
            'manage_events', 'view_events',
            'manage_event_registrations', 'manage_event_payments', 'view_event_reports',
            'manage_class_years', 'view_class_years',
            'manage_attendance', 'record_attendance', 'view_attendance',
            'manage_invites', 'view_invites',
            'manage_feedback', 'view_feedback',
            'manage_verses', 'view_verses',
            'manage_attendance_contexts',
            'view_analytics',
            'manage_church_settings',
            'manage_points', 'view_points',
            'manage_membership_requests', 'view_membership_requests',
        ];
    }
}
