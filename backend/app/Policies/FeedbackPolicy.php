<?php

namespace App\Policies;

use App\Models\Feedback;
use App\Models\User;
use App\Services\FeedbackScopeService;

/**
 * Declarative counterpart of the checks performed by FeedbackController.
 *
 * The scope itself (class-bound records plus classless records routed to the
 * sender's stage) lives in FeedbackScopeService so the controller, the policy
 * and any future caller cannot drift apart.
 */
class FeedbackPolicy
{
    public function __construct(
        private readonly FeedbackScopeService $feedbackScope,
    ) {}

    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isStageAdmin() || $user->isServant();
    }

    public function view(User $user, Feedback $feedback): bool
    {
        if ($user->isMember()) {
            return $user->id === $feedback->user_id;
        }

        return $this->feedbackScope->allows($user, $feedback);
    }

    public function create(User $user): bool
    {
        return $user->isMember();
    }

    public function resolve(User $user, Feedback $feedback): bool
    {
        return $this->feedbackScope->allows($user, $feedback);
    }

    public function reply(User $user, Feedback $feedback): bool
    {
        return $this->feedbackScope->allows($user, $feedback);
    }
}
