<?php

namespace App\Enums;

enum UserRole: string
{
    case PlatformAdmin = 'platform_admin';
    case Admin = 'admin';
    case AssistantGeneralSecretary = 'assistant_general_secretary';
    case AssistantStageAdmin = 'assistant_stage_admin';
    // AssistantAdmin is kept for backward compatibility with existing records
    // and should not be used in new code. New code should use either
    // AssistantGeneralSecretary or AssistantStageAdmin depending on the
    // intended assistant type.
    case AssistantAdmin = 'assistant_admin';
    case StageAdmin = 'stage_admin';
    case StageSecretary = 'stage_secretary';
    case Servant = 'servant';
    case Member = 'member';

    public function label(): string
    {
        return match ($this) {
            self::PlatformAdmin => 'Platform Admin',
            self::Admin => 'Church Admin',
            self::AssistantGeneralSecretary => 'Assistant General Secretary',
            self::AssistantStageAdmin => 'Assistant Stage Admin',
            self::AssistantAdmin => 'Assistant Admin',
            self::StageAdmin => 'Stage Admin',
            self::StageSecretary => 'Stage Secretary',
            self::Servant => 'Servant',
            self::Member => 'Member',
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        /** @var array<int, string> */
        return array_column(self::cases(), 'value');
    }

    /** @return array<int, self> */
    public static function adminRoles(): array
    {
        // Assistant roles are deliberately excluded: they are administration
        // *delegates*, never administrators in their own right. The legacy
        // `assistant_admin` value in particular must never be treated as one.
        return [self::Admin, self::StageAdmin];
    }

    /**
     * The "General Secretary" tier: church-wide administration.
     *
     * This is the single definition used by policies, services and the invite
     * flow. It is deliberately identical to `User::isAdmin()` so the two can
     * never drift.
     *
     * Note: Only the Admin role is a General Secretary. Assistant types
     * are not General Secretaries merely because of the assistant relationship.
     */
    public function isGeneralSecretary(): bool
    {
        return $this === self::Admin;
    }

    /**
     * Stage leadership: manages one stage, never the whole church.
     *
     * Note: Assistant types are NOT stage leadership, even if they assist a Stage Admin.
     */
    public function isStageLeadership(): bool
    {
        return $this === self::StageAdmin || $this === self::StageSecretary;
    }

    /**
     * Ordering of authority, used ONLY to detect a downgrade and to classify a
     * transition as promotion/demotion. It is never a grant: who may assign
     * which role is decided by an explicit matrix in RoleAssignmentService.
     *
     * Platform Admin sits outside the church hierarchy and ranks highest so a
     * church-level operation can never silently reduce it.
     *
     * Assistant types have lower authority rank than their principal, and
     * their rank reflects their delegated scope, not automatic promotion.
     */
    public function authorityRank(): int
    {
        return match ($this) {
            self::PlatformAdmin => 100,
            self::Admin => 60,
            self::AssistantGeneralSecretary => 55,
            self::AssistantStageAdmin => 50,
            self::AssistantAdmin => 55,
            self::StageAdmin => 40,
            self::StageSecretary => 35,
            self::Servant => 20,
            self::Member => 10,
        };
    }

    /**
     * The widest organizational scope the role may act with *on its own*.
     *
     * This is deliberately fail-closed for assistant roles: without an active
     * `assistant_assignments` row an assistant has no organizational scope at
     * all. `App\Services\ScopeResolver::getScope()` widens it only when the
     * assignment exists and is valid.
     *
     * The stored `scope` column is a denormalized annotation and is never
     * trusted for access decisions.
     */
    public function defaultScope(): UserScope
    {
        return match ($this) {
            self::PlatformAdmin,
            self::Admin => UserScope::Church,
            // Assistant roles derive their scope from the assignment, never
            // from the role value. Without one they are inert.
            self::AssistantGeneralSecretary,
            self::AssistantStageAdmin,
            self::AssistantAdmin => UserScope::Self,
            // Stage leadership never falls back to a class or personal scope.
            self::StageAdmin,
            self::StageSecretary => UserScope::Stage,
            self::Servant => UserScope::ClassScope,
            self::Member => UserScope::Self,
        };
    }

    /**
     * Check if this role is an assistant type.
     *
     * Returns the assistant type if the user has an assistant role,
     * null otherwise. This is useful for distinguishing between the two
     * assistant types when the role alone is not sufficient.
     *
     * @return string|null The assistant type key, or null if not an assistant role
     */
    public function assistantType(): ?string
    {
        return match ($this) {
            self::AssistantGeneralSecretary => 'assistant_general_secretary',
            self::AssistantStageAdmin => 'assistant_stage_admin',
            self::AssistantAdmin => 'legacy_assistant_admin',
            default => null,
        };
    }

    /**
     * Check if this role is any assistant type (including legacy).
     */
    public function isAssistant(): bool
    {
        return $this === self::AssistantGeneralSecretary
            || $this === self::AssistantStageAdmin
            || $this === self::AssistantAdmin;
    }

    /**
     * Check if this role is Assistant General Secretary.
     */
    public function isAssistantGeneralSecretary(): bool
    {
        return $this === self::AssistantGeneralSecretary;
    }

    /**
     * Check if this role is Assistant Stage Admin.
     */
    public function isAssistantStageAdmin(): bool
    {
        return $this === self::AssistantStageAdmin;
    }

    /**
     * Check if this role is the legacy AssistantAdmin.
     */
    public function isLegacyAssistantAdmin(): bool
    {
        return $this === self::AssistantAdmin;
    }
}
