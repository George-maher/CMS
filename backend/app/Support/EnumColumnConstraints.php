<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\EventAttendanceStatus;
use App\Enums\EventPaymentMethod;
use App\Enums\EventPaymentStatus;
use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\FeedbackCategory;
use App\Enums\PasswordResetRequestStatus;
use App\Enums\PointType;
use App\Enums\ProfileUpdateRequestStatus;
use App\Enums\QRInvitePurpose;
use App\Enums\QRInviteType;
use App\Enums\RegistrationStatus;
use App\Enums\ServantAssignmentScope;
use App\Enums\UserRole;
use App\Enums\UserScope;
use BackedEnum;

/**
 * The database-level backstop for enum-like columns (audit `D-5`).
 *
 * Application code casts these columns to PHP enums on read, but nothing
 * stopped a raw insert, a seeder, a queued job, or a service bug from writing a
 * value the enum can never represent. That row then breaks at cast time, far
 * from the write that caused it. `2026_12_01_000001_add_enum_check_constraints`
 * turns the same list into real database constraints.
 *
 * ## `CHECKS` is a snapshot, not configuration
 *
 * The allowed values are written as literals on purpose. A migration must be
 * immutable: if it read `UserRole::cases()` at run time, adding an enum case
 * would retroactively change what an old migration did, and an already-migrated
 * database would keep the old constraint anyway.
 *
 * The cost of that choice is that the snapshot can drift from the enums.
 * `tests/Feature/EnumColumnConstraintTest.php` closes that gap:
 *
 *  - `COLUMN_ENUMS` is compared against the enum cases, so adding a case fails
 *    CI until `CHECKS` is updated;
 *  - the model `$casts` are scanned, so adding an enum cast without a matching
 *    entry fails CI as well;
 *  - the database is probed with every allowed value and with an invalid one,
 *    so a constraint that is declared but not installed fails CI.
 *
 * When you add an enum case, update `CHECKS` **and** add a migration that drops
 * and re-adds the affected constraint — editing this file does not change any
 * database that has already run the migration.
 */
final class EnumColumnConstraints
{
    /**
     * Columns whose domain is a string constant rather than a PHP enum.
     *
     * `users.application_status` gates login and `church_applications.status`
     * gates approval; both are written from several places, which is exactly
     * why a typo here is worth rejecting at the database.
     *
     * @var array<int, string>
     */
    public const APPLICATION_STATUS = ['pending', 'approved', 'rejected'];

    /**
     * table => column => every value the column may hold.
     *
     * @var array<string, array<string, array<int, string>>>
     */
    public const CHECKS = [
        'users' => [
            'role' => ['platform_admin', 'admin', 'assistant_general_secretary', 'assistant_stage_admin', 'assistant_admin', 'stage_admin', 'stage_secretary', 'servant', 'member'],
            'scope' => ['church', 'stage', 'class', 'self'],
            'application_status' => self::APPLICATION_STATUS,
        ],
        'church_applications' => [
            'status' => self::APPLICATION_STATUS,
        ],
        'events' => [
            'type' => ['service', 'conference', 'trip', 'meeting', 'other'],
            'status' => ['draft', 'open', 'closed', 'completed', 'cancelled'],
        ],
        'event_registrations' => [
            'status' => ['pending', 'confirmed', 'cancelled', 'waitlisted', 'approved', 'rejected', 'booked', 'not_reserved', 'thinking'],
            'payment_status' => ['unpaid', 'partially_paid', 'paid', 'refunded'],
            'attendance_status' => ['not_checked_in', 'checked_in', 'absent'],
        ],
        'event_payments' => [
            'method' => ['cash', 'bank_transfer', 'other'],
        ],
        'feedback' => [
            'category' => ['complaint', 'suggestion', 'other'],
        ],
        'points' => [
            'type' => ['attendance', 'bonus', 'adjustment'],
        ],
        'qr_invites' => [
            'type' => ['admin_to_servant_invite', 'servant_to_member_invite', 'attendance_qr'],
            'purpose' => ['stage_admin_registration', 'stage_secretary_registration', 'servant_registration'],
            'servant_assignment' => ['class', 'stage'],
        ],
        'profile_update_requests' => [
            'status' => ['pending', 'approved', 'rejected'],
        ],
        'password_reset_requests' => [
            'status' => ['pending', 'approved', 'rejected', 'completed'],
        ],
    ];

    /**
     * Which enum each enum-backed column must track.
     *
     * Columns constrained above but absent here are validated against
     * `APPLICATION_STATUS` instead (see the docblock).
     *
     * @var array<string, array<string, class-string<BackedEnum>>>
     */
    public const COLUMN_ENUMS = [
        'users' => [
            'role' => UserRole::class,
            'scope' => UserScope::class,
        ],
        'events' => [
            'type' => EventType::class,
            'status' => EventStatus::class,
        ],
        'event_registrations' => [
            'status' => RegistrationStatus::class,
            'payment_status' => EventPaymentStatus::class,
            'attendance_status' => EventAttendanceStatus::class,
        ],
        'event_payments' => [
            'method' => EventPaymentMethod::class,
        ],
        'feedback' => [
            'category' => FeedbackCategory::class,
        ],
        'points' => [
            'type' => PointType::class,
        ],
        'qr_invites' => [
            'type' => QRInviteType::class,
            'purpose' => QRInvitePurpose::class,
            'servant_assignment' => ServantAssignmentScope::class,
        ],
        'profile_update_requests' => [
            'status' => ProfileUpdateRequestStatus::class,
        ],
        'password_reset_requests' => [
            'status' => PasswordResetRequestStatus::class,
        ],
    ];

    /**
     * Every constrained column as `table.column`.
     *
     * @return array<int, string>
     */
    public static function keys(): array
    {
        $keys = [];

        foreach (self::CHECKS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                $keys[] = $table.'.'.$column;
            }
        }

        return $keys;
    }
}
