<?php

namespace App\Http\Controllers\Api;

use App\Contracts\QRInviteServiceInterface;
use App\Contracts\ScopeResolverInterface;
use App\Enums\QRInviteType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateQRInviteRequest;
use App\Http\Resources\QRInviteResource;
use App\Http\Resources\UserResource;
use App\Models\AttendanceContext;
use App\Models\Classe;
use App\Models\QRInvite;
use App\Models\Scopes\ChurchScope;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class QRInviteController extends Controller
{
    public function __construct(
        private readonly QRInviteServiceInterface $qrInviteService,
        private readonly ScopeResolverInterface $scopeResolver,
    ) {}

    public function store(CreateQRInviteRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var string $typeValue */
        $typeValue = $request->validated()['type'];
        $type = QRInviteType::from($typeValue);

        if (! in_array($type->value, $this->allowedInviteTypesFor($user), true)) {
            throw ValidationException::withMessages([
                'type' => [$this->inviteTypeRestrictionMessage($user)],
            ]);
        }

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        if ($user->isAdminOrAssistantAdmin()) {
            // General Secretary: servant registration only, scoped to their own
            // church and never class-bound. Selecting a stage makes the invitee
            // a Stage Admin for exactly that stage; leaving it empty creates an
            // ordinary servant. Both are derived server-side by the service.
            if ($type !== QRInviteType::AdminToServantInvite) {
                throw ValidationException::withMessages([
                    'type' => [__('invite.general_secretary_servant_only')],
                ]);
            }

            if (isset($data['class_id'])) {
                throw ValidationException::withMessages([
                    'class_id' => [__('invite.general_secretary_no_class')],
                ]);
            }

            if ($user->church_id === null) {
                throw ValidationException::withMessages([
                    'church_id' => [__('invite.church_required')],
                ]);
            }

            // Tenant, purpose and assignment mode are server-derived; never
            // trusted from the client. `validated()` cannot contain these (they
            // are prohibited) but assigning them explicitly keeps the invariant
            // independent of the FormRequest. The service derives the purpose
            // from whether a stage was selected.
            $data['church_id'] = (int) $user->church_id;
            $data['class_id'] = null;

            /** @var int|null $stageId */
            $stageId = isset($data['stage_id']) && is_numeric($data['stage_id']) ? (int) $data['stage_id'] : null;
            if ($stageId !== null) {
                /** @var Stage|null $stage */
                $stage = Stage::withoutGlobalScope(ChurchScope::class)
                    ->where('id', $stageId)
                    ->where('church_id', $user->church_id)
                    ->first();

                if ($stage === null) {
                    throw ValidationException::withMessages([
                        'stage_id' => [__('invite.stage_mismatch')],
                    ]);
                }

                $stageId = (int) $stage->id;
            }
            $data['stage_id'] = $stageId;
        } else {
            if (! $user->isPlatformAdmin()) {
                // The stage is derived server-side from the authenticated user's
                // scope. Any client-supplied stage_id is ignored for stage-scoped
                // roles, and the class (if any) must belong to that scope as well.
                /** @var int|null $stageId */
                $stageId = $this->scopeResolver->userStageId($user);
                if ($stageId === null) {
                    throw ValidationException::withMessages([
                        'stage_id' => [__('invite.stage_required')],
                    ]);
                }
                $data['stage_id'] = $stageId;

                /** @var int|null $classId */
                $classId = isset($data['class_id']) && is_numeric($data['class_id']) ? (int) $data['class_id'] : null;
                if ($classId !== null) {
                    $allowedClasses = $this->scopeResolver->allowedClassIds($user);
                    if ($allowedClasses === null || ! in_array($classId, $allowedClasses, true)) {
                        throw ValidationException::withMessages([
                            'class_id' => [__('invite.class_stage_mismatch')],
                        ]);
                    }
                }
            }

            // Every non-General-Secretary servant invitation must name the exact
            // class the servant will be assigned to. The FormRequest enforces
            // this too; this guard keeps the rule true for any caller that
            // bypasses it.
            if ($type === QRInviteType::AdminToServantInvite) {
                /** @var int|null $servantClassId */
                $servantClassId = isset($data['class_id']) && is_numeric($data['class_id']) ? (int) $data['class_id'] : null;
                if ($servantClassId === null) {
                    throw ValidationException::withMessages([
                        'class_id' => [__('invite.class_required')],
                    ]);
                }
            }
        }

        /** @var int $creatorId */
        $creatorId = $user->id;
        /** @var array{invite: QRInvite, url: string} $result */
        $result = $this->qrInviteService->createInvite(
            data: $data,
            creatorId: $creatorId,
        );

        return response()->json([
            'message' => 'QR invite created successfully.',
            'data' => [
                'invite' => new QRInviteResource($result['invite']),
                'url' => $result['url'],
            ],
        ], 201);
    }

    public function validateToken(string $token): JsonResponse
    {
        /** @var array{valid: bool, invite: QRInvite, type: QRInviteType} $result */
        $result = $this->qrInviteService->validateToken($token);
        $invite = $result['invite'];

        // Public, unauthenticated endpoint: the invite is authorized by its token.
        // Relation/class loads run unscoped but stay bound to the invite's own
        // FKs and church so foreign-church data can never be selected.
        $unscope = static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class);
        $invite->load([
            'stage' => $unscope,
            'classe' => $unscope,
            'classe.stage' => $unscope,
            'church' => $unscope,
        ]);
        // A bound class means the invitee has nothing to choose. Only the
        // legacy member flow without a class may receive a candidate list.
        $includeClasses = $invite->type === QRInviteType::ServantToMemberInvite && $invite->class_id === null;
        $classesQuery = Classe::withoutGlobalScope(ChurchScope::class)
            ->where('church_id', $invite->church_id);
        if ($invite->stage_id !== null) {
            // Only classes inside the invitation's stage are selectable.
            $classesQuery->where('stage_id', $invite->stage_id);
        }
        $classes = $includeClasses
            ? $classesQuery->orderBy('name')->get(['id', 'name', 'stage_id'])
            : collect();

        // Church-scoped stage list for the dependent stage/class picker. The
        // token authorizes it; the register endpoint re-validates every value.
        $stages = ($includeClasses && $invite->church_id !== null)
            ? Stage::withoutGlobalScope(ChurchScope::class)
                ->where('church_id', $invite->church_id)
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        $classErrorCode = null;
        $role = null;

        // Role integrity is part of invite validity: a Stage Admin invitation
        // whose stage, assignment marker, single-use flag or live creator no
        // longer holds must not be offered to the invitee. Attendance QRs are
        // not onboarding invites and have no target role, so they skip this.
        if ($invite->type->isInvite()) {
            try {
                $role = $this->qrInviteService->resolveInviteRole($invite);
            } catch (ValidationException $e) {
                $classErrorCode = $invite->isStageAdminRegistration() && $invite->stage_id === null
                    ? 'stage_invalid'
                    : 'role_invalid';
            }
        }

        if ($classErrorCode === null && $invite->requiresClass() && $invite->class_id === null) {
            // Legacy classless servant invites are ambiguous and must never be
            // silently treated as stage invitations.
            $classErrorCode = 'class_required';
        } elseif ($classErrorCode === null && $invite->class_id !== null && (
            $invite->classe === null
            || (int) $invite->classe->church_id !== (int) $invite->church_id
            || ($invite->stage_id !== null && (int) $invite->classe->stage_id !== (int) $invite->stage_id)
            || $invite->isStageAssignedServantInvite()
        )) {
            $classErrorCode = 'class_invalid';
        }

        // A stage carried by the invitation must belong to the invitation's own
        // church. This is a data-integrity guard, not a client-trusted value.
        if ($classErrorCode === null && $invite->stage_id !== null) {
            if ($invite->stage === null || (int) $invite->stage->church_id !== (int) $invite->church_id) {
                $classErrorCode = 'stage_invalid';
            }
        }

        // Resolve the attendance context explicitly, bound to the invite's
        // church: a foreign-church context id (data anomaly) resolves to null.
        $attendanceContext = null;
        if ($invite->attendance_context_id !== null) {
            $attendanceContext = AttendanceContext::withoutGlobalScope(ChurchScope::class)
                ->where('id', $invite->attendance_context_id)
                ->where('church_id', $invite->church_id)
                ->first();
        }
        $invite->setRelation('attendanceContext', $attendanceContext);

        $data = [
            'valid' => $result['valid'] && $classErrorCode === null,
            'type' => $result['type']->value,
            'purpose' => $invite->purpose?->value,
            'role' => $role?->value,
            'role_label' => $role?->label(),
            'invite' => new QRInviteResource($invite),
            'church_id' => $invite->church_id,
            'church_name' => $invite->church?->name,
            'class_id' => $invite->class_id,
            'class_name' => $invite->classe?->name,
            'error_code' => $classErrorCode,
            'stage_id' => $invite->stage_id,
            'stage_name' => $invite->stage?->name,
            'classes' => $classes->toArray(),
            'stages' => $stages->toArray(),
            'attendance_context_id' => $attendanceContext?->id,
            'attendance_context' => $attendanceContext ? [
                'id' => $attendanceContext->id,
                'name' => $attendanceContext->name,
                'slug' => $attendanceContext->slug,
            ] : null,
        ];

        if ($result['type'] === QRInviteType::ServantToMemberInvite) {
            $invite->load(['creator.classe' => $unscope]);
            $data['creator_class_id'] = $invite->creator?->classe?->id;
            $data['creator_class_name'] = $invite->creator?->classe?->name;
        }

        return response()->json([
            'data' => $data,
        ]);
    }

    public function details(string $token): JsonResponse
    {
        /** @var array{valid: bool, invite: QRInvite, type: QRInviteType, type_label: string, purpose: string|null, role: UserRole|null, role_label: string|null, creator_name: string|null, creator_class_id: int|null, creator_class_name: string|null, class_id: int|null, class_name: string|null, stage_id: int|null, stage_name: string|null, classes: array<int, array<string, mixed>>, stages: array<int, array<string, mixed>>, error_code: string|null, error_message: string|null, expires_at: mixed, is_expired: bool, is_used: bool, is_revoked: bool} $result */
        $result = $this->qrInviteService->getInviteDetails($token);

        /** @var QRInvite $invite */
        $invite = $result['invite'];

        return response()->json([
            'data' => [
                'valid' => $result['valid'],
                'type' => $result['type']->value,
                'type_label' => $result['type_label'],
                'purpose' => $result['purpose'] ?? null,
                'role' => $result['role']?->value,
                'role_label' => $result['role_label'] ?? null,
                'creator_name' => $result['creator_name'] ?? null,
                'creator_class_id' => $result['creator_class_id'] ?? null,
                'creator_class_name' => $result['creator_class_name'] ?? null,
                'church_id' => $result['church_id'] ?? null,
                'church_name' => $result['church_name'] ?? null,
                'class_id' => $result['class_id'] ?? null,
                'class_name' => $result['class_name'] ?? null,
                'error_code' => $result['error_code'] ?? null,
                'error_message' => $result['error_message'] ?? null,
                'stage_id' => $result['stage_id'],
                'stage_name' => $result['stage_name'],
                'classes' => $result['classes'] ?? [],
                'stages' => $result['stages'] ?? [],
                'expires_at' => $result['expires_at'] ?? null,
                'is_expired' => $result['is_expired'] ?? false,
                'is_used' => $result['is_used'] ?? false,
                'is_revoked' => $result['is_revoked'] ?? false,
                'use_count' => $invite->use_count,
                'max_uses' => $invite->max_uses,
                'remaining_uses' => $invite->max_uses !== null
                    ? max(0, $invite->max_uses - $invite->use_count)
                    : null,
                'usage_label' => $invite->max_uses
                    ? ($invite->use_count.' / '.$invite->max_uses)
                    : null,
                // used_by_users (names/phones roster) is intentionally omitted:
                // this endpoint is public and token-bound only. Authenticated
                // management lists get the roster via QRInviteResource.
            ],
        ]);
    }

    public function accept(Request $request, string $token): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $userId */
        $userId = (int) $user->id;
        /** @var array{message: string, user: User, role: UserRole} $result */
        $result = $this->qrInviteService->acceptInvite(
            token: $token,
            userId: $userId,
        );

        return response()->json([
            'message' => $result['message'] ?? 'Invite accepted successfully. Please log in again with your new role.',
            'data' => [
                'user' => new UserResource($result['user']),
                'role' => $result['role']?->value,
                'requires_relogin' => true,
            ],
        ]);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        $invite = $this->qrInviteService->findById($id);

        if (! $invite) {
            return response()->json(['message' => 'QR invite not found.'], 404);
        }

        /** @var User $user */
        $user = $request->user();
        /** @var int $uid */
        $uid = $user->id;
        if ($user->role === UserRole::Servant && $invite->created_by !== $uid) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        if ($user->isStageAdmin()) {
            $stageId = $this->scopeResolver->userStageId($user);
            if ($stageId === null || $invite->stage_id === null || (int) $invite->stage_id !== $stageId) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }
        }

        $this->qrInviteService->revokeInvite($id);

        return response()->json([
            'message' => 'QR invite revoked successfully.',
        ]);
    }

    public function rotate(Request $request, int $id): JsonResponse
    {
        $invite = $this->qrInviteService->findById($id);
        if (! $invite) {
            return response()->json(['message' => 'QR invite not found.'], 404);
        }

        /** @var User $user */
        $user = $request->user();
        if ($user->isServant() && $invite->created_by !== $user->id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        if ($user->isStageAdmin()) {
            $stageId = $this->scopeResolver->userStageId($user);
            if ($stageId === null || $invite->stage_id === null || (int) $invite->stage_id !== $stageId) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }
        }
        if (! $user->isPlatformAdmin() && $invite->church_id !== $user->church_id) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $rotated = $this->qrInviteService->rotateInvite($id);

        return response()->json([
            'message' => 'QR invite token rotated successfully.',
            'data' => [
                'invite' => new QRInviteResource($rotated),
                'url' => $this->qrInviteService->getInviteUrl($rotated->token),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $filters */
        $filters = $request->only([
            'type', 'created_by', 'is_revoked', 'status',
            'class_id', 'date_from', 'date_to',
            'expires_from', 'expires_to', 'search',
        ]);

        /** @var User $currentUser */
        $currentUser = $request->user();
        if ($currentUser->role === UserRole::Servant) {
            $filters['created_by'] = $currentUser->id;
            // Ignore class_id filter — servants only see their own invites
            unset($filters['class_id']);
        }
        if ($currentUser->isStageAdmin()) {
            // Stage admins only see invitations scoped to their stage; any
            // client-supplied filters that could leak another stage are dropped.
            unset($filters['created_by'], $filters['class_id'], $filters['class_year_id']);
            $stageId = $this->scopeResolver->userStageId($currentUser);
            // A Stage Admin with a missing or cross-tenant assignment must see
            // no invitations, never the unfiltered church-wide collection.
            $filters['stage_id'] = $stageId ?? -1;
        }

        /** @var array{data: Collection<int, QRInvite>, meta: array<string, mixed>} $result */
        $result = $this->qrInviteService->listInvites(
            perPage: $request->integer('per_page', 15),
            filters: $filters
        );

        QRInviteResource::loadUsedByUsersBatch($result['data']);

        return response()->json([
            'data' => QRInviteResource::collection($result['data']),
            'meta' => $result['meta'],
        ]);
    }

    /**
     * Invite types a given role may create.
     *
     * @return array<int, string>
     */
    private function allowedInviteTypesFor(User $user): array
    {
        if ($user->isAdminOrAssistantAdmin()) {
            // The General Secretary may only generate servant registration QRs.
            return [QRInviteType::AdminToServantInvite->value];
        }

        if ($user->isStageAdmin()) {
            return [
                QRInviteType::AdminToServantInvite->value,
                QRInviteType::ServantToMemberInvite->value,
                QRInviteType::AttendanceQR->value,
            ];
        }

        if ($user->isServant()) {
            return [
                QRInviteType::ServantToMemberInvite->value,
                QRInviteType::AttendanceQR->value,
            ];
        }

        return [
            QRInviteType::AdminToServantInvite->value,
            QRInviteType::ServantToMemberInvite->value,
            QRInviteType::AttendanceQR->value,
        ];
    }

    private function inviteTypeRestrictionMessage(User $user): string
    {
        if ($user->isAdminOrAssistantAdmin()) {
            return __('invite.general_secretary_servant_only');
        }

        if ($user->isStageAdmin()) {
            return 'Stage admins can only create member, servant, or attendance invitations within their stage.';
        }

        if ($user->isServant()) {
            return 'Servants can only create member or attendance invitations.';
        }

        return 'You are not allowed to create this invitation type.';
    }
}
