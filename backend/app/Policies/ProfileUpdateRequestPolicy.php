<?php

namespace App\Policies;

use App\Contracts\ScopeResolverInterface;
use App\Models\ProfileUpdateRequest;
use App\Models\User;

class ProfileUpdateRequestPolicy
{
    public function __construct(private readonly ScopeResolverInterface $scopeResolver) {}

    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isServant() || $user->isStageAdmin();
    }

    public function view(User $user, ProfileUpdateRequest $request): bool
    {
        // Owner can always view their own request
        if ($user->id === $request->user_id) {
            return true;
        }

        // Admin in the same church can view
        if ($user->isAdmin() && $request->church_id === $user->church_id) {
            return true;
        }

        // Servant who is responsible for the member can view
        if ($user->isServant() && $request->reviewed_by === $user->id) {
            return true;
        }

        // Stage admin can view requests from members within their stage
        if ($user->isStageAdmin() && $this->canReviewRequest($user, $request)) {
            return true;
        }

        return false;
    }

    public function approve(User $user, ProfileUpdateRequest $request): bool
    {
        if (! $request->isPending()) {
            return false;
        }

        if ($request->church_id !== $user->church_id) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isServant()) {
            return true;
        }

        return $user->isStageAdmin() && $this->canReviewRequest($user, $request);
    }

    public function reject(User $user, ProfileUpdateRequest $request): bool
    {
        return $this->approve($user, $request);
    }

    private function canReviewRequest(User $stageAdmin, ProfileUpdateRequest $request): bool
    {
        $target = $request->user;

        return $target !== null && $this->scopeResolver->canAccessUser($stageAdmin, $target);
    }
}
