<?php

use App\Enums\PermissionKey;
use App\Enums\UserRole;
use App\Http\Controllers\Api\AttendanceContextController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ChurchApplicationController;
use App\Http\Controllers\Api\ChurchDeletionController;
use App\Http\Controllers\Api\ClasseController;
use App\Http\Controllers\Api\DailySpiritualRecordController;
use App\Http\Controllers\Api\DailyVerseController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EventAccommodationController;
use App\Http\Controllers\Api\EventAnalyticsController;
use App\Http\Controllers\Api\EventBusController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EventDashboardController;
use App\Http\Controllers\Api\EventPaymentController;
use App\Http\Controllers\Api\EventRegistrationController;
use App\Http\Controllers\Api\EventReservationController;
use App\Http\Controllers\Api\EventScheduleController;
use App\Http\Controllers\Api\FeedbackController;
use App\Http\Controllers\Api\LeaderboardController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\MemberProfileController;
use App\Http\Controllers\Api\MembershipRequestController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PasswordResetRequestController;
use App\Http\Controllers\Api\PendingDashboardController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\PointController;
use App\Http\Controllers\Api\ProfileUpdateRequestController;
use App\Http\Controllers\Api\QRInviteController;
use App\Http\Controllers\Api\StageController;
use App\Http\Controllers\Api\StorageController;
use App\Http\Controllers\Api\StructureController;
use App\Models\Church;
use App\Modules\User\Controllers\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Routes (v1)
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    /*
    | Private media — short-lived signed URLs for identity documents.
    |
    | Sits outside the auth group because a browser <img src> cannot send a
    | bearer token; the signature (and the bucket-containment checks inside
    | MediaController) is the authorisation. Only buckets configured as private
    | can be served, so this can never expose a public object.
    */
    Route::get('/media/{bucket}/{key}', [MediaController::class, 'show'])
        ->where('key', '.*')
        ->middleware(['signed', 'throttle:api'])
        ->name('media.show');

    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:login');
    Route::post('/auth/refresh', [AuthController::class, 'refresh'])
        ->middleware('throttle:refresh');

    /*
    | Platform Admin Secret Login — path configured via PLATFORM_ADMIN_LOGIN_PATH env
    */
    $platformAdminPath = config('services.platform_admin_login_path', 'platform-secure-admin-login');
    Route::post('/auth/'.$platformAdminPath, [AuthController::class, 'platformLogin'])
        ->middleware('throttle:login')
        ->name('platform.admin.login');

    Route::post('/auth/register', [AuthController::class, 'register'])
        ->middleware('throttle:register');

    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:login');

    /*
    | Password Reset Requests — public (member/servant submits).
    | The new password is set by the Church Admin after approval —
    | there is no public token-based reset endpoint and no email flow.
    */
    Route::post('/password-reset-requests', [PasswordResetRequestController::class, 'submit'])
        ->middleware('throttle:login');

    Route::post('/auth/verify-email', [AuthController::class, 'verifyEmail'])
        ->middleware('throttle:verify-email');
    Route::post('/auth/resend-verification', [AuthController::class, 'resendVerification'])
        ->middleware('throttle:verify-email');

    Route::get('/qr/validate/{token}', [QRInviteController::class, 'validateToken'])
        ->middleware('throttle:invite-public');

    Route::get('/invite/{token}', [QRInviteController::class, 'details'])
        ->middleware('throttle:invite-public');

    /*
    | Church Applications — public registration
    */
    Route::post('/church-applications', [ChurchApplicationController::class, 'store'])
        ->middleware('throttle:register');
    Route::post('/church-applications/lookup', [ChurchApplicationController::class, 'lookup'])
        ->middleware('throttle:register');

});

