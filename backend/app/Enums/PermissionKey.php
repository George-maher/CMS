<?php

namespace App\Enums;

/**
 * The canonical permission keys (CC-5).
 *
 * Before this enum, the 28 permission strings were duplicated as bare string
 * literals in `Permission::defaultPermissions()`, `Permission::defaultRolePermissions()`
 * and in the `permission:` middleware of `routes/api.php`. A typo in any one of
 * them failed silently: the route kept working for roles whose defaults were
 * also misspelled, and returned 403 for everyone else with no error anywhere.
 *
 * `RouteAuthorizationCoverageTest` now asserts that this enum, the
 * `permissions` table definition and every route-level `permission:` argument
 * agree, so a string that is not a case here cannot reach production.
 */
enum PermissionKey: string
{
    case ManageMembers = 'manage_members';
    case ManageServants = 'manage_servants';
    case ManageUsers = 'manage_users';
    case ViewUsers = 'view_users';
    case ManageEvents = 'manage_events';
    case ViewEvents = 'view_events';
    case ManageEventRegistrations = 'manage_event_registrations';
    case ManageEventPayments = 'manage_event_payments';
    case ViewEventReports = 'view_event_reports';
    case ManageClassYears = 'manage_class_years';
    case ViewClassYears = 'view_class_years';
    case ManageAttendance = 'manage_attendance';
    case RecordAttendance = 'record_attendance';
    case ViewAttendance = 'view_attendance';
    case ManageInvites = 'manage_invites';
    case ViewInvites = 'view_invites';
    case ManageFeedback = 'manage_feedback';
    case ViewFeedback = 'view_feedback';
    case ManageVerses = 'manage_verses';
    case ViewVerses = 'view_verses';
    case ManageAttendanceContexts = 'manage_attendance_contexts';
    case ViewAnalytics = 'view_analytics';
    case ManageChurchSettings = 'manage_church_settings';
    case ManagePoints = 'manage_points';
    case ViewPoints = 'view_points';
    case ManageMembershipRequests = 'manage_membership_requests';
    case ViewMembershipRequests = 'view_membership_requests';
    case SubmitFeedback = 'submit_feedback';

    public function label(): string
    {
        return match ($this) {
            self::ManageMembers => 'Manage Members',
            self::ManageServants => 'Manage Servants',
            self::ManageUsers => 'Manage All Users',
            self::ViewUsers => 'View Users',
            self::ManageEvents => 'Manage Events',
            self::ViewEvents => 'View Events',
            self::ManageEventRegistrations => 'Manage Event Registrations',
            self::ManageEventPayments => 'Manage Event Payments',
            self::ViewEventReports => 'View Event Reports',
            self::ManageClassYears => 'Manage Class Years',
            self::ViewClassYears => 'View Class Years',
            self::ManageAttendance => 'Manage Attendance',
            self::RecordAttendance => 'Record Attendance',
            self::ViewAttendance => 'View Attendance',
            self::ManageInvites => 'Manage Invites',
            self::ViewInvites => 'View Invites',
            self::ManageFeedback => 'Manage Feedback',
            self::ViewFeedback => 'View Feedback',
            self::ManageVerses => 'Manage Daily Verses',
            self::ViewVerses => 'View Daily Verses',
            self::ManageAttendanceContexts => 'Manage Attendance Contexts',
            self::ViewAnalytics => 'View Analytics',
            self::ManageChurchSettings => 'Manage Church Settings',
            self::ManagePoints => 'Manage Points',
            self::ViewPoints => 'View Points',
            self::ManageMembershipRequests => 'Manage Membership Requests',
            self::ViewMembershipRequests => 'View Membership Requests',
            self::SubmitFeedback => 'Submit Feedback',
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::ManageMembers,
            self::ManageServants,
            self::ManageUsers,
            self::ViewUsers,
            self::ManageMembershipRequests,
            self::ViewMembershipRequests => 'users',
            self::ManageEvents,
            self::ViewEvents,
            self::ManageEventRegistrations,
            self::ManageEventPayments,
            self::ViewEventReports => 'events',
            self::ManageClassYears,
            self::ViewClassYears => 'classes',
            self::ManageAttendance,
            self::RecordAttendance,
            self::ViewAttendance,
            self::ManageAttendanceContexts => 'attendance',
            self::ManageInvites,
            self::ViewInvites => 'invites',
            self::ManageFeedback,
            self::ViewFeedback,
            self::SubmitFeedback => 'feedback',
            self::ManageVerses,
            self::ViewVerses => 'verses',
            self::ViewAnalytics => 'analytics',
            self::ManageChurchSettings => 'settings',
            self::ManagePoints,
            self::ViewPoints => 'points',
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(
            static fn (self $permission): string => $permission->value,
            self::cases(),
        );
    }
}
