<?php

namespace App\Services;

use App\Contracts\QRInviteRepositoryInterface;
use App\Contracts\QRInviteServiceInterface;
use App\Enums\QRInvitePurpose;
use App\Enums\QRInviteType;
use App\Enums\RoleChangeReason;
use App\Enums\ServantAssignmentScope;
use App\Enums\UserRole;
use App\Exceptions\RoleChangeDeniedException;
use App\Models\Classe;
use App\Models\QRInvite;
use App\Models\Scopes\ChurchScope;
use App\Models\Scopes\UserTenantScope;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class QRInviteService implements QRInviteServiceInterface
{
    private const INVITE_EXPIRY_HOURS = 4;

    private const TOKEN_LENGTH = 64;

    public function __construct(
        private readonly QRInviteRepositoryInterface $qrInviteRepository,
        private readonly RoleAssignmentService $roleAssignment,
        private readonly AuthTokenService $authTokenService,
    ) {}

    /** @param array<string, mixed> $data */
    /** @return array<string, mixed> */
    public function createInvite(array $data, int $creatorId): array
    {
        /** @var string $typeValue */
        $typeValue = $data['type'];
        $type = QRInviteType::from($typeValue);

        /** @var User|null $creator */
        $creator = User::withoutGlobalScope(UserTenantScope::class)->find($creatorId);
        if ($creator === null) {
            throw ValidationException::withMessages([
                'created_by' => [__('invite.creator_not_found')],
            ]);
        }

        $isGeneralSecretary = $creator->isAdminOrAssistantAdmin();

        // Defense in depth: the controller already restricts this, but the
        // service must never mint a non-servant invite for the General
        // Secretary even if a future caller forgets the guard.
        if ($isGeneralSecretary) {
            if ($type !== QRInviteType::AdminToServantInvite) {
                throw ValidationException::withMessages([
                    'type' => [__('invite.general_secretary_servant_only')],
                ]);
            }

            if ($creator->church_id === null) {
                throw ValidationException::withMessages([
                    'church_id' => [__('invite.church_required')],
                ]);
            }
        }

        /** @var int|null $maxUsesInput */
        $maxUsesInput = $data['max_uses'] ?? null;
        $maxUses = $maxUsesInput !== null ? intval($maxUsesInput) : 1;
        /** @var int|null $expiresInHoursInput */
        $expiresInHoursInput = $data['expires_in_hours'] ?? null;
        $expiresInHours = $expiresInHoursInput !== null ? intval($expiresInHoursInput) : self::INVITE_EXPIRY_HOURS;
        /** @var string|null $contextId */
        $contextId = $data['attendance_context_id'] ?? null;
        $clientRequestInput = $data['client_request_id'] ?? null;
        $clientRequestId = is_string($clientRequestInput) && $clientRequestInput !== ''
            ? $clientRequestInput
            : null;

        /** @var int|null $classId */
        $classId = isset($data['class_id']) && is_numeric($data['class_id']) ? (int) $data['class_id'] : null;
        /** @var int|null $stageId */
        $stageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;

        $churchId = $creator->church_id !== null ? (int) $creator->church_id : null;

        /** @var QRInvitePurpose|null $purpose */
        $purpose = null;

        if ($isGeneralSecretary) {
            // Tenant and assignment mode come from the creator row only.
            $churchId = (int) $creator->church_id;

            if ($classId !== null) {
                throw ValidationException::withMessages([
                    'class_id' => [__('invite.general_secretary_no_class')],
                ]);
            }

            $resolvedStageId = $this->resolveInviteStage(null, $stageId, $churchId);

            if ($resolvedStageId !== null) {
                // A stage-bound General Secretary invitation creates a Stage
                // Admin or Stage Secretary for exactly that stage. The granted
                // role is derived here on the server from the validated
                // `stage_role` selector; the client never sends a purpose.
                $stageRole = isset($data['stage_role']) && is_string($data['stage_role'])
                    ? $data['stage_role']
                    : 'stage_admin';
                $purpose = $stageRole === 'stage_secretary'
                    ? QRInvitePurpose::StageSecretaryRegistration
                    : QRInvitePurpose::StageAdminRegistration;
                $servantAssignment = ServantAssignmentScope::StageAssignment;

                if ($maxUses !== 1) {
                    throw ValidationException::withMessages([
                        'max_uses' => [__('invite.stage_admin_single_use')],
                    ]);
                }
            } else {
                // No stage means an ordinary servant with no stage or class.
                $purpose = QRInvitePurpose::ServantRegistration;
                $servantAssignment = null;
            }
        } else {
            $resolvedStageId = $this->resolveInviteStage($classId, $stageId, $churchId);

            if ($type === QRInviteType::AdminToServantInvite) {
                // A non-General-Secretary servant invitation is only meaningful
                // when it points at the exact class the servant will work in.
                if ($classId === null) {
                    throw ValidationException::withMessages([
                        'class_id' => [__('invite.class_required')],
                    ]);
                }

                $purpose = QRInvitePurpose::ServantRegistration;
                $servantAssignment = ServantAssignmentScope::ClassAssignment;
            } else {
                $servantAssignment = null;
            }
        }

        $existingByKey = function () use ($creatorId, $clientRequestId): ?QRInvite {
            if ($clientRequestId === null) {
                return null;
            }

            return QRInvite::where('created_by', $creatorId)
                ->where('client_request_id', $clientRequestId)
                ->first();
        };

        // Fast path: an invite for this (creator, request key) already exists.
        // Its signature must match the requested one; otherwise the key is
        // being replayed for a different invitation and must be refused.
        $existing = $existingByKey();
        if ($existing) {
            $this->assertMatchingInviteSignature(
                $existing,
                $type,
                $purpose,
                $churchId,
                $classId,
                $resolvedStageId,
                $servantAssignment,
            );

            return [
                'invite' => $existing,
                'url' => $this->getInviteUrl($existing->token),
                'token' => $existing->token,
            ];
        }

        try {
            return DB::transaction(function () use ($type, $purpose, $creatorId, $contextId, $expiresInHours, $maxUses, $clientRequestId, $classId, $resolvedStageId, $churchId, $servantAssignment, $existingByKey) {
                $existing = $existingByKey();
                if ($existing) {
                    $this->assertMatchingInviteSignature(
                        $existing,
                        $type,
                        $purpose,
                        $churchId,
                        $classId,
                        $resolvedStageId,
                        $servantAssignment,
                    );

                    return [
                        'invite' => $existing,
                        'url' => $this->getInviteUrl($existing->token),
                        'token' => $existing->token,
                    ];
                }

                $token = Str::random(self::TOKEN_LENGTH);

                $invite = $this->qrInviteRepository->create([
                    'type' => $type,
                    'purpose' => $purpose,
                    'servant_assignment' => $servantAssignment,
                    'token' => $token,
                    'client_request_id' => $clientRequestId,
                    'created_by' => $creatorId,
                    'church_id' => $churchId,
                    'class_id' => $classId,
                    'stage_id' => $resolvedStageId,
                    'attendance_context_id' => $contextId,
                    'expires_at' => now()->addHours($expiresInHours),
                    'is_single_use' => $maxUses === 1,
                    'max_uses' => $maxUses,
                    'use_count' => 0,
                ]);

                Log::info('Invite created', [
                    'invite_id' => $invite->id,
                    'type' => $type->value,
                    'purpose' => $purpose?->value,
                    'servant_assignment' => $servantAssignment?->value,
                    'created_by' => $creatorId,
                    'stage_id' => $resolvedStageId,
                    'expires_at' => $invite->expires_at,
                ]);

                return [
                    'invite' => $invite,
                    'url' => $this->getInviteUrl($token),
                    'token' => $token,
                ];
            });
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent request already inserted the row for this
            // (created_by, client_request_id) key. Reuse it only when it
            // describes the same invitation.
            $existing = $existingByKey();
            if ($existing) {
                $this->assertMatchingInviteSignature(
                    $existing,
                    $type,
                    $purpose,
                    $churchId,
                    $classId,
                    $resolvedStageId,
                    $servantAssignment,
                );

                return [
                    'invite' => $existing,
                    'url' => $this->getInviteUrl($existing->token),
                    'token' => $existing->token,
                ];
            }

            throw $e;
        }
    }

    /**
     * Reject an idempotent retry whose stored invite no longer matches the
     * request. Without this check a replayed `client_request_id` could return a
     * previously created member invite to a General Secretary caller.
     */
    private function assertMatchingInviteSignature(
        QRInvite $existing,
        QRInviteType $type,
        ?QRInvitePurpose $purpose,
        ?int $churchId,
        ?int $classId,
        ?int $stageId,
        ?ServantAssignmentScope $servantAssignment,
    ): void {
        $existingChurchId = $existing->church_id !== null ? (int) $existing->church_id : null;
        $existingClassId = $existing->class_id !== null ? (int) $existing->class_id : null;
        $existingStageId = $existing->stage_id !== null ? (int) $existing->stage_id : null;

        $matches = $existing->type === $type
            && $existing->purpose === $purpose
            && $existingChurchId === $churchId
            && $existingClassId === $classId
            && $existingStageId === $stageId
            && $existing->servantAssignmentScope() === $servantAssignment;

        if (! $matches) {
            throw ValidationException::withMessages([
                'client_request_id' => [__('invite.idempotency_conflict')],
            ]);
        }
    }

    /**
     * Resolve the role an invitation grants and enforce its integrity.
     *
     * The role is derived exclusively from the persisted invitation. A Stage
     * Admin invitation additionally requires a valid stage, no class, the
     * stage-assignment marker, single use, and a creator that is still an
     * authorised church admin of the same church.
     *
     * @throws ValidationException
     */
    public function resolveInviteRole(QRInvite $invite, string $field = 'invite_token'): UserRole
    {
        $role = $invite->targetRole();

        if ($role === null) {
            throw ValidationException::withMessages([
                $field => [__('invite.role_mismatch')],
            ]);
        }

        if ($invite->isStageAdminRegistration()) {
            $this->assertStageAdminInviteIntegrity($invite, $field);
        }

        return $role;
    }

    /**
     * A Stage Admin invitation is only valid while every server-derived
     * precondition still holds. Live creator verification prevents an invite
     * minted by a since-demoted or foreign-church account from being redeemed.
     *
     * @throws ValidationException
     */
    private function assertStageAdminInviteIntegrity(QRInvite $invite, string $field): void
    {
        if ($invite->type !== QRInviteType::AdminToServantInvite
            || $invite->purpose !== QRInvitePurpose::StageAdminRegistration) {
            throw ValidationException::withMessages([
                $field => [__('invite.role_mismatch')],
            ]);
        }

        // Stage Admin is stage-scoped only: a class binding must never survive.
        if ($invite->class_id !== null) {
            throw ValidationException::withMessages([
                $field => [__('invite.class_mismatch')],
            ]);
        }

        if ($invite->stage_id === null) {
            throw ValidationException::withMessages([
                $field => [__('invite.stage_required')],
            ]);
        }

        if ($invite->servant_assignment !== ServantAssignmentScope::StageAssignment) {
            throw ValidationException::withMessages([
                $field => [__('invite.stage_admin_assignment_invalid')],
            ]);
        }

        if (! $invite->is_single_use || $invite->max_uses !== 1) {
            throw ValidationException::withMessages([
                $field => [__('invite.stage_admin_single_use')],
            ]);
        }

        $this->assertInviteStageBinding($invite, $field);

        /** @var User|null $creator */
        $creator = $invite->created_by !== null
            ? User::withoutGlobalScope(UserTenantScope::class)->find((int) $invite->created_by)
            : null;

        if ($creator === null
            || ! $creator->isAdminOrAssistantAdmin()
            || (int) $creator->church_id !== (int) $invite->church_id) {
            throw ValidationException::withMessages([
                $field => [__('invite.stage_admin_creator_invalid')],
            ]);
        }
    }

    /**
     * Resolve the stage an invitation is scoped to, preferring the stage of the
     * targeted class and falling back to an explicitly provided stage. A class
     * that falls outside the resolved stage (or another church) is rejected so
     * invitations can never leak across stage boundaries.
     */
    private function resolveInviteStage(?int $classId, ?int $stageId, ?int $churchId = null): ?int
    {
        if ($classId !== null) {
            $classe = Classe::withoutGlobalScope(ChurchScope::class)->where('id', $classId)->first();
            if ($classe === null) {
                throw ValidationException::withMessages([
                    'class_id' => [__('invite.class_not_found')],
                ]);
            }

            if ($churchId !== null && (int) $classe->church_id !== $churchId) {
                throw ValidationException::withMessages([
                    'class_id' => [__('invite.class_mismatch')],
                ]);
            }

            $classStageId = $classe->stage_id !== null ? (int) $classe->stage_id : null;
            if ($stageId !== null && $classStageId !== null && $classStageId !== $stageId) {
                throw ValidationException::withMessages([
                    'stage_id' => [__('invite.class_stage_mismatch')],
                ]);
            }

            return $classStageId ?? $stageId;
        }

        if ($stageId !== null && $churchId !== null) {
            /** @var Stage|null $stage */
            $stage = Stage::withoutGlobalScope(ChurchScope::class)->where('id', $stageId)->first();
            if ($stage === null || (int) $stage->church_id !== $churchId) {
                throw ValidationException::withMessages([
                    'stage_id' => [__('invite.stage_mismatch')],
                ]);
            }
        }

        return $stageId;
    }

    /** @return array<string, mixed> */
    public function validateToken(string $token): array
    {
        $invite = $this->qrInviteRepository->findByToken($token);

        if (! $invite) {
            throw ValidationException::withMessages([
                'token' => [__('invite.invalid_token')],
            ]);
        }

        if (! $invite->isValid()) {
            if ($invite->isExpired()) {
                throw ValidationException::withMessages([
                    'token' => [__('invite.expired')],
                ]);
            }
            if ($invite->is_revoked) {
                throw ValidationException::withMessages([
                    'token' => [__('invite.revoked')],
                ]);
            }
            if ($invite->max_uses !== null && $invite->use_count >= $invite->max_uses) {
                throw ValidationException::withMessages([
                    'token' => [__('invite.max_uses_reached')],
                ]);
            }
            if ($invite->isUsed()) {
                throw ValidationException::withMessages([
                    'token' => [__('invite.already_used')],
                ]);
            }
            throw ValidationException::withMessages([
                'token' => [__('invite.not_found')],
            ]);
        }

        return [
            'valid' => true,
            'invite' => $invite,
            'type' => $invite->type,
        ];
    }

    /** @return array<string, mixed> */
    public function validateTokenForRegistration(string $token): array
    {
        /** @var array{valid: bool, invite: QRInvite, type: QRInviteType} $validation */
        $validation = $this->validateToken($token);
        /** @var QRInvite $invite */
        $invite = $validation['invite'];

        // Fail before any account is created: role integrity (including a live
        // Stage Admin creator check) and the class binding are re-validated.
        $role = $this->resolveInviteRole($invite);
        $classe = $this->resolveInviteClass($invite);

        return [
            'valid' => true,
            'invite' => $invite,
            'type' => $invite->type,
            'role' => $role,
            'classe' => $classe,
        ];
    }

    /**
     * Resolve and validate the class bound to an invitation.
     *
     * The class is always read from the persisted invite row. A class that
     * does not exist, belongs to another church, or sits in another stage is
     * rejected — never silently replaced.
     *
     * @throws ValidationException
     */
    public function resolveInviteClass(QRInvite $invite, string $field = 'invite_token'): ?Classe
    {
        // A Stage Admin invitation is stage-only: it must never carry a class,
        // and its stage must belong to the invitation's church.
        if ($invite->isStageAdminRegistration()) {
            if ($invite->class_id !== null) {
                throw ValidationException::withMessages([
                    $field => [__('invite.class_mismatch')],
                ]);
            }

            $this->assertStageAdminInviteIntegrity($invite, $field);

            return null;
        }

        // Legacy stage-assigned servant invites are stage-only and must never
        // carry a class either.
        if ($invite->type === QRInviteType::AdminToServantInvite
            && $invite->purpose === null
            && $invite->servantAssignmentScope() === ServantAssignmentScope::StageAssignment) {
            if ($invite->class_id !== null) {
                throw ValidationException::withMessages([
                    $field => [__('invite.class_mismatch')],
                ]);
            }

            $this->assertInviteStageBinding($invite, $field);

            return null;
        }

        if ($invite->class_id === null) {
            if ($invite->requiresClass()) {
                // Legacy classless servant invites are ambiguous: never guess.
                throw ValidationException::withMessages([
                    $field => [__('invite.class_required')],
                ]);
            }

            // Explicit-purpose servant invites may intentionally have no class
            // (General Secretary stage-less flow); member invites historically
            // may have no class either.
            $this->assertInviteStageBinding($invite, $field);

            return null;
        }

        $classe = Classe::withoutGlobalScope(ChurchScope::class)
            ->where('id', (int) $invite->class_id)
            ->first();

        if ($classe === null) {
            throw ValidationException::withMessages([
                $field => [__('invite.class_not_found')],
            ]);
        }

        if ((int) $classe->church_id !== (int) $invite->church_id) {
            throw ValidationException::withMessages([
                $field => [__('invite.class_mismatch')],
            ]);
        }

        if ($invite->stage_id !== null && (int) $classe->stage_id !== (int) $invite->stage_id) {
            throw ValidationException::withMessages([
                $field => [__('invite.class_stage_mismatch')],
            ]);
        }

        $this->assertInviteStageBinding($invite, $field);

        return $classe;
    }

    /**
     * A stage stored on an invitation must exist and belong to the
     * invitation's own church. The stage is never taken from a request.
     *
     * @throws ValidationException
     */
    private function assertInviteStageBinding(QRInvite $invite, string $field): void
    {
        if ($invite->stage_id === null) {
            return;
        }

        /** @var Stage|null $stage */
        $stage = Stage::withoutGlobalScope(ChurchScope::class)
            ->where('id', (int) $invite->stage_id)
            ->first();

        if ($stage === null || (int) $stage->church_id !== (int) $invite->church_id) {
            throw ValidationException::withMessages([
                $field => [__('invite.stage_mismatch')],
            ]);
        }
    }

    /** @return array<string, mixed> */
    public function getInviteDetails(string $token): array
    {
        $invite = $this->qrInviteRepository->findByToken($token);

        if (! $invite) {
            throw ValidationException::withMessages([
                'token' => [__('invite.not_found')],
            ]);
        }

        // Public endpoint: the invite is authorized by its token, so relation and
        // class loads run unscoped but stay bound to the invite's own FKs/church.
        $unscope = static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class);
        $invite->load([
            'creator.classe' => $unscope,
            'creator.classe.stage' => $unscope,
            'classe' => $unscope,
            'classe.stage' => $unscope,
            'stage' => $unscope,
            'church' => $unscope,
        ]);
        $classesQuery = Classe::withoutGlobalScope(ChurchScope::class)
            ->where('church_id', $invite->church_id)
            ->select(['id', 'name', 'stage_id']);
        if ($invite->stage_id !== null) {
            // Only classes inside the invitation's stage are eligible.
            $classesQuery->where('stage_id', $invite->stage_id);
        }

        // A servant invitation (class-bound or stage-only) is assigned by the
        // invite and must never offer a manual picker. Member invitations keep
        // the legacy fallback list only when they have no bound class.
        $classes = ($invite->type === QRInviteType::AdminToServantInvite || $invite->class_id !== null)
            ? collect()
            : $classesQuery->orderBy('name')->get();

        // Member invitations that leave the class open (stage-only or fully
        // open) offer a stage picker. The token authorizes this church-scoped
        // list; the register endpoint re-validates every selection.
        $stages = ($invite->type === QRInviteType::ServantToMemberInvite
            && $invite->class_id === null
            && $invite->church_id !== null)
            ? Stage::withoutGlobalScope(ChurchScope::class)
                ->where('church_id', $invite->church_id)
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        // A Stage Admin invitation without a stage is structurally invalid, and
        // a stage that does not belong to the invite's church is invalid too.
        $stageInvalid = $invite->isStageAdminRegistration() && $invite->stage_id === null;
        if (! $stageInvalid && $invite->stage_id !== null) {
            $stageInvalid = $invite->stage === null
                || (int) $invite->stage->church_id !== (int) $invite->church_id;
        }

        $classErrorCode = null;
        $classErrorMessage = null;
        $targetRole = null;

        // Attendance QRs are not onboarding invites: they carry no target role
        // and must stay valid without one.
        if ($invite->type->isInvite()) {
            try {
                $targetRole = $this->resolveInviteRole($invite, 'invite');
            } catch (ValidationException $e) {
                $classErrorCode = $stageInvalid ? 'stage_invalid' : 'role_invalid';

                $errors = $e->errors();
                $messages = $errors['invite'] ?? [];
                $classErrorMessage = is_array($messages) && isset($messages[0]) && is_string($messages[0])
                    ? $messages[0]
                    : __('invite.role_mismatch');
            }
        }

        if ($classErrorCode === null) {
            try {
                $this->resolveInviteClass($invite, 'invite');
            } catch (ValidationException $e) {
                if ($stageInvalid) {
                    $classErrorCode = 'stage_invalid';
                } elseif ($invite->class_id === null) {
                    $classErrorCode = 'class_required';
                } else {
                    $classErrorCode = 'class_invalid';
                }

                $errors = $e->errors();
                $messages = $errors['invite'] ?? [];
                $classErrorMessage = is_array($messages) && isset($messages[0]) && is_string($messages[0])
                    ? $messages[0]
                    : __('invite.class_required');
            }
        }

        return [
            'valid' => $invite->isValid() && $classErrorCode === null,
            'invite' => $invite,
            'type' => $invite->type,
            'type_label' => $invite->type->label(),
            'purpose' => $invite->purpose?->value,
            'role' => $targetRole,
            'role_label' => $targetRole?->label(),
            'creator_name' => $invite->creator?->name,
            'creator_class_id' => $invite->creator?->classe?->id,
            'creator_class_name' => $invite->creator?->classe?->name,
            'church_id' => $invite->church_id,
            'church_name' => $invite->church?->name,
            'class_id' => $classErrorCode === null ? $invite->class_id : null,
            'class_name' => $classErrorCode === null ? $invite->classe?->name : null,
            'stage_id' => $classErrorCode === null ? $invite->stage_id : null,
            'stage_name' => $classErrorCode === null ? $invite->stage?->name : null,
            'classes' => $classes->toArray(),
            'stages' => $stages->toArray(),
            'error_code' => $classErrorCode,
            'error_message' => $classErrorMessage,
            'expires_at' => $invite->expires_at,
            'is_expired' => $invite->isExpired(),
            'is_used' => $invite->isUsed(),
            'is_revoked' => $invite->is_revoked,
        ];
    }

    /** @return array<string, mixed> */
    public function acceptInvite(string $token, int $userId): array
    {
        /** @var array{valid: bool, invite: QRInvite, type: QRInviteType} $validation */
        $validation = $this->validateToken($token);

        /** @var QRInvite $invite */
        $invite = $validation['invite'];
        // Fail early (before opening the transaction) if the invite cannot grant
        // a role at all; it is re-resolved on the locked row below.
        $this->resolveInviteRole($invite, 'invite');

        return DB::transaction(function () use ($invite, $userId) {
            // Unscoped lock fetch (invite already authorized by token); the
            // explicit church binding below is the cross-tenant guard.
            $freshInvite = QRInvite::withoutGlobalScope(ChurchScope::class)
                ->where('id', $invite->id)
                ->lockForUpdate()
                ->first();

            if (! $freshInvite || ! $freshInvite->isValid()) {
                $msg = $freshInvite && $freshInvite->max_uses !== null && $freshInvite->use_count >= $freshInvite->max_uses
                    ? __('invite.max_uses_reached')
                    : __('invite.already_used');
                throw ValidationException::withMessages([
                    'invite' => [$msg],
                ]);
            }

            // Re-resolve from the locked row: the role, stage and integrity
            // checks must reflect the invite as it exists inside the lock, not
            // a pre-transaction snapshot.
            $role = $this->resolveInviteRole($freshInvite, 'invite');

            $user = User::find($userId);
            if (! $user) {
                throw ValidationException::withMessages([
                    'user' => ['User not found.'],
                ]);
            }

            // Cross-tenant guard: an invite may only be accepted by a user of the
            // same church. The lock fetch above intentionally runs unscoped (the
            // invite is token-authorized), so this explicit binding is the
            // security boundary — fail-closed on any church mismatch.
            if ((int) $freshInvite->church_id !== (int) $user->church_id) {
                throw ValidationException::withMessages([
                    'invite' => [__('invite.church_mismatch')],
                ]);
            }

            if ($user->role === $role) {
                throw ValidationException::withMessages([
                    'invite' => ['You are already registered as a '.$role->label().'.'],
                ]);
            }

            // Role integrity. An invitation is an onboarding document, never a
            // role-management tool:
            //   - it may never rewrite an existing account downwards;
            //   - a Platform Admin account is untouchable from church flows;
            //   - the only self-service transition is `member -> servant`.
            // Anything else is an explicit role change performed by an
            // administrator through RoleAssignmentService.
            if ($user->role === UserRole::PlatformAdmin) {
                throw RoleChangeDeniedException::platformAdminImmutable();
            }

            if ($role->authorityRank() < $user->role->authorityRank()) {
                throw RoleChangeDeniedException::downgradeViaInvite();
            }

            if ($user->role !== UserRole::Member || $role !== UserRole::Servant) {
                throw RoleChangeDeniedException::inviteElevationForbidden();
            }

            // The class is derived from the validated invitation, never from
            // the browser. A servant invite without a usable class binding
            // fails here instead of guessing one.
            $classe = $this->resolveInviteClass($freshInvite, 'invite');

            $resolvedStageId = $freshInvite->stage_id !== null ? (int) $freshInvite->stage_id : null;
            if ($resolvedStageId === null && $classe?->stage_id !== null) {
                $resolvedStageId = (int) $classe->stage_id;
            }

            $placement = [
                'invite_id' => (int) $freshInvite->id,
                'stage_id' => $resolvedStageId,
            ];

            if ($classe !== null) {
                $placement['class_id'] = (int) $classe->id;
            }

            // The service re-validates authority, derives scope, invalidates
            // the auth cache and writes the `role_changed` audit record. A
            // refusal below throws before the invite is consumed or the
            // account's tokens are revoked.
            $user = $this->roleAssignment->assign(
                target: $user,
                newRole: $role,
                reason: RoleChangeReason::InviteAcceptance,
                actor: $user,
                placement: $placement,
            );

            // Attach the servant-class pivot for the exact class the invite
            // names. The (class_id, user_id) primary key plus
            // syncWithoutDetaching make this idempotent.
            if ($classe !== null) {
                $user->classes()->syncWithoutDetaching([(int) $classe->id]);
            }

            $used = $freshInvite->markAsUsed($userId);
            if (! $used) {
                throw ValidationException::withMessages([
                    'invite' => [__('invite.max_uses_reached')],
                ]);
            }

            $user->tokens()->delete();
            $this->authTokenService->revokeAllForUser((int) $user->id, 'invite_accepted');

            Log::info('Invite accepted — tokens revoked, re-login required', [
                'invite_id' => $freshInvite->id,
                'user_id' => $userId,
                'role' => $role->value,
            ]);

            $freshUser = $user->fresh();
            if (! $freshUser) {
                throw ValidationException::withMessages([
                    'user' => ['User not found after update.'],
                ]);
            }

            $freshUser->load([
                'classe' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
                'stage' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
                'servant',
            ]);

            return [
                'user' => $freshUser,
                'role' => $role,
                'message' => 'Role updated. Please log in again with your new permissions.',
            ];
        });
    }

    public function findById(int $id): ?QRInvite
    {
        return $this->qrInviteRepository->findById($id);
    }

    public function revokeInvite(int $id): bool
    {
        return $this->qrInviteRepository->revoke($id);
    }

    public function rotateInvite(int $id): QRInvite
    {
        return DB::transaction(function () use ($id): QRInvite {
            /** @var QRInvite|null $invite */
            $invite = QRInvite::query()->whereKey($id)->lockForUpdate()->first();
            if (! $invite) {
                throw ValidationException::withMessages([
                    'invite' => [__('invite.not_found')],
                ]);
            }

            $invite->update([
                'token' => Str::random(self::TOKEN_LENGTH),
                'expires_at' => now()->addHours(self::INVITE_EXPIRY_HOURS),
                'is_revoked' => false,
            ]);

            /** @var QRInvite $rotated */
            $rotated = $invite->fresh();
            if (! $rotated) {
                throw ValidationException::withMessages([
                    'invite' => ['The invite could not be rotated.'],
                ]);
            }

            Log::info('Invite token rotated', [
                'invite_id' => $rotated->id,
                'expires_at' => $rotated->expires_at,
            ]);

            return $rotated;
        });
    }

    public function getInviteUrl(string $token): string
    {
        /** @var string $frontendUrl */
        $frontendUrl = config('app.frontend_url');

        return $frontendUrl.'/invite/'.urlencode($token);
    }

    /** @param array<string, mixed> $filters */
    /** @return array<string, mixed> */
    public function listInvites(int $perPage = 15, array $filters = []): array
    {
        $paginator = $this->qrInviteRepository->paginate($perPage, $filters);

        return [
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }
}
