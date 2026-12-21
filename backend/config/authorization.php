<?php

/*
|--------------------------------------------------------------------------
| Authorization map
|--------------------------------------------------------------------------
|
| `SEC-3`/`SEC-4`: authorization in this API is enforced at three layers, and
| before this file there was no single place that said which layer guards a
| given route. `RouteAuthorizationCoverageTest` now fails the build when an
| authenticated route is guarded by none of them or when this file drifts from
| the route table.
|
| Precedence (see `docs/AUTHORIZATION.md`):
|
|   1. Route middleware  — coarse gate, runs before the controller.
|                          `role:`, `permission:`, `event.scope`, `deny.gs`
|   2. Policy / gate     — object-level decision inside the controller
|                          (`$this->authorize()`, `Gate::authorize()`)
|   3. Service scoping   — tenant/ownership filter on the query itself
|                          (`ChurchScope`, `ScopeResolver`, own-row lookups)
|
| A route is "covered" when it carries at least one route-middleware
| authorization or is listed below with the mechanism that justifies it.
|
*/

return [

    /*
    | The middleware aliases that count as a route-level authorization gate.
    | Kept here so the coverage test and a human reader use the same list.
    */
    'route_middleware' => [
        'role',
        'permission',
        'event.scope',
        'deny.gs',
    ],

    /*
    | Authenticated routes that intentionally carry no route-level
    | authorization middleware. Each entry states the controller action and
    | the layer that actually makes the decision, so a reviewer can answer
    | "what stops this request?" without reading the controller.
    |
    | `mechanism` is one of:
    |   self           — operates only on the caller's own rows (id from token)
    |   tenant-scope   — church-scoped query (ChurchScope / service scope)
    |   object-scope   — ScopeResolver / policy check on the addressed object
    |   policy         — controller-level policy with a deliberate response shape
    |   authenticated  — no target selector; only a valid session is required
    */
    'controller_scoped' => [

        // --- Applicant / session -------------------------------------------------
        'GET api/v1/application/status' => [
            'action' => 'PendingDashboardController@status',
            'mechanism' => 'self',
            'note' => 'Returns the caller’s own application, resolved from church_application_id.',
        ],
        'GET api/v1/pending/status' => [
            'action' => 'PendingDashboardController@status',
            'mechanism' => 'self',
            'note' => 'Alias of /application/status; same own-row lookup.',
        ],
        'POST api/v1/auth/logout' => [
            'action' => 'AuthController@logout',
            'mechanism' => 'self',
            'note' => 'Revokes only the session/token presented by the caller.',
        ],
        'GET api/v1/auth/me' => [
            'action' => 'AuthController@me',
            'mechanism' => 'self',
            'note' => 'Serialises the authenticated user; accepts no id.',
        ],
        'GET api/v1/auth/sessions' => [
            'action' => 'AuthController@sessions',
            'mechanism' => 'self',
            'note' => 'Lists only auth_sessions rows owned by the authenticated user.',
        ],
        'DELETE api/v1/auth/sessions' => [
            'action' => 'AuthController@revokeAllSessions',
            'mechanism' => 'self',
            'note' => 'Revokes every session/token owned by the authenticated user.',
        ],
        'DELETE api/v1/auth/sessions/{sessionId}' => [
            'action' => 'AuthController@revokeSession',
            'mechanism' => 'self',
            'note' => 'Ownership is checked against user_id; foreign/unknown ids share one 404.',
        ],

        // --- Attendance ----------------------------------------------------------
        'GET api/v1/attendance-contexts' => [
            'action' => 'AttendanceContextController@active',
            'mechanism' => 'tenant-scope',
            'note' => 'Active contexts for the caller’s church (AttendanceContextService::listActive).',
        ],
        'GET api/v1/attendances/history/{userId?}' => [
            'action' => 'AttendanceController@history',
            'mechanism' => 'object-scope',
            'note' => 'ScopeResolver::canAccessUser; an out-of-scope userId is replaced by the caller’s id.',
        ],
        'GET api/v1/attendances/stats/{userId?}' => [
            'action' => 'AttendanceController@stats',
            'mechanism' => 'object-scope',
            'note' => 'Same ScopeResolver::canAccessUser path as history.',
        ],
        'GET api/v1/attendances/stage-stats' => [
            'action' => 'AttendanceController@stageStats',
            'mechanism' => 'object-scope',
            'note' => 'isStageAdmin() plus allowedStageIds(); non-stage roles are narrowed to their own scope.',
        ],

        // --- Structure -----------------------------------------------------------
        'GET api/v1/classes' => [
            'action' => 'ClasseController@index',
            'mechanism' => 'object-scope',
            'note' => 'allowedClassIds() filter is applied for every non-admin role.',
        ],
        'GET api/v1/classes/{id}' => [
            'action' => 'ClasseController@show',
            'mechanism' => 'object-scope',
            'note' => 'canAccessClass()/ScopeResolver before the resource is returned.',
        ],
        'GET api/v1/stages' => [
            'action' => 'StageController@index',
            'mechanism' => 'object-scope',
            'note' => 'filterStages() narrows the collection by allowedStageIds().',
        ],
        'GET api/v1/stages/{id}' => [
            'action' => 'StageController@show',
            'mechanism' => 'object-scope',
            'note' => 'ScopeResolver::canAccessStage before the stage is returned.',
        ],
        'GET api/v1/stages/{id}/classes' => [
            'action' => 'StageController@classes',
            'mechanism' => 'object-scope',
            'note' => 'ScopeResolver::canAccessStage on the addressed stage.',
        ],
        'GET api/v1/structure/classes' => [
            'action' => 'StructureController@classes',
            'mechanism' => 'object-scope',
            'note' => 'allowedStageIds()/allowedClassIds() filtering for non-admin roles.',
        ],
        'GET api/v1/structure/my-classes' => [
            'action' => 'StructureController@myClasses',
            'mechanism' => 'self',
            'note' => 'Only the classes the caller serves or belongs to.',
        ],
        'GET api/v1/structure/my-class-servants' => [
            'action' => 'StructureController@myClassServants',
            'mechanism' => 'self',
            'note' => 'Servants of the caller’s own classes.',
        ],
        'GET api/v1/structure/stages-with-classes' => [
            'action' => 'StructureController@stagesWithClasses',
            'mechanism' => 'object-scope',
            'note' => 'StageService applies the caller’s stage/class scope; an unassigned admin gets an empty list.',
        ],
        'GET api/v1/users/my-class-servants' => [
            'action' => 'StructureController@myClassServants',
            'mechanism' => 'self',
            'note' => 'Legacy alias of /structure/my-class-servants.',
        ],
        'GET api/v1/dashboard/stats' => [
            'action' => 'DashboardController@stats',
            'mechanism' => 'tenant-scope',
            'note' => 'Church-scoped aggregation; ScopeResolver narrows staff roles further.',
        ],

        // --- Own data ------------------------------------------------------------
        'GET api/v1/feedback/mine' => [
            'action' => 'FeedbackController@myFeedback',
            'mechanism' => 'self',
            'note' => 'Feedback submitted by the caller only.',
        ],
        'POST api/v1/feedback/{id}/mark-seen' => [
            'action' => 'FeedbackController@markSeen',
            'mechanism' => 'self',
            'note' => 'Service resolves the feedback row against the caller’s id.',
        ],
        'GET api/v1/notifications' => [
            'action' => 'NotificationController@index',
            'mechanism' => 'self',
            'note' => 'NotificationService::listForUser with the token’s user id.',
        ],
        'POST api/v1/notifications/mark-all-read' => [
            'action' => 'NotificationController@markAllAsRead',
            'mechanism' => 'self',
            'note' => 'Marks only the caller’s notifications.',
        ],
        'GET api/v1/notifications/unread-count' => [
            'action' => 'NotificationController@unreadCount',
            'mechanism' => 'self',
            'note' => 'Count for the caller’s notifications.',
        ],
        'POST api/v1/notifications/{id}/mark-read' => [
            'action' => 'NotificationController@markAsRead',
            'mechanism' => 'self',
            'note' => 'NotificationService::markAsRead(id, userId) verifies ownership.',
        ],
        'GET api/v1/points/balance' => [
            'action' => 'PointController@balance',
            'mechanism' => 'self',
            'note' => 'Balance for the authenticated user; accepts no id.',
        ],
        'GET api/v1/points/history' => [
            'action' => 'PointController@history',
            'mechanism' => 'self',
            'note' => 'PointService::getPointsHistory(userId) for the caller only.',
        ],
        'PUT api/v1/profile' => [
            'action' => 'ProfileUpdateRequestController@updateOwnProfile',
            'mechanism' => 'self',
            'note' => 'Updates the authenticated user’s own profile.',
        ],
        'POST api/v1/profile-update-requests' => [
            'action' => 'ProfileUpdateRequestController@store',
            'mechanism' => 'self',
            'note' => 'Creates a request for the caller’s own profile.',
        ],
        'GET api/v1/profile-update-requests/my' => [
            'action' => 'ProfileUpdateRequestController@myRequests',
            'mechanism' => 'self',
            'note' => 'ListRequestsForMember(userId) for the caller only.',
        ],
        'GET api/v1/spiritual-records' => [
            'action' => 'DailySpiritualRecordController@index',
            'mechanism' => 'self',
            'note' => 'Records scoped to the authenticated user.',
        ],
        'POST api/v1/spiritual-records' => [
            'action' => 'DailySpiritualRecordController@store',
            'mechanism' => 'self',
            'note' => 'Writes a record for the authenticated user.',
        ],
        'GET api/v1/spiritual-records/{activityDate}' => [
            'action' => 'DailySpiritualRecordController@show',
            'mechanism' => 'object-scope',
            'note' => 'canAccess()/ScopeResolver on the record owner.',
        ],
        'DELETE api/v1/spiritual-records/{activityDate}' => [
            'action' => 'DailySpiritualRecordController@destroy',
            'mechanism' => 'object-scope',
            'note' => 'canAccess()/ScopeResolver on the record owner.',
        ],
        'POST api/v1/users/regenerate-qr-token' => [
            'action' => 'UserController@regenerateOwnQrToken',
            'mechanism' => 'self',
            'note' => 'Regenerates the caller’s own attendance QR token.',
        ],
        'POST api/v1/storage/upload-profile-image' => [
            'action' => 'StorageController@uploadProfileImage',
            'mechanism' => 'authenticated',
            'note' => 'Accept no target user id; only an authenticated upload to the profiles bucket.',
        ],
        'GET api/v1/member-profile/{id}' => [
            'action' => 'MemberProfileController@getProfile',
            'mechanism' => 'policy',
            'note' => 'MemberProfileService::canViewProfile; missing, foreign and out-of-scope ids share one 404 body.',
        ],
    ],
];
