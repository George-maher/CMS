<?php

namespace App\Http\Controllers\Api;

use App\Contracts\AttendanceServiceInterface;
use App\Contracts\ScopeResolverInterface;
use App\Enums\QRInviteType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\RecordAttendanceRequest;
use App\Http\Resources\AttendanceResource;
use App\Http\Resources\UserResource;
use App\Models\AttendanceContext;
use App\Models\Classe;
use App\Models\QRInvite;
use App\Models\Scopes\ChurchScope;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceServiceInterface $attendanceService,
        private readonly ScopeResolverInterface $scopeResolver,
    ) {}

    /**
     * Whether the acting user may view/manage a given member.
     */
    private function canAccessMember(User $actor, User $member): bool
    {
        return $this->scopeResolver->canAccessUser($actor, $member);
    }

    /**
     * Class ids a user is allowed to view/manage. Null = church-wide.
     *
     * @return array<int, int>|null
     */
    private function allowedClassScope(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        if ($user->isAdmin() || $user->isAssistantAdmin()) {
            return null;
        }

        return $this->scopeResolver->allowedClassIds($user) ?? [];
    }

    public function recordByMemberId(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'member_id' => ['required', 'string', 'max:20'],
            'event_id' => ['sometimes', 'integer', 'exists:events,id'],
            'attendance_context_id' => ['required', 'integer', 'exists:attendance_contexts,id'],
            'method' => ['sometimes', 'string', 'in:qr,token,id'],
        ]);

        /** @var User $user */
        $user = $request->user();
        /** @var string $memberId */
        $memberId = $validated['member_id'];

        if (! $user->isAdmin() && ! $user->isAssistantAdmin()) {
            $member = User::byChurch()->byMemberId($memberId)->first();
            if (! $member || ! $this->canAccessMember($user, $member)) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }
        }

        /** @var int $recordedBy */
        $recordedBy = $user->id;
        /** @var int $contextId */
        $contextId = $validated['attendance_context_id'];
        /** @var string $method */
        $method = $validated['method'] ?? 'id';
        $result = $this->attendanceService->recordAttendanceByMemberId(
            memberId: $memberId,
            recordedBy: $recordedBy,
            eventId: $request->has('event_id') ? $request->integer('event_id') : null,
            contextId: $contextId,
            method: $method,
        );

        return response()->json([
            'message' => 'Attendance recorded successfully.',
            'data' => [
                'attendance' => new AttendanceResource($result['attendance']),
                'points_earned' => $result['points_earned'],
            ],
        ], 201);
    }

    public function record(RecordAttendanceRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->isAdmin() && ! $user->isAssistantAdmin()) {
            $qrToken = $request->str('qr_token', '');
            $member = User::byChurch()->byAttendanceQrToken((string) $qrToken)->first();
            if (! $member || ! $this->canAccessMember($user, $member)) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }
        }

        /** @var int $recordedBy */
        $recordedBy = $user->id;
        $qrToken = $request->str('qr_token', '');
        $eventId = $request->integer('event_id') ?: null;
        $contextId = $request->integer('attendance_context_id');
        $method = (string) $request->str('method', 'qr');

        $result = $this->attendanceService->recordAttendance(
            qrToken: $qrToken,
            recordedBy: $recordedBy,
            eventId: $eventId,
            contextId: $contextId,
            method: $method,
        );

        return response()->json([
            'message' => 'Attendance recorded successfully.',
            'data' => [
                'attendance' => new AttendanceResource($result['attendance']),
                'points_earned' => $result['points_earned'],
            ],
        ], 201);
    }

    public function contextSummary(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->role === UserRole::Servant || $user->isStageAdmin()) {
            // Servants and stage admins are always narrowed to their own
            // classes — a client-supplied class_id can never widen them.
            $classYearIds = $this->allowedClassScope($user);
        } elseif ($request->input('class_id')) {
            // Admin-tier (and any other) caller: the requested class must be
            // resolved from the database (ChurchScope) and be inside the
            // caller's authorization scope. Never trust the raw id.
            $requestedClassId = $request->integer('class_id');
            $classe = Classe::query()->where('id', $requestedClassId)->first();
            if ($classe === null || ! $this->scopeResolver->canAccessClass($user, $classe)) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }
            $classYearIds = [$requestedClassId];
        } else {
            $classYearIds = null;
        }

        /** @var string|null $dateFrom */
        $dateFrom = $request->input('date_from');
        /** @var string|null $dateTo */
        $dateTo = $request->input('date_to');

        $result = $this->attendanceService->getContextSummary(
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            classYearIds: $classYearIds,
        );

        return response()->json($result);
    }

    public function contextDetails(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'context_id' => ['required', 'integer', 'exists:attendance_contexts,id'],
            'class_id' => ['sometimes', 'integer', 'exists:classes,id'],
            'servant_id' => ['sometimes', 'integer', 'exists:users,id'],
            'date' => ['sometimes', 'date'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date'],
        ]);

        /** @var User $user */
        $user = $request->user();
        /** @var int|null $classYearId */
        $classYearId = $validated['class_id'] ?? null;

        // Servants and stage admins: only their own classes
        if ($user->role === UserRole::Servant || $user->isStageAdmin()) {
            /** @var array<int, int>|null $allowedClassIds */
            $allowedClassIds = $this->allowedClassScope($user);
            if ($classYearId !== null && ! in_array($classYearId, (array) $allowedClassIds)) {
                $classYearId = null; // ignore unauthorized value
            }
            if ($classYearId === null) {
                $classYearId = $allowedClassIds;
            }
        }

        /** @var string|null $dateFrom */
        $dateFrom = $validated['date'] ?? $validated['date_from'] ?? null;
        /** @var string|null $dateTo */
        $dateTo = $validated['date'] ?? $validated['date_to'] ?? null;

        /** @var int $contextId */
        $contextId = $validated['context_id'];
        /** @var int|null $servantId */
        $servantId = $validated['servant_id'] ?? null;

        // A client-supplied servant_id must never grant scope: the target has
        // to resolve inside the caller's church and authorization scope.
        if ($servantId !== null && $servantId !== (int) $user->id) {
            $targetServant = User::byChurch()->find($servantId);
            if ($targetServant === null || ! $this->scopeResolver->canAccessUser($user, $targetServant)) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }
        }

        $result = $this->attendanceService->getContextAnalytics(
            contextId: $contextId,
            classYearId: $classYearId,
            servantId: $servantId,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            perPage: $request->integer('per_page', 15),
        );

        return response()->json($result);
    }

    public function lookupByMemberId(Request $request, string $memberId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = User::byChurch()->byMemberId($memberId)->first();

        if (! $member) {
            throw ValidationException::withMessages([
                'member_id' => ['Member not found.'],
            ]);
        }

        if (! $user->isAdmin() && ! $user->isAssistantAdmin() && ! $this->canAccessMember($user, $member)) {
            throw ValidationException::withMessages([
                'member_id' => ['Member not found.'],
            ]);
        }

        return response()->json([
            'data' => [
                'member' => new UserResource($member),
            ],
        ]);
    }

    /**
     * Search members by name for attendance registration.
     * Restricted to members the authenticated user is authorized to access.
     */
    public function searchMembers(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'search' => ['required', 'string', 'min:1', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        /** @var User $user */
        $user = $request->user();

        // Only roles already authorized to record attendance may search.
        if (! $user->isAdmin() && ! $user->isAssistantAdmin() && ! $user->isServant() && ! $user->isStageAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $perPageInput = $validated['per_page'] ?? 15;
        $perPage = is_numeric($perPageInput) ? (int) $perPageInput : 15;

        $searchInput = $validated['search'] ?? '';
        $search = trim(is_string($searchInput) ? $searchInput : '');
        // Normalize: collapse whitespace.
        $search = preg_replace('/\s+/', ' ', $search) ?? $search;

        $query = User::byChurch()->with(['stage', 'classe'])->where('role', UserRole::Member->value);

        // Scope restriction.
        if ($user->isServant() || $user->isStageAdmin()) {
            $allowedClassIds = $this->allowedClassScope($user);
            if (empty($allowedClassIds)) {
                return response()->json([
                    'data' => [],
                    'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $perPage, 'total' => 0],
                ]);
            }
            $query->whereIn('class_id', $allowedClassIds);
        }

        // Partial, case-insensitive name matching (beginning/middle).
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            $query->where('name', 'ILIKE', '%'.$search.'%');
        } else {
            $query->whereRaw('LOWER(name) LIKE ?', ['%'.strtolower($search).'%']);
        }

        $query->orderBy('name');

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => UserResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function lookupByToken(Request $request, string $qrToken): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $member = User::byChurch()->byAttendanceQrToken($qrToken)->first();

        if ($member && ! $user->isAdmin() && ! $user->isAssistantAdmin() && ! $this->canAccessMember($user, $member)) {
            return response()->json(['message' => 'Member not found.'], 404);
        }

        $attendanceContextId = null;

        // If no user found, try invite token lookup (supports attendance_qr invite URLs)
        if (! $member) {
            $inviteToken = $qrToken;
            // Extract token from URL pattern: {base}/qr/validate/{token}
            if (preg_match('#/qr/validate/([A-Za-z0-9]+)$#', $qrToken, $matches)) {
                $inviteToken = $matches[1];
            }

            $invite = QRInvite::byChurch()
                ->where('token', $inviteToken)
                ->where('type', QRInviteType::AttendanceQR)
                ->valid()
                ->first();

            if ($invite && $invite->attendance_context_id) {
                $attendanceContextId = $invite->attendance_context_id;
            }
        }

        if (! $member && ! $attendanceContextId) {
            return response()->json(['message' => 'Member not found.'], 404);
        }

        $responseData = [];

        if ($member) {
            $responseData['member'] = new UserResource($member);
        }

        if ($attendanceContextId) {
            /** @var AttendanceContext|null $ctx */
            $ctx = AttendanceContext::byChurch()->find($attendanceContextId);
            if (! $ctx) {
                $attendanceContextId = null;
            }
            $responseData['attendance_context_id'] = $attendanceContextId;
            $responseData['attendance_context'] = $ctx ? [
                'id' => $ctx->id,
                'name' => $ctx->name,
                'slug' => $ctx->slug,
            ] : null;
        }

        return response()->json([
            'data' => $responseData,
        ]);
    }

    public function history(Request $request, ?int $userId = null): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $id */
        $id = $userId ?? (int) $user->id;

        // Member can only view their own history
        if ($user->role === UserRole::Member) {
            $id = (int) $user->id;
        }
        // Servant or stage admin can only view members in scope
        elseif (($user->role === UserRole::Servant || $user->isStageAdmin()) && $id !== (int) $user->id) {
            $member = User::byChurch()->find($id);
            if (! $member || ! $this->canAccessMember($user, $member)) {
                $id = (int) $user->id;
            }
        }

        /** @var int $perPage */
        $perPage = $request->integer('per_page', 15);
        $result = $this->attendanceService->getAttendanceHistory(
            userId: $id,
            perPage: $perPage,
        );

        return response()->json([
            'data' => AttendanceResource::collection($result['data']),
            'meta' => $result['meta'],
        ]);
    }

    public function byClass(Request $request, int $classYearId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->role === UserRole::Servant || $user->isStageAdmin()) {
            /** @var array<int, int>|null $allowedClassIds */
            $allowedClassIds = $this->allowedClassScope($user);
            if ($allowedClassIds !== null && ! in_array($classYearId, $allowedClassIds)) {
                return response()->json(['message' => 'Unauthorized access to another class.'], 403);
            }
        }

        /** @var string|null $dateFrom */
        $dateFrom = $request->input('date_from');
        /** @var string|null $dateTo */
        $dateTo = $request->input('date_to');
        /** @var int $perPage */
        $perPage = $request->integer('per_page', 15);
        $result = $this->attendanceService->getAttendanceByClass(
            classYearId: $classYearId,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            perPage: $perPage,
        );

        return response()->json([
            'data' => AttendanceResource::collection($result['data']),
            'count' => $result['count'],
            'meta' => $result['meta'] ?? null,
        ]);
    }

    public function today(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var array<int, int>|null $classYearIds */
        $classYearIds = $user->role === UserRole::Servant || $user->isStageAdmin()
            ? $this->allowedClassScope($user)
            : null;

        if (($user->role === UserRole::Servant || $user->isStageAdmin()) && empty($classYearIds)) {
            return response()->json(['data' => [], 'count' => 0, 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0]]);
        }

        $result = $this->attendanceService->getTodayAttendance(
            classYearIds: $classYearIds,
            perPage: $request->integer('per_page', 15),
        );

        return response()->json([
            'data' => AttendanceResource::collection($result['data']),
            'count' => $result['count'],
            'meta' => $result['meta'] ?? null,
        ]);
    }

    public function filtered(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'attendance_context_id' => ['sometimes', 'integer', 'exists:attendance_contexts,id'],
            'class_id' => ['sometimes', 'integer', 'exists:classes,id'],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'search' => ['sometimes', 'string', 'max:100'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        /** @var User $user */
        $user = $request->user();

        // Servants and stage admins: enforce class access
        if ($user->role === UserRole::Servant || $user->isStageAdmin()) {
            /** @var array<int, int>|null $allowedClassIds */
            $allowedClassIds = $this->allowedClassScope($user);
            if (empty($allowedClassIds)) {
                return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 0]]);
            }
            /** @var int|null $validatedClassId */
            $validatedClassId = $validated['class_id'] ?? null;
            if ($validatedClassId !== null && ! in_array($validatedClassId, $allowedClassIds)) {
                unset($validated['class_id']);
            }
            $validated['class_ids'] = $allowedClassIds;
        }

        $result = $this->attendanceService->getFilteredAttendances(
            filters: $validated,
            perPage: $request->integer('per_page', 15),
        );

        return response()->json($result);
    }

    public function absentMembers(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $request->has('class_id')) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => ['class_id' => ['The class id field is required.']],
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $classYearId = $request->integer('class_id');
        $eventId = $request->has('event_id') ? $request->integer('event_id') : null;
        $contextId = $request->has('context_id') ? $request->integer('context_id') : null;
        /** @var string|null $date */
        $date = $request->input('date');
        /** @var string|null $dateFrom */
        $dateFrom = $request->input('date_from');
        /** @var string|null $dateTo */
        $dateTo = $request->input('date_to');

        // Servants: enforce class access
        if ($user->role === UserRole::Servant) {
            /** @var array<int, int>|null $servantClassIds */
            $servantClassIds = $user->getServantClassIds();
            if (! empty($servantClassIds) && ($classYearId === 0 || ! in_array($classYearId, $servantClassIds))) {
                $classYearId = $servantClassIds[0];
            } elseif (empty($servantClassIds)) {
                return response()->json(['data' => ['summary' => ['total_members' => 0, 'present_count' => 0, 'absent_count' => 0], 'absent_members' => []]]);
            }
            // If the requested class is not the servant's class, return 403
            if (! in_array($classYearId, $servantClassIds)) {
                return response()->json(['message' => 'Unauthorized access to another class\'s members.'], 403);
            }
        } elseif (! $user->isPlatformAdmin()) {
            // Non-servant callers: the class must exist inside their church
            // (Classe carries ChurchScope) and inside their stage/class scope.
            $classe = Classe::find($classYearId);
            if ($classe === null) {
                return response()->json(['message' => 'Class not found.'], 404);
            }
            if (! $this->scopeResolver->canAccessClass($user, $classe)) {
                return response()->json(['message' => 'Forbidden.'], 403);
            }
        }

        $result = $this->attendanceService->getAbsentMembers(
            classYearId: $classYearId,
            eventId: $eventId,
            contextId: $contextId,
            date: $date,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
        );

        return response()->json(['data' => $result]);
    }

    public function stageStats(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->isStageAdmin() || $user->church_id === null) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $stageIds = $this->scopeResolver->allowedStageIds($user);
        $classIds = $this->scopeResolver->allowedClassIds($user);
        if (count($stageIds) !== 1 || $classIds === null) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'attendance_context_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $dateFrom = $validated['date_from'] ?? null;
        $dateTo = $validated['date_to'] ?? null;
        $contextId = $validated['attendance_context_id'] ?? null;

        // `validate()` returns untyped values; narrow them before they reach
        // the typed service contract.
        $dateFrom = is_string($dateFrom) ? $dateFrom : null;
        $dateTo = is_string($dateTo) ? $dateTo : null;
        $contextId = is_numeric($contextId) ? (int) $contextId : null;

        if ($contextId !== null) {
            $context = AttendanceContext::withoutGlobalScope(ChurchScope::class)
                ->whereKey($contextId)
                ->where(function ($query) use ($user): void {
                    $query->where('church_id', $user->church_id)
                        ->orWhereNull('church_id');
                })
                ->exists();
            if (! $context) {
                return response()->json(['message' => 'Not found.'], 404);
            }
        }

        $result = $this->attendanceService->getAttendanceStatsForClasses(
            churchId: (int) $user->church_id,
            classIds: array_values(array_unique(array_map('intval', $classIds))),
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            contextId: $contextId,
        );

        return response()->json(['data' => $result]);
    }

    public function stats(Request $request, ?int $userId = null): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var int $id */
        $id = $userId ?? (int) $user->id;

        // Member can only view their own stats
        if ($user->role === UserRole::Member) {
            $id = (int) $user->id;
        }
        // Servant or stage admin can only view stats of members in scope
        elseif (($user->role === UserRole::Servant || $user->isStageAdmin()) && $id !== (int) $user->id) {
            $member = User::byChurch()->find($id);
            if (! $member || ! $this->canAccessMember($user, $member)) {
                $id = (int) $user->id;
            }
        }

        $result = $this->attendanceService->getAttendanceStats($id);

        return response()->json([
            'data' => $result,
        ]);
    }
}
