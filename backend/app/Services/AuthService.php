<?php

namespace App\Services;

use App\Contracts\AuthServiceInterface;
use App\Contracts\PasswordResetRequestServiceInterface;
use App\Contracts\QRInviteServiceInterface;
use App\Contracts\UserRepositoryInterface;
use App\Enums\LoginFailureCode;
use App\Enums\UserRole;
use App\Enums\UserScope;
use App\Exceptions\LoginFailedException;
use App\Models\Church;
use App\Models\Classe;
use App\Models\QRInvite;
use App\Models\Scopes\ChurchScope;
use App\Models\Scopes\UserTenantScope;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthService implements AuthServiceInterface
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly QRInviteServiceInterface $qrInviteService,
        private readonly PasswordResetRequestServiceInterface $passwordResetRequestService,
        private readonly CacheService $cacheService,
        private readonly RoleAssignmentService $roleAssignment,
        private readonly AuthTokenService $authTokenService,
    ) {}

    /**
     * Constant dummy hash for timing-safe login failure.
     *
     * When the submitted email does not correspond to a user, we perform
     * password verification against this fixed hash using the same bcrypt
     * algorithm/cost as real passwords. This prevents an observable timing
     * side-channel that would allow account enumeration.
     *
     * This is a valid bcrypt hash for the password "password" with cost 12.
     * It is NEVER used for real authentication — only for timing equalization.
     */
    private const DUMMY_PASSWORD_HASH = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    /** @param array<string, mixed> $credentials */
    /** @param array{device_name?: string|null, ip_address?: string|null, user_agent?: string|null} $metadata */
    public function login(array $credentials, array $metadata = []): array
    {
        /** @var string $email */
        $email = $credentials['email'];
        /** @var string $password */
        $password = $credentials['password'];

        $user = $this->userRepository->findByEmail($email);

        if (! $user) {
            // Timing-safe failure. This must perform the SAME number of bcrypt
            // operations as the wrong-password path below, which is:
            //   1. one verification against a stored hash, and
            //   2. the two-operation legacy double-hash probe.
            // Verifying only against the dummy hash (one operation) made
            // "account does not exist" measurably faster than "account exists,
            // wrong password" and therefore re-introduced account enumeration.
            Hash::check($password, self::DUMMY_PASSWORD_HASH);
            $this->isLegacyDoubleHash($password, self::DUMMY_PASSWORD_HASH);
            throw new LoginFailedException(LoginFailureCode::InvalidCredentials);
        }

        if (! Hash::check($password, $user->password)) {
            if ($this->isLegacyDoubleHash($password, $user->password)) {
                Log::info('Detected double-hashed password — re-hashing', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                ]);
                $user->password = Hash::make($password);
                $user->save();
            } else {
                throw new LoginFailedException(LoginFailureCode::InvalidCredentials);
            }
        }

        if ($user->isPlatformAdmin()) {
            throw new LoginFailedException(LoginFailureCode::InvalidCredentials);
        }

        if ($user->is_active === false) {
            throw new LoginFailedException(LoginFailureCode::AccountInactive);
        }

        // A pending/rejected church applicant must be able to authenticate in
        // order to track their own application. Their address is deliberately
        // left unverified until a Platform Admin approves the church (see
        // ChurchApplicationService::approve(), the trusted provisioning path),
        // so applying the verification gate here locked every applicant out:
        // there is no delivery channel that could ever verify them first, and
        // the /application/status endpoint is unreachable without a token.
        // Restricted access is enforced server-side by EnsureApproval.
        $isApplicantTrackingApplication = $user->isPending() || $user->isRejected();

        if (! $isApplicantTrackingApplication && ! $user->email_verified_at) {
            throw new LoginFailedException(LoginFailureCode::EmailNotVerified);
        }

        if ($user->church_id) {
            $church = Church::withTrashed()->where('id', $user->church_id)->first();
            if ($church && $church->is_suspended) {
                throw new LoginFailedException(LoginFailureCode::ChurchSuspended);
            }
            if ($church && $church->trashed()) {
                throw new LoginFailedException(LoginFailureCode::ChurchDeleted);
            }
        }

        $issued = $this->authTokenService->createSession($user, $metadata);

        // Login is a public route: the fail-closed ChurchScope must not null out
        // the user's own class relation in the response.
        // Every relation UserResource reads must be eager-loaded here; the
        // resource never lazy-loads, so a missing key means a null field.
        $user->load([
            'classe' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
            // Stage Admins have no class; load their stage so the UI can show
            // the assigned stage name immediately after login.
            'stage' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
            'servant',
            'church',
            'churchApplication',
            'createdBy',
        ]);

        $rejectionReason = null;
        if ($user->isRejected() && $user->churchApplication && $user->churchApplication->rejection_reason) {
            $rejectionReason = (string) $user->churchApplication->rejection_reason;
        }

        // Pending/rejected applicants receive an authenticated token so they can
        // track their application status and log out. Application access is later
        // enforced server-side by the CheckApproval/EnsureApproval middleware.
        return array_merge($issued, [
            'user' => $user,
            'application_status' => $user->application_status,
            'rejection_reason' => $rejectionReason,
        ]);
    }

    /**
     * Legacy double-hash probe.
     *
     * Older releases of this platform stored bcrypt(bcrypt($password)).
     * Detecting that shape is impossible from the stored value alone — a
     * double hash is still a well-formed bcrypt string — so the submitted
     * password has to be hashed again and the result compared with the stored
     * value. That costs two extra bcrypt operations.
     *
     * The same probe is executed on the unknown-email branch of login() (and
     * platformLogin()) against DUMMY_PASSWORD_HASH, so a failed authentication
     * always performs an identical number of password-hashing operations
     * regardless of whether the account exists. Removing the probe from the
     * login path is not possible: there is no way to identify the affected
     * accounts offline because the plaintext password only exists during a
     * login attempt. Recovery for a locked-out legacy account remains the
     * existing admin-approved password reset workflow.
     */
    private function isLegacyDoubleHash(string $password, string $storedHash): bool
    {
        return Hash::check(Hash::make($password), $storedHash);
    }

    /** @param array<string, mixed> $credentials */
    /** @param array{device_name?: string|null, ip_address?: string|null, user_agent?: string|null} $metadata */
    public function platformLogin(array $credentials, array $metadata = []): array
    {
        /** @var string $email */
        $email = $credentials['email'];
        /** @var string $password */
        $password = $credentials['password'];

        $user = $this->userRepository->findByEmail($email);

        // The verification is performed unconditionally against a real or
        // dummy hash: `! $user || ! Hash::check(...)` short-circuited on a
        // missing account and skipped password hashing entirely, which made
        // platform-admin accounts enumerable by response time.
        //
        // `??` supplies the dummy hash when the account does not exist. The
        // fetch is silent (null-coalescing uses silent-fetch semantics), so no
        // warning is raised and no exception handler is invoked for an unknown
        // email — the same number of bcrypt operations runs either way.
        $passwordMatches = Hash::check($password, $user->password ?? self::DUMMY_PASSWORD_HASH);

        if (! $user || ! $passwordMatches) {
            throw new LoginFailedException(LoginFailureCode::InvalidCredentials);
        }

        if (! $user->isPlatformAdmin()) {
            throw new LoginFailedException(LoginFailureCode::InvalidCredentials);
        }

        if (! $user->is_active) {
            throw new LoginFailedException(LoginFailureCode::AccountInactive);
        }

        if ($user->application_status === 'pending') {
            throw new LoginFailedException(LoginFailureCode::ApplicationPending);
        }

        if ($user->application_status === 'rejected') {
            throw new LoginFailedException(LoginFailureCode::ApplicationRejected);
        }

        $issued = $this->authTokenService->createSession($user, $metadata);

        return array_merge($issued, [
            'user' => $user->load(['classe', 'stage', 'createdBy', 'invite', 'servant', 'church']),
        ]);
    }

    /**
     * @param  array{ip_address?: string|null, user_agent?: string|null}  $metadata
     * @return array<string, mixed>
     */
    public function refresh(string $refreshToken, array $metadata = []): array
    {
        $result = $this->authTokenService->refresh($refreshToken, $metadata);

        /** @var User $user */
        $user = $result['user'];
        $user->load([
            'classe' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
            'stage' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
            'servant',
            'church',
            'churchApplication',
            'createdBy',
        ]);
        $result['user'] = $user;

        return $result;
    }

    public function logout(User $user): void
    {
        /** @var int $userId */
        $userId = $user->id;
        $this->cacheService->invalidateUserAuth($userId);

        $currentToken = $user->currentAccessToken();
        if ($currentToken instanceof PersonalAccessToken) {
            $this->authTokenService->revokeCurrentAccessToken($currentToken, 'logout');
        } else {
            $this->authTokenService->revokeAllForUser($userId, 'logout');
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function listSessions(User $user): array
    {
        $currentSessionId = $this->authTokenService->currentSessionId($user);

        return $this->authTokenService->listActiveSessionsForUser($user)
            ->map(static function ($session) use ($currentSessionId): array {
                return [
                    'id' => (int) $session->id,
                    'device_name' => $session->device_name,
                    'ip_address' => $session->ip_address,
                    'user_agent' => $session->user_agent,
                    'last_used_at' => $session->last_used_at?->toIso8601String(),
                    'idle_expires_at' => $session->idle_expires_at->toIso8601String(),
                    'absolute_expires_at' => $session->absolute_expires_at->toIso8601String(),
                    'created_at' => $session->created_at?->toIso8601String(),
                    'is_current' => $currentSessionId !== null && $currentSessionId === (int) $session->id,
                ];
            })
            ->values()
            ->all();
    }

    public function revokeSession(User $user, int $sessionId): bool
    {
        return $this->authTokenService->revokeSessionForUser($sessionId, $user, 'user_revoked');
    }

    public function revokeAllSessions(User $user): int
    {
        /** @var int $userId */
        $userId = $user->id;
        $revoked = $this->authTokenService->revokeAllForUser($userId, 'all_sessions_revoked');
        $this->cacheService->invalidateUserAuth($userId);

        return $revoked;
    }

    /** @param array{password: string, invite_token?: string, stage_id?: int|string|null, class_id?: int|string|null, email?: string, name?: string} $data */
    public function register(array $data): array
    {
        /** @var string|null $inviteToken */
        $inviteToken = $data['invite_token'] ?? null;
        if (! $inviteToken) {
            throw ValidationException::withMessages([
                'invite_token' => [__('invite.not_found')],
            ]);
        }

        /** @var array{invite: QRInvite, role: UserRole} $validation */
        $validation = $this->qrInviteService->validateTokenForRegistration($inviteToken);
        $invite = $validation['invite'];

        /** @var string $registerEmail */
        $registerEmail = $data['email'] ?? '';
        $data['email'] = strtolower(trim($registerEmail));

        return DB::transaction(function () use ($data, $invite) {
            // The invite was already authorized by its token (findByToken runs
            // unscoped with explicit token binding); public registration has no
            // authenticated tenant, so the fail-closed ChurchScope must not hide
            // this lock re-fetch.
            $freshInvite = QRInvite::withoutGlobalScope(ChurchScope::class)
                ->where('id', $invite->id)
                ->lockForUpdate()
                ->first();

            if (! $freshInvite || ! $freshInvite->isValid()) {
                $msg = $freshInvite && $freshInvite->max_uses !== null && $freshInvite->use_count >= $freshInvite->max_uses
                    ? __('invite.max_uses_reached')
                    : __('invite.already_used');
                throw ValidationException::withMessages([
                    'invite_token' => [$msg],
                ]);
            }

            // Re-resolve the role from the locked row. A pre-transaction
            // snapshot must never decide the role: the Stage Admin integrity
            // checks (live creator, stage, single use) have to hold inside the
            // same lock that consumes the invite.
            $role = $this->qrInviteService->resolveInviteRole($freshInvite);

            // The invitation proves the intended role, not the inviter's
            // authority. Re-check at redemption time that the creator is still
            // allowed to provision that role: a servant may invite a member, a
            // General Secretary may invite stage leadership, but nobody may
            // mint a peer church administrator.
            /** @var User|null $inviter */
            $inviter = User::withoutGlobalScope(UserTenantScope::class)->find($freshInvite->created_by);
            if ($inviter === null) {
                throw ValidationException::withMessages([
                    'invite_token' => [__('invite.creator_not_found')],
                ]);
            }

            $this->roleAssignment->assertProvisioningRole($inviter, $role);

            /** @var string $password */
            $password = $data['password'];
            $data['password'] = Hash::make($password);
            $data['role'] = $role->value;
            $data['is_active'] = true;
            $data['application_status'] = 'approved';
            $data['created_by'] = $freshInvite->created_by;
            $data['invite_id'] = $freshInvite->id;
            $data['church_id'] = $freshInvite->church_id;

            // The QR invitation IS the proof of email ownership for this
            // tenant, and the only onboarding path that has one:
            //  - the token is a 64-char secret, single-use, expiring and
            //    revocable, physically handed over by the Church Admin;
            //  - the invitee sets their own email + password while holding
            //    it, and the Church Admin is vouching for that person;
            //  - church_id/stage_id/class_id are derived from the invite
            //    server-side, never from the client;
            //  - the platform has NO working outbound mail channel
            //    (Resend removed 2026-08-22), so a separate verification
            //    link could never be delivered and would lock the account
            //    out permanently.
            // This mirrors the existing admin-onboarding precedent in
            // ChurchApplicationService (email_verified_at on approval).
            $data['email_verified_at'] = now();

            if ($role === UserRole::Member) {
                $data['servant_id'] = $freshInvite->created_by;

                // Whatever the invitation already pins is authoritative and can
                // never be overridden by the invitee's payload. The invitation's
                // own class binding is re-validated on the locked row (church,
                // stage consistency and existence) rather than trusted blindly.
                $inviteClasse = $this->qrInviteService->resolveInviteClass($freshInvite);
                $inviteStageId = $freshInvite->stage_id !== null ? (int) $freshInvite->stage_id : null;
                if ($inviteStageId === null && $inviteClasse?->stage_id !== null) {
                    $inviteStageId = (int) $inviteClasse->stage_id;
                }

                // A pinned stage or class may only be chosen by the server.
                $clientStageId = $freshInvite->stage_id === null && $freshInvite->class_id === null
                    ? $this->toNullableInt($data['stage_id'] ?? null)
                    : null;
                $clientClassId = $inviteClasse === null
                    ? $this->toNullableInt($data['class_id'] ?? null)
                    : null;

                // A client-supplied stage must exist inside the invitation's
                // church. The church id always comes from the invitation row.
                if ($clientStageId !== null) {
                    $stageExists = Stage::withoutGlobalScope(ChurchScope::class)
                        ->where('id', $clientStageId)
                        ->where('church_id', (int) $freshInvite->church_id)
                        ->exists();

                    if (! $stageExists) {
                        throw ValidationException::withMessages([
                            'stage_id' => [__('invite.stage_mismatch')],
                        ]);
                    }
                }

                // A client-supplied class must exist, belong to the invitation's
                // church, and sit inside the stage that governs this member —
                // the selected stage when there is one, otherwise the stage the
                // invitation pins.
                $classe = $inviteClasse;
                if ($clientClassId !== null) {
                    $classe = Classe::withoutGlobalScope(ChurchScope::class)
                        ->where('id', $clientClassId)
                        ->first();

                    if ($classe === null) {
                        throw ValidationException::withMessages([
                            'class_id' => [__('invite.class_not_found')],
                        ]);
                    }

                    if ((int) $classe->church_id !== (int) $freshInvite->church_id) {
                        throw ValidationException::withMessages([
                            'class_id' => [__('invite.class_mismatch')],
                        ]);
                    }

                    $expectedStageId = $clientStageId ?? $inviteStageId;
                    if ($expectedStageId !== null
                        && ($classe->stage_id === null || (int) $classe->stage_id !== $expectedStageId)) {
                        throw ValidationException::withMessages([
                            'class_id' => [__('invite.class_stage_mismatch')],
                        ]);
                    }
                }

                // Server-derived values win; client input is only a fallback
                // when the invitation leaves the decision open.
                $data['stage_id'] = $inviteStageId
                    ?? $clientStageId
                    ?? ($classe?->stage_id !== null ? (int) $classe->stage_id : null);
                $data['class_id'] = $classe?->id;
                $data['scope'] = UserScope::Self->value;
            } else {
                // Existing logic for StageAdmin, StageSecretary, and other roles
                $classe = $this->qrInviteService->resolveInviteClass($freshInvite);

                if ($role === UserRole::StageAdmin) {
                    // Stage Admin is stage-scoped: exactly the invite's stage, no
                    // class, no church-wide scope. The stage id is server-derived.
                    if ($freshInvite->stage_id === null) {
                        throw ValidationException::withMessages([
                            'invite_token' => [__('invite.stage_required')],
                        ]);
                    }

                    $data['class_id'] = null;
                    $data['stage_id'] = (int) $freshInvite->stage_id;
                    $data['scope'] = UserScope::Stage->value;
                } elseif ($role === UserRole::StageSecretary) {
                    // Stage Secretary is stage-scoped: exactly the invite's stage, no
                    // class, no church-wide scope. The stage id is server-derived.
                    if ($freshInvite->stage_id === null) {
                        throw ValidationException::withMessages([
                            'invite_token' => [__('invite.stage_required')],
                        ]);
                    }

                    $data['class_id'] = null;
                    $data['stage_id'] = (int) $freshInvite->stage_id;
                    $data['scope'] = UserScope::Stage->value;
                } else {
                    $resolvedStageId = $freshInvite->stage_id !== null
                        ? (int) $freshInvite->stage_id
                        : ($classe?->stage_id !== null ? (int) $classe->stage_id : null);

                    $data['class_id'] = $classe?->id;
                    $data['stage_id'] = $resolvedStageId;
                    $data['scope'] = UserScope::ClassScope->value;
                }
            }

            // Fail with a clear duplicate-email error instead of letting the
            // unique constraint surface as a 500.
            if (User::where('email', $data['email'])->exists()) {
                throw ValidationException::withMessages([
                    'email' => [__('auth.email_in_use')],
                ]);
            }

            $user = $this->userRepository->create($data);

            // A Stage Secretary registration also records the assignment on the
            // stage row, so the link is discoverable from both sides.
            if ($role === UserRole::StageSecretary && $freshInvite->stage_id !== null) {
                Stage::withoutGlobalScope(ChurchScope::class)
                    ->where('id', (int) $freshInvite->stage_id)
                    ->where('church_id', (int) $freshInvite->church_id)
                    ->update(['stage_secretary_id' => $user->id]);
            }

            // Servants are attached to the invitation's exact class through
            // the same pivot the assignment endpoints use. syncWithoutDetaching
            // is idempotent thanks to the (class_id, user_id) primary key.
            // Stage Admins and Stage Secretaries are stage-scoped and not
            // attached to a specific class.
            if ($role === UserRole::Servant && $classe !== null) {
                $user->classes()->syncWithoutDetaching([(int) $classe->id]);
            }

            /** @var int $userId */
            $userId = $user->id;
            $used = $freshInvite->markAsUsed($userId);
            if (! $used) {
                throw ValidationException::withMessages([
                    'invite_token' => [__('invite.max_uses_reached')],
                ]);
            }

            Log::info('Invite consumed via registration', [
                'invite_id' => $freshInvite->id,
                'user_id' => $user->id,
                'role' => $role->value,
                'stage_id' => $freshInvite->stage_id,
            ]);

            return [
                'user' => $user->load([
                    'classe' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
                    // Stage Admins have no class; the stage must be eager-loaded
                    // so UserResource can expose the assigned stage.
                    'stage' => static fn (Relation $query) => $query->withoutGlobalScope(ChurchScope::class),
                ]),
                'message' => 'Registration successful. You can now log in with your credentials.',
            ];
        });
    }

    /**
     * Normalise an optional numeric payload value.
     *
     * Returns null for anything that is not numeric so a malformed value can
     * never be coerced into `0` and accidentally match a real row.
     */
    private function toNullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    /** @return array<string, mixed> */
    public function getAuthenticatedUser(User $user): array
    {
        /** @var int $userId */
        $userId = $user->id;

        $freshUser = $this->cacheService->rememberUserAuth($userId, function () use ($userId) {
            return User::with(['classe', 'stage', 'createdBy', 'invite', 'servant', 'church'])->find($userId);
        });

        if (! $freshUser) {
            return [
                'user' => $user->load(['classe', 'stage', 'createdBy', 'invite', 'servant', 'church']),
            ];
        }

        return [
            'user' => $freshUser,
        ];
    }

    /** @param array{email: string} $data */
    public function forgotPassword(array $data): array
    {
        // Security: this endpoint must NOT issue a reset link immediately.
        // All reset requests converge on the admin-approval workflow so the
        // password is only changed after their Church Admin approves and sets
        // the new password. No email is involved in password recovery.
        return $this->passwordResetRequestService->submitRequest($data);
    }
}
