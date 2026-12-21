<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\HtmlSanitize;
use App\Rules\NotPlaceholder;
use App\Rules\PhoneRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    /**
     * List users with church/stage/class scoping based on role.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = User::BelongsToChurch();

        if ($user->isPlatformAdmin()) {
            // Platform admin sees all users
        } elseif ($user->isAdminOrAssistantAdmin()) {
            // GS and AA see only their church
            $query->where('church_id', $user->church_id);
        } elseif ($user->isStageAdmin() || $user->isStageSecretary()) {
            // Stage-level roles see only their stage
            $query->where('stage_id', $user->stage_id);
        } elseif ($user->isMember()) {
            // Members see only their own record
            $query->where('id', $user->id);
        }

        $users = $query->get(['id', 'member_id', 'name', 'email', 'phone', 'role', 'stage_id', 'class_id', 'is_active']);

        return $this->success($users);
    }

    /**
     * Show user details.
     */
    public function show($id, Request $request): JsonResponse
    {
        $user = $request->user();

        $target = User::whereBelongsToChurch()
            ->findOrFail($id);

        // Check authorization - user can view their own record or if they have proper role
        if ($user->id !== $target->id && ! $user->isPlatformAdmin() && ! $user->isAdminOrAssistantAdmin()) {
            return $this->forbidden('Forbidden.');
        }

        return $this->success($target);
    }

    /**
     * Create a new user.
     */
    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', new HtmlSanitize],
            'email' => ['sometimes', 'required', 'email', new NotPlaceholder],
            'password' => ['sometimes', 'required', 'string', 'min:8'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20', new PhoneRule],
            'role' => ['sometimes', 'string', Rule::in([
                UserRole::Member->value,
                UserRole::Servant->value,
                UserRole::Admin->value,
                UserRole::StageAdmin->value,
            ])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        // Server-derive tenant scope: the new user always belongs to the
        // authenticated actor's church. Client-supplied church_id/stage_id/class_id
        // are never trusted — they are derived from the actor's identity and
        // the invitation/assignment context (if any).
        $validated['church_id'] = $actor->church_id;
        $validated['stage_id'] = null;
        $validated['class_id'] = null;

        // If the actor is a General Secretary and the role is Servant, the
        // invitation flow (QR-based) will set stage_id/class_id via the
        // QRInviteService; for direct API creation, the new user starts
        // without stage or class assignment.
        if ($actor->isAdmin() && $validated['role'] === UserRole::Servant->value) {
            // Servants created directly by admin have no stage/class by default;
            // assignment happens later through explicit workflow.
        }

        $target = User::create($validated);

        return $this->success($target, 'User created successfully.', 201);
    }

    /**
     * Delete a user.
     */
    public function destroy($id, Request $request): JsonResponse
    {
        $user = $request->user();

        $target = User::whereBelongsToChurch()->findOrFail($id);

        // Only platform admin can delete users
        if (! $user->isPlatformAdmin()) {
            return $this->forbidden('Forbidden. Only platform admins can delete users.');
        }

        $target->delete();

        return $this->success(null, 'User deleted successfully.');
    }

    /**
     * Promote user to a role.
     */
    public function promote(Request $request, $id): JsonResponse
    {
        $user = $request->user();

        // Platform admin only for role promotions
        if (! $user->isPlatformAdmin()) {
            return $this->forbidden('Forbidden. Only platform admins can promote users.');
        }

        $target = User::findOrFail($id);
        $role = $request->input('role') ?? UserRole::Member->value;

        // Validate role
        if (! in_array($role, [UserRole::Member->value, UserRole::Servant->value, UserRole::Admin->value, UserRole::StageAdmin->value])) {
            return $this->failure('Invalid role.', 422);
        }

        $target->role = UserRole::from($role);
        $target->save();

        return $this->success($target, 'User promoted successfully.');
    }

    /**
     * Demote user from a role.
     */
    public function demote(Request $request, $id): JsonResponse
    {
        $user = $request->user();

        if (! $user->isPlatformAdmin()) {
            return $this->forbidden('Forbidden. Only platform admins can demote users.');
        }

        $target = User::findOrFail($id);
        $target->role = UserRole::Member;
        $target->save();

        return $this->success($target, 'User demoted successfully.');
    }

    /**
     * Get users eligible for event assignment (my class servants).
     */
    public function myClassServants(Request $request): JsonResponse
    {
        $user = $request->user();

        $servants = User::where('role', 'servant')
            ->when($user->isServant(), function ($q) use ($user) {
                $q->whereHas('class', function ($qc) use ($user) {
                    $qc->where('stage_id', $user->stage_id)
                        ->where('id', $user->class_id);
                });
            })
            ->when($user->isAdminOrAssistantAdmin(), function ($q) use ($user) {
                $q->where('stage_id', $user->stage_id);
            })
            ->get(['id', 'member_id', 'name']);

        return $this->success($servants);
    }

    /**
     * List servants with proper tenant scoping.
     *
     * Returns only servants from the authenticated user's church and stage,
     * with PII (email, phone) masked for users outside the same class.
     */
    public function servants(Request $request): JsonResponse
    {
        $user = $request->user();

        // Base query for servants, scoped to the authenticated user's church
        $servants = User::where('role', 'servant')
            ->BelongsToChurch()  // Global scope - only own church
            ->when($user->isAdminOrAssistantAdmin(), function ($query) use ($user) {
                // Assistant admins see only their assigned stage's servants
                $query->where('stage_id', $user->stage_id);
            })
            ->when($user->isServant(), function ($query) use ($user) {
                // Servants see only servants in their own class
                $query->whereHas('class', function ($q) use ($user) {
                    $q->where('stage_id', $user->stage_id)
                        ->where('id', $user->class_id);
                });
            })
            ->get(['id', 'member_id', 'name', 'role', 'stage_id', 'class_id']);

        // Mask email/phone for cross-class viewing
        $sanitized = $servants->map(function ($servant) use ($user) {
            if ($user->isServant() && $servant->class_id !== $user->class_id) {
                // For servants in different classes, mask contact info
                $servant->setAttribute('email', '*** masked ***');
                $servant->setAttribute('phone', '*** masked ***');
            }

            return $servant;
        });

        return $this->success($sanitized);
    }

    /**
     * List members.
     */
    public function members($servantId, Request $request): JsonResponse
    {
        $user = $request->user();

        $query = User::where('role', 'member');

        // Scope based on user role
        if ($user->isServant()) {
            // Servants see only members in their own class
            $query->whereHas('class', function ($q) use ($user) {
                $q->where('stage_id', $user->stage_id)
                    ->where('id', $user->class_id);
            });
        } elseif ($user->isAdminOrAssistantAdmin()) {
            // GS and AA see members in their church/stage
            if ($user->church_id) {
                $query->where('church_id', $user->church_id);
            }
            if ($user->stage_id) {
                $query->where('stage_id', $user->stage_id);
            }
        } elseif ($user->isStageAdmin() || $user->isStageSecretary()) {
            // Stage-level roles see only their stage's members
            $query->where('stage_id', $user->stage_id);
        }

        // If servantId provided, find the servant and their members
        if ($servantId) {
            $servant = User::whereBelongsToChurch()
                ->where('role', 'servant')
                ->findOrFail($servantId);
            // If user can view this servant's members, add a filter
            if ($user->id !== $servant->id && ! $user->isPlatformAdmin() && ! $user->isAdminOrAssistantAdmin()) {
                return $this->forbidden('Forbidden.');
            }
        }

        $members = $query->get(['id', 'member_id', 'name', 'email', 'phone', 'role', 'stage_id', 'class_id']);

        return $this->success($members);
    }

    /**
     * Show user detail (alternative to /users/{id}).
     */
    public function userDetail($id, Request $request): JsonResponse
    {
        $user = $request->user();

        $target = User::whereBelongsToChurch()
            ->findOrFail($id);

        // Check authorization
        if ($user->id !== $target->id && ! $user->isPlatformAdmin() && ! $user->isAdminOrAssistantAdmin()) {
            return $this->forbidden('Forbidden.');
        }

        return $this->success($target);
    }

    /**
     * Regenerate attendance QR token for a user.
     */
    public function regenerateAttendanceToken(Request $request, $id): JsonResponse
    {
        $user = $request->user();

        $target = User::whereBelongsToChurch()->findOrFail($id);

        // Authorization: user can regenerate own token, or platform/admin can do any
        if ($user->id !== $target->id && ! $user->isPlatformAdmin()) {
            return $this->forbidden('Forbidden.');
        }

        $target->attendance_qr_token = bin2hex(random_bytes(32));
        $target->save();

        return $this->success($target, 'QR token regenerated successfully.');
    }

    /**
     * Regenerate own QR token.
     */
    public function regenerateOwnQrToken(Request $request): JsonResponse
    {
        $user = $request->user();

        $target = $user;

        $target->attendance_qr_token = bin2hex(random_bytes(32));
        $target->save();

        return $this->success($target, 'QR token regenerated successfully.');
    }
}
