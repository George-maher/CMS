<?php

namespace App\Services;

use App\Contracts\FileUploadServiceInterface;
use App\Contracts\MembershipRequestRepositoryInterface;
use App\Contracts\MembershipRequestServiceInterface;
use App\Contracts\NotificationServiceInterface;
use App\Enums\UserRole;
use App\Models\MembershipRequest;
use App\Models\Scopes\ChurchScope;
use App\Models\Scopes\UserTenantScope;
use App\Models\User;
use App\Support\PlainText;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MembershipRequestService implements MembershipRequestServiceInterface
{
    public function __construct(
        private readonly MembershipRequestRepositoryInterface $repository,
        private readonly FileUploadServiceInterface $fileUploadService,
        private readonly NotificationServiceInterface $notificationService,
        private readonly RoleAssignmentService $roleAssignment,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{request: mixed, message: string}
     */
    public function submit(array $data, int $churchId): array
    {
        /** @var string $email */
        $email = $data['email'];

        // Email is globally unique in membership_requests, so look it up
        // globally (not just within one church) to avoid hitting the unique
        // constraint and producing a 500.
        $existing = MembershipRequest::withoutGlobalScope(ChurchScope::class)
            ->where('email', $email)
            ->first();

        if ($existing && $existing->isPending()) {
            throw ValidationException::withMessages([
                'email' => ['A pending request already exists for this email.'],
            ]);
        }

        // A registered user with this email means the email is already in use,
        // regardless of which church they belong to. Emails are globally
        // unique, so this lookup deliberately drops the tenant scope.
        $existingUser = User::withoutGlobalScope(UserTenantScope::class)
            ->where('email', $email)->first();

        if ($existingUser) {
            throw ValidationException::withMessages([
                'email' => [__('membership_request.email_in_use')],
            ]);
        }

        $fileUrl = null;
        $file = $data['file'] ?? null;
        if ($file instanceof UploadedFile) {
            $path = $this->fileUploadService->upload($file, 'uploads/join-requests');
            $fileUrl = $this->fileUploadService->url($path);
        }

        // If a previous (rejected) request exists for this email, reopen it
        // instead of creating a duplicate row (which would violate the unique
        // email constraint).
        if ($existing) {
            $existing->update([
                'church_id' => $churchId,
                'name' => $data['name'],
                'phone' => $data['phone'] ?? null,
                'birthday' => $data['birthday'] ?? null,
                'address' => $data['address'] ?? null,
                'preferred_role' => $data['preferred_role'] ?? 'member',
                'file_url' => $fileUrl ?? $existing->file_url,
                'status' => 'pending',
                'rejection_reason' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
            ]);

            return [
                'request' => $existing->fresh(),
                'message' => 'Your request has been submitted. Once approved, you will be able to log in.',
            ];
        }

        $request = $this->repository->create([
            'church_id' => $churchId,
            'name' => $data['name'],
            'email' => $email,
            'phone' => $data['phone'] ?? null,
            'birthday' => $data['birthday'] ?? null,
            'address' => $data['address'] ?? null,
            'preferred_role' => $data['preferred_role'] ?? 'member',
            'file_url' => $fileUrl,
            'status' => 'pending',
        ]);

        return [
            'request' => $request,
            'message' => 'Your request has been submitted. Once approved, you will be able to log in.',
        ];
    }

    /** @return array{user: User, message: string} */
    public function approve(int $id, int $adminId): array
    {
        $admin = User::find($adminId);
        if (! $admin) {
            throw ValidationException::withMessages([
                'admin' => ['Admin not found.'],
            ]);
        }

        $request = $this->repository->findById($id);

        if (! $request || ! $request->isPending()) {
            throw ValidationException::withMessages([
                'request' => ['This request is not pending.'],
            ]);
        }

        if ($request->church_id !== $admin->church_id) {
            throw ValidationException::withMessages([
                'request' => ['This request does not belong to your church.'],
            ]);
        }

        // The request expresses a preference; the reviewer's authority decides
        // whether that role may be provisioned at all. A servant invite cannot
        // be turned into leadership just because the applicant asked for it.
        $role = $request->preferred_role === 'servant' ? UserRole::Servant : UserRole::Member;
        $this->roleAssignment->assertProvisioningRole($admin, $role);

        // Reject stored markup through the membership approval path (defense-in-depth)
        if (! PlainText::isValid($request->name)) {
            throw ValidationException::withMessages([
                'name' => __('validation.plain_text', ['attribute' => 'name']),
            ]);
        }

        $user = DB::transaction(function () use ($request, $admin, $role) {
            $request->update([
                'status' => 'approved',
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);

            $tmpPassword = Str::random(40);

            return User::create([
                'church_id' => $request->church_id,
                'name' => $request->name,
                'email' => $request->email,
                'password' => bcrypt($tmpPassword),
                'role' => $role,
                'application_status' => 'approved',
                'is_active' => true,
                'phone' => $request->phone,
                'birthday' => $request->birthday,
                'address' => $request->address,
            ]);
        });

        /** @var int $memUserId */
        $memUserId = $user->id;
        $this->notificationService->create(
            userId: $memUserId,
            churchId: $request->church_id,
            title: 'Request Approved',
            body: 'Your request to join has been approved. You can now log in to the system.',
            type: 'membership_approved',
        );

        return [
            'user' => $user,
            'message' => 'Request approved. The new user can now log in.',
        ];
    }

    /** @return array{message: string} */
    public function reject(int $id, int $adminId, string $reason): array
    {
        $admin = User::find($adminId);
        if (! $admin) {
            throw ValidationException::withMessages([
                'admin' => ['Admin not found.'],
            ]);
        }

        $request = $this->repository->findById($id);

        if (! $request || ! $request->isPending()) {
            throw ValidationException::withMessages([
                'request' => ['This request is not pending.'],
            ]);
        }

        if ($request->church_id !== $admin->church_id) {
            throw ValidationException::withMessages([
                'request' => ['This request does not belong to your church.'],
            ]);
        }

        $request->reject($admin, $reason);

        return [
            'message' => 'Request rejected.',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: mixed, meta: array<string, mixed>}
     */
    public function listRequests(int $churchId, int $perPage = 15, array $filters = []): array
    {
        $filters['church_id'] = $churchId;
        $paginator = $this->repository->paginate($perPage, $filters);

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

    public function findById(int $id, int $churchId): ?MembershipRequest
    {
        $request = $this->repository->findById($id);

        if (! $request || $request->church_id !== $churchId) {
            return null;
        }

        return $request;
    }
}
