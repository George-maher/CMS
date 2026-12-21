<?php

namespace App\Services;

use App\Contracts\EmailServiceInterface;
use App\Jobs\SendEmailJob;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class EmailService implements EmailServiceInterface
{
    public function sendPasswordReset(User $user, string $token): void
    {
        /** @var string $frontendUrl */
        $frontendUrl = config('app.frontend_url');
        $resetUrl = $frontendUrl.'/reset-password?'.http_build_query([
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ]);

        dispatch(new SendEmailJob(
            user: $user,
            subjectText: $user->preferredLocale() === 'ar'
                ? 'إعادة تعيين كلمة المرور'
                : 'Reset Your Password',
            viewName: 'emails.password-reset',
            viewData: ['resetUrl' => $resetUrl, 'token' => $token],
        ));
    }

    public function sendInviteEmail(User $user, string $inviteUrl): void
    {
        dispatch(new SendEmailJob(
            user: $user,
            subjectText: $user->preferredLocale() === 'ar'
                ? 'دعوة للانضمام إلى نظام إدارة الكنيسة'
                : 'Invitation to Join Church Management System',
            viewName: 'emails.invite',
            viewData: ['inviteUrl' => $inviteUrl],
        ));
    }

    public function sendNotification(User $user, string $subject, string $content): void
    {
        dispatch(new SendEmailJob(
            user: $user,
            subjectText: $subject,
            viewName: 'emails.notification',
            viewData: ['content' => $content],
        ));
    }

    public function sendFeedbackReply(User $user, string $feedbackMessage, string $replyMessage): void
    {
        dispatch(new SendEmailJob(
            user: $user,
            subjectText: $user->preferredLocale() === 'ar'
                ? 'تم الرد على ملاحظاتك'
                : 'Your Feedback Has a Reply',
            viewName: 'emails.feedback-reply',
            viewData: [
                'feedbackMessage' => $feedbackMessage,
                'replyMessage' => $replyMessage,
            ],
        ));
    }

    public function sendWelcomeEmail(User $user): void
    {
        /** @var string $frontendUrl */
        $frontendUrl = config('app.frontend_url');
        $loginUrl = $frontendUrl.'/login';

        dispatch(new SendEmailJob(
            user: $user,
            subjectText: $user->preferredLocale() === 'ar'
                ? 'مرحباً بك في نظام إدارة الكنيسة'
                : 'Welcome to Church Management System',
            viewName: 'emails.welcome',
            viewData: ['loginUrl' => $loginUrl],
        ));
    }

    public function sendRegistrationSubmitted(User $user): void
    {
        dispatch(new SendEmailJob(
            user: $user,
            subjectText: $user->preferredLocale() === 'ar'
                ? 'تم تقديم طلب التسجيل'
                : 'Registration Submitted Successfully',
            viewName: 'emails.registration-submitted',
            viewData: [],
        ));
    }

    public function sendApplicationApproved(User $user, string $churchName): void
    {
        /** @var string $frontendUrl */
        $frontendUrl = config('app.frontend_url');
        $dashboardUrl = $frontendUrl.'/admin';

        dispatch(new SendEmailJob(
            user: $user,
            subjectText: $user->preferredLocale() === 'ar'
                ? 'تم الموافقة على طلب تسجيل الكنيسة'
                : 'Your Church Registration Has Been Approved',
            viewName: 'emails.application-approved',
            viewData: [
                'churchName' => $churchName,
                'dashboardUrl' => $dashboardUrl,
            ],
        ));
    }

    /**
     * Send an in-app notification + queued email to the General Secretary(s)
     * of the given church so they can review a pending request.
     *
     * The caller already has the church_id and the requester's email/name;
     * this method resolves the active GS and dispatches the queued job that
     * renders and sends the actual message. If no GS exists the job is skipped
     * with a warning and no exception is thrown.
     */
    public function sendApprovalRequestSubmitted(int $churchId, string $requesterEmail, string $requesterName): void
    {
        /** @var string $frontendUrl */
        $frontendUrl = config('app.frontend_url');

        /** @var Collection<int, User> $admins */
        $admins = collect(User::whereIn('role', ['admin', 'assistant_admin'])
            ->where('church_id', $churchId)
            ->where('is_active', true)
            ->get());

        if ($admins->count() === 0) {
            Log::warning('No active GS found to receive approval request', [
                'church_id' => $churchId,
                'requester_email' => $requesterEmail,
                'requester_name' => $requesterName,
            ]);

            return;
        }

        foreach ($admins as $admin) {
            try {
                Notification::create([
                    'user_id' => $admin->id,
                    'church_id' => $churchId,
                    'title' => __('profile_update_requests.approval_request_submitted_title'),
                    'body' => __('profile_update_requests.approval_request_submitted_body', [
                        'name' => $requesterName,
                        'email' => $requesterEmail,
                    ]),
                    'type' => 'approval_request',
                ]);

                $dashboardUrl = $frontendUrl.'/admin';

                dispatch(new SendEmailJob(
                    user: $admin,
                    subjectText: $admin->preferredLocale() === 'ar'
                        ? 'طلب موافقة جديد'
                        : 'New Approval Request Submitted',
                    viewName: 'emails.approval-request',
                    viewData: [
                        'requesterName' => $requesterName,
                        'requesterEmail' => $requesterEmail,
                        'churchId' => $churchId,
                        'dashboardUrl' => $dashboardUrl,
                    ],
                ));
            } catch (\Exception $e) {
                Log::warning('Failed to create approval request notification or email for admin', [
                    'admin_id' => $admin->id,
                    'church_id' => $churchId,
                    'requester_email' => $requesterEmail,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    public function sendApplicationRejected(User $user, string $reason): void
    {
        dispatch(new SendEmailJob(
            user: $user,
            subjectText: $user->preferredLocale() === 'ar'
                ? 'تحديث طلب تسجيل الكنيسة'
                : 'Church Registration Update',
            viewName: 'emails.application-rejected',
            viewData: ['reason' => $reason],
        ));
    }

    public function sendAttendanceNotification(User $user, string $className, string $date): void
    {
        dispatch(new SendEmailJob(
            user: $user,
            subjectText: $user->preferredLocale() === 'ar'
                ? 'تم تسجيل حضورك'
                : 'Attendance Recorded',
            viewName: 'emails.attendance-notification',
            viewData: [
                'className' => $className,
                'date' => $date,
            ],
        ));
    }

    public function sendEventNotification(User $user, string $eventName, string $eventDate, string $eventUrl): void
    {
        dispatch(new SendEmailJob(
            user: $user,
            subjectText: $user->preferredLocale() === 'ar'
                ? 'حدث جديد: '.$eventName
                : 'New Event: '.$eventName,
            viewName: 'emails.event-notification',
            viewData: [
                'eventName' => $eventName,
                'eventDate' => $eventDate,
                'eventUrl' => $eventUrl,
            ],
        ));
    }
}
