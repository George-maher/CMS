<?php

namespace App\Enums;

/**
 * How a servant invitation assigns the new servant after registration.
 *
 * General Secretary invites (`admin` / `assistant_admin`) are stage-only: the
 * servant joins the invitation's church and optional stage and receives no
 * class membership. Stage Admin invites keep the existing class-binding
 * workflow. The explicit value also distinguishes new stage invites from
 * legacy classless servant invites, which must never be assumed to be valid.
 */
enum ServantAssignmentScope: string
{
    case ClassAssignment = 'class';
    case StageAssignment = 'stage';

    public function label(): string
    {
        return match ($this) {
            self::ClassAssignment => 'Class assignment',
            self::StageAssignment => 'Stage assignment',
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