/*
|--------------------------------------------------------------------------
| Authenticated Routes (v1)
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->middleware(['auth:sanctum', 'approval', 'throttle:api'])->group(function () {

    /*
    | Auth
    */
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::get('/auth/sessions', [AuthController::class, 'sessions']);
    Route::delete('/auth/sessions', [AuthController::class, 'revokeAllSessions'])
        ->middleware('throttle:sensitive');
    Route::delete('/auth/sessions/{sessionId}', [AuthController::class, 'revokeSession'])
        ->whereNumber('sessionId')
        ->middleware('throttle:sensitive');

    /*
    | Profile — own profile update (admin/servant direct, member via request)
    */
    Route::put('/profile', [ProfileUpdateRequestController::class, 'updateOwnProfile'])
        ->middleware('throttle:user-update');
    Route::post('/profile-update-requests', [ProfileUpdateRequestController::class, 'store'])
        ->middleware('throttle:sensitive');
    Route::get('/profile-update-requests/my', [ProfileUpdateRequestController::class, 'myRequests'])
        ->middleware('throttle:api');

    /*
    | Storage — direct file uploads to Supabase
    |   upload-profile-image → any authenticated user (own avatar)
    |   upload-event-image   → staff who can manage events
    |   upload/{bucket}, upload-document, replace/{bucket}, delete/{bucket
    |     → admin-managed generic endpoints (NOT used by the official SPA).
    |       They operate on the shared Supabase project (service-role key), so
    |       they are restricted to manage_users (admin / assistant / stage admin)
    |       to prevent any authenticated user from deleting arbitrary objects.
    */
    Route::post('/storage/upload/{bucket}', [StorageController::class, 'upload'])
        ->middleware(['permission:'.PermissionKey::ManageUsers->value, 'throttle:storage-upload']);
    Route::post('/storage/upload-profile-image', [StorageController::class, 'uploadProfileImage'])
        ->middleware('throttle:storage-upload');
    Route::post('/storage/upload-event-image', [StorageController::class, 'uploadEventImage'])
        ->middleware(['permission:'.PermissionKey::ManageEvents->value, 'event.scope', 'throttle:storage-upload']);
    Route::post('/storage/upload-document', [StorageController::class, 'uploadDocument'])
        ->middleware(['permission:'.PermissionKey::ManageUsers->value, 'throttle:storage-upload']);
    Route::post('/storage/replace/{bucket}', [StorageController::class, 'replaceFile'])
        ->middleware(['permission:'.PermissionKey::ManageUsers->value, 'throttle:storage-upload']);
    Route::delete('/storage/delete/{bucket}', [StorageController::class, 'delete'])
        ->middleware(['permission:'.PermissionKey::ManageUsers->value, 'throttle:storage-upload']);

    /*
    | Application Status — any authenticated user
    */
    Route::get('/application/status', [PendingDashboardController::class, 'status']);
    Route::get('/pending/status', [PendingDashboardController::class, 'status']);

    /*
    | Dashboard stats — aggregate data for admin home
    */
    Route::get('/dashboard/stats', [DashboardController::class, 'stats'])
        ->middleware('throttle:api');

    /*
    | Points — read heavy
    */
    Route::get('/points/balance', [PointController::class, 'balance'])
        ->middleware('throttle:points-read');
    Route::get('/points/history', [PointController::class, 'history'])
        ->middleware('throttle:points-read');
    Route::get('/points/leaderboard', [PointController::class, 'leaderboard'])
        ->middleware(['deny.gs', 'throttle:points-read']);

    /*
    | Leaderboards — read heavy
    */
    Route::get('/leaderboard/global', [LeaderboardController::class, 'global'])
        ->middleware(['deny.gs', 'throttle:points-read']);
    Route::get('/leaderboard/my-class', [LeaderboardController::class, 'myClass'])
        ->middleware(['deny.gs', 'throttle:points-read']);
    Route::get('/leaderboard/my-classes', [LeaderboardController::class, 'myClasses'])
        ->middleware(['deny.gs', 'permission:'.PermissionKey::ViewUsers->value, 'throttle:points-read']);
    Route::get('/leaderboard/stages', [LeaderboardController::class, 'stages'])
        ->middleware(['deny.gs', 'permission:'.PermissionKey::ViewUsers->value, 'throttle:points-read']);
    Route::get('/leaderboard/class/{classId}', [LeaderboardController::class, 'byClass'])
        ->middleware(['deny.gs', 'permission:'.PermissionKey::ViewUsers->value, 'throttle:points-read']);

    /*
    | Attendances — read heavy
    */
    Route::get('/attendances/history/{userId?}', [AttendanceController::class, 'history'])
        ->middleware('throttle:attendance-read');
    Route::get('/attendances/stage-stats', [AttendanceController::class, 'stageStats'])
        ->middleware('throttle:attendance-read');
    Route::get('/attendances/stats/{userId?}', [AttendanceController::class, 'stats'])
        ->middleware('throttle:attendance-read');

    /*
    | Member Profile — attendance + spiritual summary (admin/servant/member)
    */
    Route::get('/member-profile/{id}', [MemberProfileController::class, 'getProfile'])
        ->middleware('throttle:api');

    /*
        | Stages + Classes — read
        */
    Route::get('/stages', [StageController::class, 'index'])
        ->middleware('throttle:structure-read');
    Route::get('/stages/{id}', [StageController::class, 'show'])
        ->middleware('throttle:structure-read');
    Route::get('/stages/{id}/classes', [StageController::class, 'classes'])
        ->middleware('throttle:structure-read');

    Route::get('/classes', [ClasseController::class, 'index'])
        ->middleware('throttle:structure-read');
    Route::get('/classes/{id}', [ClasseController::class, 'show'])
        ->middleware('throttle:structure-read');

    /*
    | Structure — unified stages with classes grouped
    */
    Route::get('/structure/classes', [StructureController::class, 'classes'])
        ->middleware('throttle:structure-read');
    Route::get('/structure/my-classes', [StructureController::class, 'myClasses'])
        ->middleware('throttle:structure-read');
    Route::get('/structure/my-class-servants', [StructureController::class, 'myClassServants'])
        ->middleware('throttle:structure-read');
    Route::get('/structure/stages-with-classes', [StructureController::class, 'stagesWithClasses'])
        ->middleware('throttle:structure-read');

    /*
    | Events — read
    */
    Route::get('/events', [EventController::class, 'index'])
        ->middleware(['event.scope', 'throttle:event-read']);
    // Must be registered before /events/{id} so these are not treated as an id.
    Route::get('/events/my-registrations', [EventRegistrationController::class, 'my'])
        ->middleware(['event.scope', 'throttle:event-read']);
    Route::get('/events/my-assigned', [EventController::class, 'myAssigned'])
        ->middleware(['event.scope', 'throttle:event-read']);
    Route::get('/events/{id}', [EventController::class, 'show'])
        ->middleware(['event.scope', 'throttle:event-read']);
    Route::post('/events/{id}/track-view', [EventAnalyticsController::class, 'track'])
        ->middleware(['event.scope', 'throttle:event-read']);
    Route::post('/events/{id}/reactions', [EventAnalyticsController::class, 'react'])
        ->middleware(['event.scope', 'throttle:event-crud']);
    Route::delete('/events/{id}/reactions', [EventAnalyticsController::class, 'unreact'])
        ->middleware(['event.scope', 'throttle:event-crud']);

    /*
    | Events — member self-registration
    */
    /*
    | Events — member self-registration + own reservation requests.
    | Identity and tenant are derived from the authenticated user; members may
    | only act on their own behalf. Management endpoints stay behind
    | manage_event_registrations below.
    */
    Route::post('/events/{id}/register-self', [EventRegistrationController::class, 'selfRegister'])
        ->middleware(['event.scope', 'throttle:event-crud']);
    Route::post('/events/{id}/member-reservation-request', [EventRegistrationController::class, 'submitMemberReservationRequest'])
        ->middleware(['event.scope', 'throttle:event-crud']);

    /*
    | Member accommodation — approval-gated on the backend. Identity is derived
    | from the authenticated user; members can only view/select for themselves.
    */
    Route::get('/events/{id}/accommodation/my-view', [EventAccommodationController::class, 'memberView'])
        ->middleware(['event.scope', 'throttle:event-read']);
    Route::post('/events/{id}/accommodation/select-cell', [EventAccommodationController::class, 'selectCell'])
        ->middleware(['event.scope', 'throttle:event-crud']);

    /*
    | QR Invite Accept
    */
    Route::post('/invite/{token}/accept', [QRInviteController::class, 'accept'])
        ->middleware(['permission:'.PermissionKey::ManageInvites->value.','.PermissionKey::RecordAttendance->value, 'throttle:invite-accept']);

    /*
    | Notifications — any authenticated user
    */
    Route::get('/notifications', [NotificationController::class, 'index'])
        ->middleware('throttle:notification-read');
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])
        ->middleware('throttle:notification-read');
    Route::post('/notifications/{id}/mark-read', [NotificationController::class, 'markAsRead'])
        ->middleware('throttle:notification-read');
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead'])
        ->middleware('throttle:notification-read');

    /*
    | Attendance Contexts — read (active list, no auth restriction)
    */
    Route::get('/attendance-contexts', [AttendanceContextController::class, 'active'])
        ->middleware('auth:sanctum');

    /*
    | Daily Verse — read
    */
    Route::get('/verses', [DailyVerseController::class, 'index'])
        ->middleware(['deny.gs', 'throttle:verse-read']);
    Route::get('/verses/active', [DailyVerseController::class, 'getActive'])
        ->middleware(['deny.gs', 'throttle:verse-read']);
    Route::get('/verses/{id}', [DailyVerseController::class, 'show'])
        ->middleware(['deny.gs', 'throttle:verse-read']);

    /*
    | Feedback — member submit, any read own
    */
    Route::post('/feedback', [FeedbackController::class, 'submit'])
        ->middleware(['permission:'.PermissionKey::SubmitFeedback->value, 'throttle:feedback-submit']);
    Route::get('/feedback/mine', [FeedbackController::class, 'myFeedback'])
        ->middleware('throttle:feedback-read');
    Route::post('/feedback/{id}/mark-seen', [FeedbackController::class, 'markSeen'])
        ->middleware('throttle:feedback-read');

    /*
    | Daily Spiritual Records — member self-service + admin/servant read
    */
    Route::get('/spiritual-records', [DailySpiritualRecordController::class, 'index'])
        ->middleware('throttle:spiritual-record');
    Route::get('/spiritual-records/{activityDate}', [DailySpiritualRecordController::class, 'show'])
        ->middleware('throttle:spiritual-record');
    Route::post('/spiritual-records', [DailySpiritualRecordController::class, 'store'])
        ->middleware('throttle:spiritual-record');
    Route::delete('/spiritual-records/{activityDate}', [DailySpiritualRecordController::class, 'destroy'])
        ->middleware('throttle:spiritual-record');

    /*
    |--------------------------------------------------------------------------
    | Servant + Admin Routes (permission: view_users)
    |--------------------------------------------------------------------------
    */

    Route::middleware(['permission:'.PermissionKey::ViewUsers->value])->group(function () {

        /*
        | Class reads — the controller re-checks canAccessClass() on every
        | call, so a servant (or class secretary) only ever sees their own
        | class. These used to sit under manage_users, which made the class
        | detail screen unreachable for the people who actually serve in it.
        */
        Route::get('/classes/{id}/detail', [ClasseController::class, 'detail'])
            ->middleware('throttle:structure-read');
        Route::get('/classes/{id}/members', [ClasseController::class, 'members'])
            ->middleware('throttle:structure-read');
        Route::get('/classes/{id}/servants', [ClasseController::class, 'servants'])
            ->middleware('throttle:structure-read');

        /*
        | Events — CRUD
        */
        Route::post('/events', [EventController::class, 'store'])
            ->middleware(['event.scope', 'throttle:event-crud']);
        Route::put('/events/{id}', [EventController::class, 'update'])
            ->middleware(['event.scope', 'throttle:event-crud']);
        Route::patch('/events/{id}', [EventController::class, 'update'])
            ->middleware(['event.scope', 'throttle:event-crud']);
        Route::delete('/events/{id}', [EventController::class, 'destroy'])
            ->middleware(['event.scope', 'throttle:event-crud']);

        /*
        | Event Analytics — view_users permission + event scope (the event must
        | be reachable for the caller's stage/class authorization).
        */
        Route::get('/events/{id}/analytics/summary', [EventAnalyticsController::class, 'summary'])
            ->middleware(['event.scope', 'throttle:event-read']);
        Route::get('/events/{id}/analytics/viewed', [EventAnalyticsController::class, 'viewed'])
            ->middleware(['event.scope', 'throttle:event-read']);
        Route::get('/events/{id}/analytics/not-viewed', [EventAnalyticsController::class, 'notViewed'])
            ->middleware(['event.scope', 'throttle:event-read']);
        Route::get('/events/{id}/analytics/recipients', [EventAnalyticsController::class, 'recipients'])
            ->middleware(['event.scope', 'throttle:event-read']);
        Route::get('/events/{id}/analytics/reactions', [EventAnalyticsController::class, 'reactions'])
            ->middleware(['event.scope', 'throttle:event-read']);

        /*
        | Daily Verse — CRUD + activate
        */
        Route::post('/verses', [DailyVerseController::class, 'store'])
            ->middleware(['deny.gs', 'throttle:verse-crud']);
        Route::put('/verses/{id}', [DailyVerseController::class, 'update'])
            ->middleware(['deny.gs', 'throttle:verse-crud']);
        Route::delete('/verses/{id}', [DailyVerseController::class, 'destroy'])
            ->middleware(['deny.gs', 'throttle:verse-crud']);
        Route::post('/verses/{id}/activate', [DailyVerseController::class, 'activate'])
            ->middleware(['deny.gs', 'throttle:verse-crud']);

        /*
        | QR Invites
        */
        Route::post('/qr/invites', [QRInviteController::class, 'store'])
            ->middleware('throttle:invite-generate');
        Route::get('/qr/invites', [QRInviteController::class, 'index']);
        Route::post('/qr/invites/{id}/revoke', [QRInviteController::class, 'revoke'])
            ->middleware('throttle:invite-manage');
        Route::post('/qr/invites/{id}/rotate', [QRInviteController::class, 'rotate'])
            ->middleware('throttle:invite-manage');

        /*
        | Attendance — record + read + lookup + context analytics
        */
        Route::get('/attendances/lookup/{qrToken}', [AttendanceController::class, 'lookupByToken']);
        Route::get('/attendances/lookup-member-id/{memberId}', [AttendanceController::class, 'lookupByMemberId']);
        Route::get('/attendances/search-members', [AttendanceController::class, 'searchMembers'])
            ->middleware('throttle:attendance-read');
        Route::post('/attendances/record', [AttendanceController::class, 'record'])
            ->middleware('throttle:attendance-record');
        Route::post('/attendances/record-by-member-id', [AttendanceController::class, 'recordByMemberId'])
            ->middleware('throttle:attendance-record');
        Route::get('/attendances/today', [AttendanceController::class, 'today'])
            ->middleware('throttle:attendance-read');
        Route::get('/attendances/by-class/{classYearId}', [AttendanceController::class, 'byClass'])
            ->middleware('throttle:attendance-read');
        Route::get('/attendances/context-summary', [AttendanceController::class, 'contextSummary'])
            ->middleware('throttle:attendance-read');
        Route::get('/attendances/context-details', [AttendanceController::class, 'contextDetails'])
            ->middleware('throttle:attendance-read');

        Route::get('/attendances/filtered', [AttendanceController::class, 'filtered'])
            ->middleware('throttle:attendance-read');
        Route::get('/attendances/absent-members', [AttendanceController::class, 'absentMembers'])
            ->middleware(['deny.gs', 'throttle:attendance-read']);

        /*
        | User — members list + detail (servants can view their members)
        */
        Route::get('/users/members/{servantId?}', [UserController::class, 'members'])
            ->middleware('throttle:user-list');
        Route::get('/users/member-detail/{id}', [UserController::class, 'show'])
            ->middleware('throttle:user-list');

        /*
        | User — servants list (eligible Responsible Servants for events)
        */
        Route::get('/users/servants', [UserController::class, 'servants'])
            ->middleware('throttle:user-list');

        /*
        | Feedback — read / resolve / reply / show
        */
        Route::get('/feedback', [FeedbackController::class, 'index'])
            ->middleware(['deny.gs', 'throttle:feedback-read']);
        Route::get('/feedback/{id}', [FeedbackController::class, 'show'])
            ->middleware(['deny.gs', 'throttle:feedback-read']);
        Route::patch('/feedback/{id}/resolve', [FeedbackController::class, 'resolve'])
            ->middleware(['deny.gs', 'throttle:feedback-read']);
        Route::post('/feedback/{id}/reply', [FeedbackController::class, 'reply'])
            ->middleware(['deny.gs', 'throttle:feedback-read']);

        /*
        | Attendance Contexts — Management CRUD
        */
        Route::get('/attendance-contexts/manage', [AttendanceContextController::class, 'index'])
            ->middleware('throttle:attendance-context-crud');
        Route::get('/attendance-contexts/{id}', [AttendanceContextController::class, 'show'])
            ->middleware('throttle:attendance-context-crud');
        Route::post('/attendance-contexts', [AttendanceContextController::class, 'store'])
            ->middleware('throttle:attendance-context-crud');
        Route::put('/attendance-contexts/{id}', [AttendanceContextController::class, 'update'])
            ->middleware('throttle:attendance-context-crud');
        Route::patch('/attendance-contexts/{id}/toggle-active', [AttendanceContextController::class, 'toggleActive'])
            ->middleware('throttle:attendance-context-crud');
        Route::delete('/attendance-contexts/{id}', [AttendanceContextController::class, 'destroy'])
            ->middleware('throttle:attendance-context-crud');

        /*
        | Profile Update Requests — servant/admin review
        */
        Route::get('/profile-update-requests', [ProfileUpdateRequestController::class, 'index'])
            ->middleware('throttle:api');
        Route::get('/profile-update-requests/{id}', [ProfileUpdateRequestController::class, 'show'])
            ->middleware('throttle:api');
        Route::post('/profile-update-requests/{id}/approve', [ProfileUpdateRequestController::class, 'approve'])
            ->middleware('throttle:sensitive');
        Route::post('/profile-update-requests/{id}/reject', [ProfileUpdateRequestController::class, 'reject'])
            ->middleware('throttle:sensitive');
    });

    /*
    |--------------------------------------------------------------------------
    | Event Registrations — permission: manage_event_registrations
    | (admin, assistant admin, servant)
    |--------------------------------------------------------------------------
    */

    Route::middleware(['permission:'.PermissionKey::ManageEventRegistrations->value, 'event.scope'])->group(function () {
        Route::get('/events/{id}/registrations', [EventRegistrationController::class, 'index'])
            ->middleware('throttle:event-read');

        Route::post('/events/{id}/registrations', [EventRegistrationController::class, 'store'])
            ->middleware('throttle:event-crud');
        // Static segment before {regId} params
        Route::post('/events/{id}/registrations/check-in-by-token', [EventRegistrationController::class, 'checkInByToken'])
            ->middleware('throttle:attendance-record');

        Route::post('/events/{id}/registrations/{regId}/check-in', [EventRegistrationController::class, 'checkIn'])
            ->middleware('throttle:attendance-record');
        Route::post('/events/{id}/registrations/{regId}/undo-check-in', [EventRegistrationController::class, 'undoCheckIn'])
            ->middleware('throttle:attendance-record');
        Route::post('/events/{id}/registrations/{regId}/assign-bus', [EventRegistrationController::class, 'assignBus'])
            ->middleware('throttle:event-crud');

        Route::post('/events/{id}/registrations/{regId}/confirm', [EventRegistrationController::class, 'confirm'])
            ->middleware('throttle:event-crud');
        Route::post('/events/{id}/registrations/{regId}/cancel', [EventRegistrationController::class, 'cancel'])
            ->middleware('throttle:event-crud');
        Route::post('/events/{id}/registrations/{regId}/waitlist', [EventRegistrationController::class, 'waitlist'])
            ->middleware('throttle:event-crud');

        /*
         | Reservation Requests list — for Conference/Trip accommodation CRM.
         | (The old reservation-request submit/approve/reject/complete routes
         | were removed: they pointed at controller methods that no longer
         | exist. The live flow is member-reservation-request + /registrations
         | /{regId}/approve|reject via EventReservationController.)
         */
        Route::middleware(['permission:'.PermissionKey::ManageEventRegistrations->value])->group(function () {
            Route::get('/events/{id}/reservation-requests', [EventRegistrationController::class, 'getEventReservationRequests'])
                ->middleware('throttle:event-read');
        });

        /*
         |--------------------------------------------------------------------------
         | Event Lifecycle + Schedule — permission: manage_events
         |--------------------------------------------------------------------------
         */
        /*
         | Buses for trips
         */
        Route::get('/events/{id}/buses', [EventBusController::class, 'index'])
            ->middleware('throttle:event-read');
        Route::post('/events/{id}/buses', [EventBusController::class, 'store'])
            ->middleware('throttle:event-crud');
        Route::put('/events/{id}/buses/{busId}', [EventBusController::class, 'update'])
            ->middleware('throttle:event-crud');
        Route::patch('/events/{id}/buses/{busId}', [EventBusController::class, 'update'])
            ->middleware('throttle:event-crud');
        Route::delete('/events/{id}/buses/{busId}', [EventBusController::class, 'destroy'])
            ->middleware('throttle:event-crud');

        /*
        | Event Reservations — approve / reject
        */
        Route::post('/events/{id}/registrations/{regId}/approve', [EventReservationController::class, 'approve'])
            ->middleware('throttle:event-crud');
        Route::post('/events/{id}/registrations/{regId}/reject', [EventReservationController::class, 'reject'])
            ->middleware('throttle:event-crud');

        /*
        | Event Accommodation — rooms, cells, assignments
        */
        Route::get('/events/{id}/accommodation/dashboard', [EventAccommodationController::class, 'dashboard'])
            ->middleware('throttle:event-read');
        Route::get('/events/{id}/accommodation/rooms', [EventAccommodationController::class, 'roomsIndex'])
            ->middleware('throttle:event-read');
        Route::post('/events/{id}/accommodation/rooms', [EventAccommodationController::class, 'roomsStore'])
            ->middleware('throttle:event-crud');
        Route::get('/events/{id}/accommodation/rooms/{roomId}', [EventAccommodationController::class, 'roomsShow'])
            ->middleware('throttle:event-read');
        Route::put('/events/{id}/accommodation/rooms/{roomId}', [EventAccommodationController::class, 'roomsUpdate'])
            ->middleware('throttle:event-crud');
        Route::patch('/events/{id}/accommodation/rooms/{roomId}', [EventAccommodationController::class, 'roomsUpdate'])
            ->middleware('throttle:event-crud');
        Route::delete('/events/{id}/accommodation/rooms/{roomId}', [EventAccommodationController::class, 'roomsDestroy'])
            ->middleware('throttle:event-crud');
        Route::post('/events/{id}/accommodation/assign', [EventAccommodationController::class, 'assign'])
            ->middleware('throttle:event-crud');
        Route::delete('/events/{id}/accommodation/registrations/{regId}', [EventAccommodationController::class, 'removeAccommodation'])
            ->middleware('throttle:event-crud');
        Route::get('/events/{id}/accommodation/unaccommodated', [EventAccommodationController::class, 'unaccommodated'])
            ->middleware('throttle:event-read');
    });

    /*
    |--------------------------------------------------------------------------
    | Event Payments — permission: manage_event_payments (stage admin tier)
    |--------------------------------------------------------------------------
    */

    Route::middleware(['permission:'.PermissionKey::ManageEventPayments->value, 'event.scope'])->group(function () {
        Route::get('/events/{id}/payments', [EventPaymentController::class, 'index'])
            ->middleware('throttle:event-read');
        Route::post('/events/{id}/registrations/{regId}/payments', [EventPaymentController::class, 'store'])
            ->middleware('throttle:sensitive');
        Route::post('/events/{id}/registrations/{regId}/payments/{paymentId}/refund', [EventPaymentController::class, 'refund'])
            ->middleware('throttle:sensitive');
    });

    /*
    |--------------------------------------------------------------------------
    | Event Dashboard + Reports — permission: view_event_reports
    |--------------------------------------------------------------------------
    */

    Route::middleware(['permission:'.PermissionKey::ViewEventReports->value, 'event.scope'])->group(function () {
        Route::get('/events/{id}/dashboard', [EventDashboardController::class, 'dashboard'])
            ->middleware('throttle:event-read');
        Route::get('/events/{id}/reports/participants', [EventDashboardController::class, 'participantsReport'])
            ->middleware('throttle:event-read');
        Route::get('/events/{id}/reports/financial', [EventDashboardController::class, 'financialReport'])
            ->middleware('throttle:event-read');
        Route::get('/events/{id}/reports/attendance', [EventDashboardController::class, 'attendanceReport'])
            ->middleware('throttle:event-read');
    });

    /*
    |--------------------------------------------------------------------------
    | Event Lifecycle + Schedule — permission: manage_events
    |--------------------------------------------------------------------------
    */

    Route::middleware(['permission:'.PermissionKey::ManageEvents->value, 'event.scope'])->group(function () {
        Route::post('/events/{id}/publish', [EventController::class, 'publish'])
            ->middleware('throttle:event-crud');
        Route::post('/events/{id}/close-registration', [EventController::class, 'closeRegistration'])
            ->middleware('throttle:event-crud');
        Route::post('/events/{id}/reopen-registration', [EventController::class, 'reopenRegistration'])
            ->middleware('throttle:event-crud');
        Route::post('/events/{id}/cancel', [EventController::class, 'cancel'])
            ->middleware('throttle:event-crud');
        Route::post('/events/{id}/complete', [EventController::class, 'complete'])
            ->middleware('throttle:event-crud');
        Route::post('/events/{id}/duplicate', [EventController::class, 'duplicate'])
            ->middleware('throttle:event-crud');

        /*
        | Conference schedule — sessions + speakers
        */
        Route::get('/events/{id}/sessions', [EventScheduleController::class, 'sessionsIndex'])
            ->middleware('throttle:event-read');
        Route::post('/events/{id}/sessions', [EventScheduleController::class, 'sessionsStore'])
            ->middleware('throttle:event-crud');
        Route::put('/events/{id}/sessions/{sessionId}', [EventScheduleController::class, 'sessionsUpdate'])
            ->middleware('throttle:event-crud');
        Route::patch('/events/{id}/sessions/{sessionId}', [EventScheduleController::class, 'sessionsUpdate'])
            ->middleware('throttle:event-crud');
        Route::delete('/events/{id}/sessions/{sessionId}', [EventScheduleController::class, 'sessionsDestroy'])
            ->middleware('throttle:event-crud');

        Route::get('/events/{id}/speakers', [EventScheduleController::class, 'speakersIndex'])
            ->middleware('throttle:event-read');
        Route::post('/events/{id}/speakers', [EventScheduleController::class, 'speakersStore'])
            ->middleware('throttle:event-crud');
        Route::put('/events/{id}/speakers/{speakerId}', [EventScheduleController::class, 'speakersUpdate'])
            ->middleware('throttle:event-crud');
        Route::patch('/events/{id}/speakers/{speakerId}', [EventScheduleController::class, 'speakersUpdate'])
            ->middleware('throttle:event-crud');
        Route::delete('/events/{id}/speakers/{speakerId}', [EventScheduleController::class, 'speakersDestroy'])
            ->middleware('throttle:event-crud');
    });

    /*
    | My Class Servants — any authenticated user (members need this to see contacts)
    | Placed here before manage_users group to avoid /users/{id} catching it.
    */
    Route::get('/users/my-class-servants', [StructureController::class, 'myClassServants'])
        ->middleware('throttle:user-list');

    /*
    |--------------------------------------------------------------------------
    | Admin Routes (permission: manage_users)
    |--------------------------------------------------------------------------
    */

    Route::middleware(['permission:'.PermissionKey::ManageUsers->value])->group(function () {

        /*
        | Password Reset Requests — admin review.
        | Approve → Admin sets the new password directly (reset-password).
        */
        Route::get('/password-reset-requests', [PasswordResetRequestController::class, 'index'])
            ->middleware('throttle:api');
        Route::get('/password-reset-requests/{id}', [PasswordResetRequestController::class, 'show'])
            ->middleware('throttle:api');
        Route::post('/password-reset-requests/{id}/approve', [PasswordResetRequestController::class, 'approve'])
            ->middleware('throttle:sensitive');
        Route::post('/password-reset-requests/{id}/reject', [PasswordResetRequestController::class, 'reject'])
            ->middleware('throttle:sensitive');
        Route::post('/password-reset-requests/{id}/reset-password', [PasswordResetRequestController::class, 'resetPassword'])
            ->middleware('throttle:sensitive');

        /*
        | User management
        |
        | NOTE: the former `GET /users/{id}/servants` route was removed —
        | its {id} segment was ignored server-side (the action always derived
        | scope from the authenticated caller), which made the contract
        | misleading. `GET /users/servants` (below) is the supported endpoint.
        */
        Route::post('/users/{id}/promote', [UserController::class, 'promote'])
            ->middleware('throttle:sensitive');
        Route::post('/users/{id}/demote', [UserController::class, 'demote'])
            ->middleware('throttle:sensitive');

        Route::get('/users', [UserController::class, 'index'])
            ->middleware('throttle:user-list');
        Route::get('/users/{id}', [UserController::class, 'show'])
            ->middleware('throttle:user-list');
        Route::post('/users', [UserController::class, 'store'])
            ->middleware('throttle:user-create');
        Route::put('/users/{id}', [UserController::class, 'update'])
            ->middleware('throttle:user-update');
        Route::patch('/users/{id}', [UserController::class, 'update'])
            ->middleware('throttle:user-update');
        Route::delete('/users/{id}', [UserController::class, 'destroy'])
            ->middleware('throttle:user-delete');

        /*
        | Stages — full CRUD
        */
        Route::post('/stages', [StageController::class, 'store'])
            ->middleware('throttle:structure-crud');
        Route::post('/stages/bulk', [StageController::class, 'bulkCreate'])
            ->middleware('throttle:structure-crud');
        Route::put('/stages/{id}', [StageController::class, 'update'])
            ->middleware('throttle:structure-crud');
        Route::patch('/stages/{id}', [StageController::class, 'update'])
            ->middleware('throttle:structure-crud');
        Route::delete('/stages/{id}', [StageController::class, 'destroy'])
            ->middleware('throttle:structure-crud');

        /*
        | Classes — full CRUD + assignments + order
        */
        Route::post('/stages/{id}/classes/bulk', [ClasseController::class, 'bulkCreate'])
            ->middleware('throttle:structure-crud');
        Route::post('/classes', [ClasseController::class, 'store'])
            ->middleware('throttle:structure-crud');
        Route::put('/classes/{id}', [ClasseController::class, 'update'])
            ->middleware('throttle:structure-crud');
        Route::patch('/classes/{id}', [ClasseController::class, 'update'])
            ->middleware('throttle:structure-crud');
        Route::delete('/classes/{id}', [ClasseController::class, 'destroy'])
            ->middleware('throttle:structure-crud');

        Route::post('/classes/{id}/assign-servant', [ClasseController::class, 'assignServant'])
            ->middleware('throttle:structure-crud');
        Route::post('/classes/{id}/remove-servant', [ClasseController::class, 'removeServant'])
            ->middleware('throttle:structure-crud');
        Route::post('/classes/{id}/move-servant', [ClasseController::class, 'moveServant'])
            ->middleware('throttle:structure-crud');
        Route::post('/classes/{id}/assign-secretary', [ClasseController::class, 'assignSecretary'])
            ->middleware('throttle:structure-crud');
        Route::post('/classes/{id}/remove-secretary', [ClasseController::class, 'removeSecretary'])
            ->middleware('throttle:structure-crud');
        Route::get('/classes/{id}/eligible-secretaries', [ClasseController::class, 'eligibleSecretaries'])
            ->middleware('throttle:structure-read');
        Route::post('/classes/{id}/assign-member', [ClasseController::class, 'assignMember'])
            ->middleware('throttle:structure-crud');
        Route::post('/classes/reorder', [ClasseController::class, 'updateOrder'])
            ->middleware('throttle:structure-crud');

        /*
        | QR token regeneration — sensitive
        */
        Route::post('/users/{id}/regenerate-qr-token', [UserController::class, 'regenerateAttendanceToken'])
            ->middleware('throttle:qr-regenerate');

        /*
        | Churches — admin list
        */
        Route::get('/churches', function () {
            $user = request()->user();

            $query = Church::withCount('users');

            if (! $user->isPlatformAdmin()) {
                $query->where('id', $user->church_id);
            }

            return response()->json([
                'data' => $query->get()->map(fn ($c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'slug' => $c->slug,
                    'member_count' => $c->users_count,
                    'is_active' => $c->is_active,
                    'created_at' => $c->created_at->toISOString(),
                ]),
            ]);
        })->middleware('throttle:user-list');

    });

    /*
    |--------------------------------------------------------------------------
    | Points — read other user (admin: manage_users, servant: view_points)
    |--------------------------------------------------------------------------
    */
    Route::middleware(['permission:'.PermissionKey::ManageUsers->value.','.PermissionKey::ViewPoints->value])->group(function () {
        Route::get('/points/user/{userId}/balance', [PointController::class, 'userBalance'])
            ->middleware('throttle:points-read');
        Route::get('/points/user/{userId}/history', [PointController::class, 'userHistory'])
            ->middleware('throttle:points-read');
    });

    /*
    |--------------------------------------------------------------------------
    | Bonus Points — admin & servant (outside manage_users so servants can access)
    |--------------------------------------------------------------------------
    */
    Route::post('/points/bonus', [PointController::class, 'addBonusPoints'])
        ->middleware(['permission:'.PermissionKey::ManageUsers->value.','.PermissionKey::ViewPoints->value, 'throttle:attendance-record']);

    /*
    | Own QR token regeneration — user scoped
    */
    Route::post('/users/regenerate-qr-token', [UserController::class, 'regenerateOwnQrToken'])
        ->middleware('throttle:qr-regenerate');
});

