<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a user's role is being written.
 *
 * Every role mutation carries a reason so the audit trail answers "who
 * changed which role, and under which flow" instead of showing a bare
 * `updated` diff. The reason also decides which authority matrix applies.
 */
enum RoleChangeReason: string
{
    /** A brand-new account created by redeeming a QR invitation. */
    case Registration = 'registration';

    /** A Platform Admin approving a church application (provisions the admin). */
    case ChurchApplicationApproval = 'church_application_approval';

    /** A General Secretary approving a membership request. */
    case MembershipApproval = 'membership_approval';

    /** An existing account claiming an invitation (narrowly allow-listed). */
    case InviteAcceptance = 'invite_acceptance';

    /** An explicit role-management action that increases authority. */
    case Promotion = 'promotion';

    /** An explicit role-management action that reduces authority. */
    case Demotion = 'demotion';

    /** A lateral change between roles of comparable authority. */
    case Correction = 'correction';

    public function label(): string
    {
        return match ($this) {
            self::Registration => 'Registration',
            self::ChurchApplicationApproval => 'Church application approval',
            self::MembershipApproval => 'Membership approval',
            self::InviteAcceptance => 'Invite acceptance',
            self::Promotion => 'Promotion',
            self::Demotion => 'Demotion',
            self::Correction => 'Correction',
        };
    }

    /**
     * Classify a role transition by authority rank.
     *
     * Equal ranks (e.g. `admin` <-> `assistant_admin` share the General
     * Secretary tier) are a correction, not a promotion or demotion.
     */
    public static function forTransition(UserRole $from, UserRole $to): self
    {
        return match ($to->authorityRank() <=> $from->authorityRank()) {
            1 => self::Promotion,
            -1 => self::Demotion,
            default => self::Correction,
        };
    }
}
