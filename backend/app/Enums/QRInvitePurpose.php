<?php

namespace App\Enums;

/**
 * Explicit registration purpose of a servant QR invitation.
 *
 * The purpose is always derived and persisted by the server when the invite is
 * created. A NULL purpose marks a legacy row: those rows keep their historical
 * behaviour (class-bound servant or member) and are never reinterpreted as a
 * Stage Admin invitation.
 */
enum QRInvitePurpose: string
{
    /** A General Secretary invite with a stage; creates a stage-scoped Stage Admin. */
    case StageAdminRegistration = 'stage_admin_registration';

    /** A General Secretary invite that creates a Stage Secretary for the selected stage. */
    case StageSecretaryRegistration = 'stage_secretary_registration';

    /** A regular servant invite (General Secretary without stage, or a class-bound invite). */
    case ServantRegistration = 'servant_registration';

    public function targetRole(): UserRole
    {
        return match ($this) {
            self::StageAdminRegistration => UserRole::StageAdmin,
            self::StageSecretaryRegistration => UserRole::StageSecretary,
            self::ServantRegistration => UserRole::Servant,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::StageAdminRegistration => 'Stage Admin registration',
            self::StageSecretaryRegistration => 'Stage Secretary registration',
            self::ServantRegistration => 'Servant registration',
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