/*
|--------------------------------------------------------------------------
| Membership Request Routes
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    Route::post('/membership-requests', [MembershipRequestController::class, 'store'])
        ->middleware('throttle:membership-request');

    Route::middleware(['auth:sanctum', 'approval', 'throttle:api'])->group(function () {

        Route::middleware(['permission:'.PermissionKey::ManageMembershipRequests->value])->group(function () {
            Route::get('/membership-requests', [MembershipRequestController::class, 'index']);
            Route::get('/membership-requests/{id}', [MembershipRequestController::class, 'show']);
            Route::post('/membership-requests/{id}/approve', [MembershipRequestController::class, 'approve'])
                ->middleware('throttle:sensitive');
            Route::post('/membership-requests/{id}/reject', [MembershipRequestController::class, 'reject'])
                ->middleware('throttle:sensitive');
        });
    });
});

/*
|--------------------------------------------------------------------------
| Platform Admin Routes (v1)
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->middleware(['auth:sanctum', 'approval', 'role:'.UserRole::PlatformAdmin->value, 'throttle:api'])->group(function () {

    Route::get('/platform/dashboard', [PlatformController::class, 'dashboard']);

    /*
    | Churches — platform admin listing for deletion
    */
    Route::get('/platform/churches/deleted-history', [ChurchDeletionController::class, 'deletedHistory']);
    Route::get('/platform/churches/{id}/deleted-detail', [ChurchDeletionController::class, 'deletedDetail']);

    Route::get('/platform/churches', function () {
        $churches = Church::withTrashed()->withCount('users')->get();

        return response()->json([
            'data' => $churches->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'slug' => $c->slug,
                'member_count' => $c->users_count,
                'is_active' => $c->is_active,
                'is_deleted' => $c->trashed(),
                'deleted_at' => $c->deleted_at?->toISOString(),
                'is_recoverable' => $c->trashed() ? $c->isRecoverable() : false,
                'days_until_purge' => $c->trashed() ? $c->daysUntilPurge() : null,
                'recoverable_until' => $c->recoverable_until?->toISOString(),
                'created_at' => $c->created_at->toISOString(),
            ]),
        ]);
    });

    Route::get('/platform/applications', [PlatformController::class, 'applications']);
    Route::get('/platform/applications/{id}', [PlatformController::class, 'showApplication']);
    Route::post('/platform/applications/{id}/approve', [PlatformController::class, 'approve']);
    Route::post('/platform/applications/{id}/reject', [PlatformController::class, 'reject']);

    /*
    | Church Deletion & Decommission — platform admin only
    |
    | Re-authentication is enforced per request by DeleteChurchRequest:
    | platform-admin gate, an exact "DELETE CHURCH" confirmation, and the
    | caller's password verified with Hash::check. It is deliberately not
    | middleware — the password travels in the request body of each
    | destructive call, so there is nothing to add here.
    */
    Route::get('/platform/churches/{id}/deletion-summary', [ChurchDeletionController::class, 'summary'])
        ->middleware('throttle:api');

    Route::post('/platform/churches/{id}/soft-delete', [ChurchDeletionController::class, 'softDelete'])
        ->middleware('throttle:sensitive');

    Route::post('/platform/churches/{id}/restore', [ChurchDeletionController::class, 'restore'])
        ->middleware('throttle:sensitive');

    Route::post('/platform/churches/{id}/hard-delete', [ChurchDeletionController::class, 'hardDelete'])
        ->middleware('throttle:sensitive');

});
