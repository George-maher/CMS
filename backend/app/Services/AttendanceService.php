<?php

namespace App\Services;

use App\Contracts\AttendanceContextServiceInterface;
use App\Contracts\AttendanceRepositoryInterface;
use App\Contracts\AttendanceServiceInterface;
use App\Contracts\PointServiceInterface;
use App\Enums\PointType;
use App\Events\AttendanceRecorded;
use App\Http\Resources\AttendanceResource;
use App\Models\Attendance;
use App\Models\AttendanceContext;
use App\Models\Event;
use App\Models\Scopes\ChurchScope;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceService implements AttendanceServiceInterface
{
    /**
     * Points awarded for a first successful attendance confirmation.
     *
     * Awarded exactly once per attendance row: the points table carries a
     * unique index on (reference_type, reference_id), so a retry or a
     * concurrent handler cannot award them twice.
     */
    private const POINTS_PER_ATTENDANCE = 5;

    public function __construct(
        private readonly AttendanceRepositoryInterface $attendanceRepository,
        private readonly PointServiceInterface $pointService,
        private readonly AttendanceContextServiceInterface $contextService,
        private readonly CacheService $cacheService,
    ) {}

    /** @return array<string, mixed> */
    public function recordAttendanceByMemberId(string $memberId, int $recordedBy, int $contextId, ?int $eventId = null, string $method = 'id'): array
    {
        $member = User::byChurch()
            ->byMemberId($memberId)
            ->first();

        if (! $member) {
            throw ValidationException::withMessages([
                'member_id' => [__('attendance.member_not_found')],
            ]);
        }

        return $this->processAttendance($member, $recordedBy, $contextId, $eventId, $method, 'member_id');
    }

    /** @return array<string, mixed> */
    public function recordAttendance(string $qrToken, int $recordedBy, int $contextId, ?int $eventId = null, string $method = 'qr'): array
    {
        $member = User::byChurch()
            ->byAttendanceQrToken($qrToken)
            ->first();

        if (! $member) {
            throw ValidationException::withMessages([
                'token' => [__('attendance.invalid_token')],
            ]);
        }

        return $this->processAttendance($member, $recordedBy, $contextId, $eventId, $method, 'token');
    }

    /** @return array<string, mixed> */
    private function processAttendance(User $member, int $recordedBy, int $contextId, ?int $eventId, string $method, string $errorField): array
    {
        if (! $member->is_active) {
            throw ValidationException::withMessages([
                $errorField => [__('attendance.member_inactive')],
            ]);
        }

        if (! $member->isMember()) {
            throw ValidationException::withMessages([
                $errorField => ['Only members can record attendance.'],
            ]);
        }

        $context = AttendanceContext::withoutGlobalScope(ChurchScope::class)
            ->where('id', $contextId)
            ->where('is_active', true)
            ->where(function ($q) use ($member) {
                $q->where('church_id', $member->church_id)
                    ->orWhereNull('church_id');
            })
            ->first();

        if (! $context) {
            throw ValidationException::withMessages([
                'attendance_context_id' => [__('attendance.invalid_context')],
            ]);
        }

        if ($eventId) {
            $event = Event::find($eventId);
            if (! $event) {
                throw ValidationException::withMessages([
                    'event_id' => [__('attendance.event_not_found')],
                ]);
            }
        }

        try {
            return DB::transaction(function () use ($member, $recordedBy, $eventId, $contextId, $context, $method) {
                /** @var int $memberId */
                $memberId = $member->id;
                User::byChurch()
                    ->where('id', $memberId)
                    ->lockForUpdate()
                    ->first();

                if ($this->attendanceRepository->hasAttendanceToday($memberId, $eventId, $contextId)) {
                    $contextName = $context->name ?? 'this session';
                    throw ValidationException::withMessages([
                        'attendance' => [__('attendance.duplicate_context', ['context' => $contextName])],
                    ]);
                }

                $attendance = $this->attendanceRepository->create([
                    'user_id' => $member->id,
                    'recorded_by' => $recordedBy,
                    // `attendances.class_year_id` is a legacy COLUMN NAME that
                    // holds a `classes.id`: 2026_06_22_000001 backfilled it and
                    // repointed its foreign key at `classes`.
                    //
                    // `users.class_year_id` is the one remaining `class_year_id`
                    // still foreign-keyed to the deprecated `class_years` table.
                    // It is a DIFFERENT id space. This used to read
                    // `$member->class_year_id ?? $member->class_id`, which stored
                    // a `class_years` id in a `classes` foreign key — either a
                    // 500, or worse, a silent misattribution to whichever class
                    // happened to own that id. The value is `prohibited` on
                    // input, so the bug was latent rather than live, but any row
                    // carrying a legacy value (a restored dump, an import) would
                    // have written a correct row about the wrong class.
                    //
                    // `class_id` is the authoritative column, and the only one in
                    // the same id space as the target foreign key.
                    'class_year_id' => $member->class_id,
                    'event_id' => $eventId,
                    'attendance_context_id' => $contextId,
                    'method' => $method,
                    'attended_at' => now(),
                    'points_earned' => self::POINTS_PER_ATTENDANCE,
                    'status' => 'present',
                ]);

                $this->pointService->addPoints(
                    userId: $memberId,
                    points: self::POINTS_PER_ATTENDANCE,
                    type: PointType::Attendance->value,
                    description: $eventId ? __('attendance.points_earned_event') : __('attendance.points_earned'),
                    referenceType: 'attendance',
                    referenceId: $attendance->id,
                );

                AttendanceRecorded::dispatch($attendance);

                return [
                    'attendance' => $attendance->load(['user', 'recorder', 'classe', 'event', 'attendanceContext']),
                    'points_earned' => self::POINTS_PER_ATTENDANCE,
                ];
            });
        } catch (QueryException $e) {
            // PostgreSQL reports unique violations as SQLSTATE 23505; SQLite
            // (used by the test suite) reports 23000/19. Both mean the same
            // thing here: the partial unique index refused a duplicate, so the
            // caller must get the domain-level message instead of a 500.
            if (in_array((string) $e->getCode(), ['23505', '23000', '19'], true)) {
                throw ValidationException::withMessages([
                    'attendance' => [__('attendance.duplicate_context', ['context' => $context->name ?? 'this session'])],
                ]);
            }
            throw $e;
        }
    }

    /** @return array{data: mixed, meta: array<string, mixed>} */
    public function getAttendanceHistory(int $userId, int $perPage = 15): array
    {
        $paginator = $this->attendanceRepository->paginate($perPage, ['user_id' => $userId]);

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

    /**
     * @param  array<int, int>|int|null  $classYearIds  null = church-wide (admin tier).
     * @return array<string, mixed>
     */
    public function getTodayAttendance(array|int|null $classYearIds = null, int $perPage = 15): array
    {
        /** @var User|null $user */
        $user = auth()->user();
        $churchId = $user?->church_id;

        if ($classYearIds !== null) {
            $classYearIds = is_array($classYearIds) ? $classYearIds : [$classYearIds];

            // The scope must be part of the cache key: a class-scoped result
            // may never be stored under (or served from) the church-wide
            // "today:all" entry — that would leak one scope's rows to another.
            $scopeKey = 'classes:'.implode(',', array_map('intval', $classYearIds));

            return $this->cacheService->rememberAttendanceToday($churchId, $scopeKey, function () use ($classYearIds, $perPage) {
                $paginator = $this->attendanceRepository->paginateTodayAttendanceByClass($classYearIds, $perPage);

                return [
                    'data' => $paginator->items(),
                    'count' => $paginator->total(),
                    'meta' => [
                        'current_page' => $paginator->currentPage(),
                        'last_page' => $paginator->lastPage(),
                        'per_page' => $paginator->perPage(),
                        'total' => $paginator->total(),
                    ],
                ];
            });
        }

        return $this->cacheService->rememberAttendanceToday($churchId, null, function () {
            $attendances = $this->attendanceRepository->getAttendanceByDateRange(
                today()->startOfDay()->toDateTimeString(),
                today()->endOfDay()->toDateTimeString()
            );

            return [
                'data' => $attendances,
                'count' => $attendances->count(),
            ];
        });
    }

    /** @return array<string, mixed> */
    public function getAttendanceByClass(int $classYearId, ?string $dateFrom = null, ?string $dateTo = null, int $perPage = 15): array
    {
        $paginator = $this->attendanceRepository->paginateAttendanceByClassYear(
            $classYearId,
            $perPage,
            $dateFrom,
            $dateTo
        );

        return [
            'data' => $paginator->items(),
            'count' => $paginator->total(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /** @param array<string, mixed> $filters */
    /** @return array<string, mixed> */
    public function getFilteredAttendances(array $filters, int $perPage = 15): array
    {
        $paginator = $this->attendanceRepository->paginate($perPage, $filters);

        return [
            'data' => AttendanceResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /**
     * @param  array<int, int>  $classIds
     * @return array{total_attendances: int, this_month: int}
     */
    public function getAttendanceStatsForClasses(int $churchId, array $classIds, ?string $dateFrom = null, ?string $dateTo = null, ?int $contextId = null): array
    {
        return $this->attendanceRepository->getAttendanceStatsForClasses(
            $churchId,
            $classIds,
            $dateFrom,
            $dateTo,
            $contextId,
        );
    }

    /** @return array<string, mixed> */
    public function getAttendanceStats(?int $userId = null): array
    {
        if (! $userId) {
            return ['total_attendances' => 0, 'this_month' => 0];
        }

        $user = User::byChurch()->find($userId);

        return $this->cacheService->rememberAttendanceStats($user?->church_id, $userId, function () use ($userId) {
            $total = $this->attendanceRepository->getAttendanceCountByUser($userId);
            $thisMonth = $this->attendanceRepository->getAttendanceByUserAndDateRange(
                $userId,
                now()->startOfMonth()->toDateTimeString(),
                now()->endOfMonth()->toDateTimeString()
            )->count();

            return [
                'total_attendances' => $total,
                'this_month' => $thisMonth,
            ];
        });
    }

    /** @return array<string, mixed> */
    public function getAbsentMembers(int $classYearId, ?int $eventId = null, ?int $contextId = null, ?string $date = null, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $members = $this->attendanceRepository->getMembersByClassYear($classYearId);
        /** @var array<int, int> $attendedUserIds */
        $attendedUserIds = $this->attendanceRepository->getAttendedUserIds(
            $classYearId, $eventId, $contextId, $date, $dateFrom, $dateTo
        );

        $attendedSet = array_flip($attendedUserIds);

        $contextIdForStats = $contextId ?? $this->contextService->getDefaultId();

        $totalMembers = $members->count();
        $presentCount = count($attendedUserIds);
        $absentCount = $totalMembers - $presentCount;

        /** @var Collection<int, User> $absentMembers */
        $absentMembers = $members->reject(fn (User $m) => isset($attendedSet[$m->id]))->values();
        $absentUserIds = $absentMembers->pluck('id')->toArray();

        $totalSessions = $this->attendanceRepository->getTotalSessionsCount($contextIdForStats, $classYearId);

        // Batched queries — 4 queries total instead of N*5
        $lastAttendances = $this->attendanceRepository->getBatchedLastAttendance($absentUserIds);
        $attendanceCounts = $this->attendanceRepository->getBatchedAttendanceCounts($absentUserIds, $contextIdForStats);
        $now = $date ?: now()->toDateString();
        $consecutiveAbsences = $this->attendanceRepository->getBatchedConsecutiveAbsences($absentUserIds, $contextIdForStats, $now);
        $monthAbsences = $this->attendanceRepository->getBatchedMonthAbsenceCounts(
            $absentUserIds, $contextIdForStats, (int) now()->year, (int) now()->month
        );

        $memberDetails = $absentMembers->map(function (User $member) use (
            $lastAttendances, $attendanceCounts, $totalSessions,
            $consecutiveAbsences, $monthAbsences
        ) {
            /** @var object{last_attended_at: string|null}|null $lastAttendance */
            $lastAttendance = $lastAttendances->get($member->id);
            $lastAttendanceDate = $lastAttendance?->last_attended_at;
            /** @var object{count: int}|null $attendanceObj */
            $attendanceObj = $attendanceCounts->get($member->id);
            $attendanceCount = (int) ($attendanceObj ? $attendanceObj->count : 0);
            $attendancePercentage = $totalSessions > 0
                ? round(($attendanceCount / $totalSessions) * 100, 1)
                : 0;
            /** @var object{consecutive_absences: int}|null $consecutiveObj */
            $consecutiveObj = $consecutiveAbsences->get($member->id);
            /** @var object{month_absences: int}|null $monthObj */
            $monthObj = $monthAbsences->get($member->id);

            return [
                'id' => $member->id,
                'name' => $member->name,
                'phone' => $member->phone,
                'class_year' => $member->classe ? [
                    'id' => $member->classe->id,
                    'name' => $member->classe->name,
                ] : null,
                'last_attendance_date' => $lastAttendanceDate !== null ? $lastAttendanceDate : null,
                'attendance_count' => $attendanceCount,
                'total_sessions' => $totalSessions,
                'attendance_percentage' => $attendancePercentage,
                'consecutive_absences' => (int) ($consecutiveObj->consecutive_absences ?? 0),
                'month_absences' => (int) ($monthObj->month_absences ?? 0),
            ];
        });

        $absentMembersSorted = $memberDetails->sortByDesc('consecutive_absences')->values();

        return [
            'summary' => [
                'total_members' => $totalMembers,
                'present_count' => $presentCount,
                'absent_count' => $absentCount,
                'context_id' => $contextIdForStats,
            ],
            'absent_members' => $absentMembersSorted->toArray(),
        ];
    }

    /**
     * @param  array<int, int>|int|null  $classYearIds  null = church-wide (admin tier).
     * @return array<string, mixed>
     */
    public function getContextSummary(?string $dateFrom = null, ?string $dateTo = null, array|int|null $classYearIds = null): array
    {
        /** @var User|null $user */
        $user = auth()->user();
        $churchId = $user?->church_id;

        return $this->cacheService->rememberContextSummary($churchId, $dateFrom, $dateTo, $classYearIds, function () use ($dateFrom, $dateTo, $classYearIds) {
            $rows = $this->attendanceRepository->getContextSummary($dateFrom, $dateTo, $classYearIds);

            $summary = $rows->map(function (Attendance $row): array {
                /** @var int $total */
                $total = $row->total_attendances ?? 0;
                /** @var int $unique */
                $unique = $row->unique_members ?? 0;

                return [
                    'total_attendances' => $total,
                    'unique_members' => $unique,
                    'context' => $row->attendanceContext ? [
                        'id' => $row->attendanceContext->id,
                        'name' => $row->attendanceContext->name,
                        'slug' => $row->attendanceContext->slug,
                    ] : null,
                ];
            });

            return [
                'data' => $summary,
            ];
        });
    }

    /** @param array<int, int>|int|null $classYearId */
    /** @return array<string, mixed> */
    public function getContextAnalytics(int $contextId, array|int|null $classYearId = null, ?int $servantId = null, ?string $dateFrom = null, ?string $dateTo = null, int $perPage = 15): array
    {
        $paginator = $this->attendanceRepository->paginateContextAnalytics(
            $contextId,
            $perPage,
            $classYearId,
            $servantId,
            $dateFrom,
            $dateTo
        );

        /** @var array<int, Attendance> $records */
        $records = $paginator->items();
        $uniqueMemberIds = collect($records)->pluck('user_id')->unique();
        $classCounts = collect($records)->groupBy('class_year_id')->map(function (Collection $group) {
            /** @var Attendance|null $first */
            $first = $group->first();

            return [
                'class_year_id' => $first?->classe?->id,
                'class_name' => $first?->classe->name ?? 'Unknown',
                'count' => $group->count(),
            ];
        })->values();

        $mostActiveClass = $classCounts->sortByDesc('count')->first();

        return [
            'data' => [
                'summary' => [
                    'total_attendances' => $paginator->total(),
                    'unique_members' => $uniqueMemberIds->count(),
                    'most_active_class' => $mostActiveClass,
                    'class_distribution' => $classCounts,
                ],
                'records' => AttendanceResource::collection($records),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ];
    }
}
