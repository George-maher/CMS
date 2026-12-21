<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A role transition was refused by the authoritative role policy.
 *
 * This is a typed, expected failure (the client asked for something the actor
 * is not allowed to do), not a server error. It is rendered as a 4xx JSON
 * response carrying a stable machine code so the frontend can explain the
 * refusal instead of showing a generic error.
 */
final class RoleChangeDeniedException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 409,
    ) {
        parent::__construct($message);
    }

    public static function selfChange(): self
    {
        return new self(
            'ROLE_SELF_CHANGE_FORBIDDEN',
            __('role.self_change_forbidden'),
        );
    }

    public static function platformAdminImmutable(): self
    {
        return new self(
            'ROLE_PLATFORM_ADMIN_IMMUTABLE',
            __('role.platform_admin_immutable'),
            403,
        );
    }

    public static function notAuthorized(): self
    {
        return new self(
            'ROLE_CHANGE_FORBIDDEN',
            __('role.change_forbidden'),
            403,
        );
    }

    public static function downgradeViaInvite(): self
    {
        return new self(
            'ROLE_INVITE_DOWNGRADE_FORBIDDEN',
            __('role.invite_downgrade_forbidden'),
        );
    }

    public static function inviteElevationForbidden(): self
    {
        return new self(
            'ROLE_INVITE_ELEVATION_FORBIDDEN',
            __('role.invite_elevation_forbidden'),
        );
    }

    public static function lastGeneralSecretary(): self
    {
        return new self(
            'ROLE_LAST_GENERAL_SECRETARY',
            __('role.last_general_secretary'),
        );
    }

    public static function stageRequired(): self
    {
        return new self(
            'ROLE_STAGE_REQUIRED',
            __('role.stage_required'),
            422,
        );
    }

    public static function placementInvalid(): self
    {
        return new self(
            'ROLE_PLACEMENT_INVALID',
            __('role.placement_invalid'),
            422,
        );
    }
}
