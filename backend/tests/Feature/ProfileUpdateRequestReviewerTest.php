<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Church;
use App\Models\ProfileUpdateRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regression coverage for the `reviewed_by` / `reviewer_id` inconsistency.
 *
 * `profile_update_requests` used to store the reviewer in `reviewer_id`, while
 * the approval service wrote `reviewed_by`. Because `reviewed_by` was not
 * fillable (and had no column), mass assignment silently dropped the write and
 * every approved/rejected request lost its reviewer.
 */
class ProfileUpdateRequestReviewerTest extends TestCase
{
    use RefreshDatabase;

    private Church $church;

    private User $admin;

    private User $servant;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->church = Church::factory()->create();
        $this->admin = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $this->church->id,
        ]);
        $this->servant = User::factory()->create([
            'role' => UserRole::Servant,
            'church_id' => $this->church->id,
        ]);
        $this->member = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $this->church->id,
            'servant_id' => $this->servant->id,
        ]);
    }

    public function test_the_reviewer_column_is_canonical_and_the_old_name_is_gone(): void
    {
        $this->assertTrue(Schema::hasColumn('profile_update_requests', 'reviewed_by'));
        $this->assertFalse(Schema::hasColumn('profile_update_requests', 'reviewer_id'));
    }

    public function test_approval_persists_the_actual_reviewer(): void
    {
        $request = $this->pendingRequest(['name' => 'Approved Name'], $this->servant);

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/profile-update-requests/{$request->id}/approve")
            ->assertOk();

        $fresh = $request->fresh(['reviewer', 'user']);

        $this->assertNotNull($fresh);
        $this->assertSame('approved', $fresh->status->value);
        $this->assertSame($this->admin->id, $fresh->reviewed_by);
        $this->assertNotNull($fresh->reviewer);
        $this->assertTrue($fresh->reviewer->is($this->admin));
        $this->assertNotNull($fresh->user);
        $this->assertSame('Approved Name', $fresh->user->name);

        $this->assertDatabaseHas('profile_update_requests', [
            'id' => $request->id,
            'reviewed_by' => $this->admin->id,
            'status' => 'approved',
        ]);
    }

    public function test_rejection_persists_the_actual_reviewer(): void
    {
        $originalPhone = $this->member->phone;

        $request = $this->pendingRequest(['phone' => '01234567890'], $this->servant);

        Sanctum::actingAs($this->servant);

        $this->postJson("/api/v1/profile-update-requests/{$request->id}/reject", [
            'reason' => 'Please provide a valid phone number.',
        ])->assertOk();

        $fresh = $request->fresh(['reviewer', 'user']);

        $this->assertNotNull($fresh);
        $this->assertSame('rejected', $fresh->status->value);
        $this->assertSame($this->servant->id, $fresh->reviewed_by);
        $this->assertSame('Please provide a valid phone number.', $fresh->rejection_reason);
        $this->assertNotNull($fresh->reviewer);
        $this->assertTrue($fresh->reviewer->is($this->servant));
        $this->assertNotNull($fresh->user);
        $this->assertSame($originalPhone, $fresh->user->phone);
    }

    public function test_an_unauthorized_user_cannot_approve_and_does_not_overwrite_the_reviewer(): void
    {
        $request = $this->pendingRequest(['name' => 'Not Applied'], $this->servant);

        Sanctum::actingAs($this->member);

        $this->postJson("/api/v1/profile-update-requests/{$request->id}/approve")
            ->assertForbidden();

        $fresh = $request->fresh();

        $this->assertNotNull($fresh);
        $this->assertSame('pending', $fresh->status->value);
        $this->assertSame($this->servant->id, $fresh->reviewed_by);

        $this->member->refresh();
        $this->assertNotSame('Not Applied', $this->member->name);
    }

    public function test_a_failed_approval_rolls_back_the_profile_change_and_the_reviewer(): void
    {
        // `users.name` is varchar(255); a longer value makes the profile write
        // fail after the reviewer has been resolved, inside the approval
        // transaction. Nothing may be persisted, including the reviewer.
        $request = $this->pendingRequest(
            ['name' => str_repeat('A', 300)],
            $this->servant,
        );
        $originalName = $this->member->name;

        $this->withoutExceptionHandling();
        Sanctum::actingAs($this->admin);

        try {
            $this->postJson("/api/v1/profile-update-requests/{$request->id}/approve");
            $this->fail('Expected the oversized profile name to abort the approval.');
        } catch (QueryException) {
            // Expected: the transaction must roll back.
        }

        $this->member->refresh();
        $this->assertSame($originalName, $this->member->name);

        $fresh = $request->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('pending', $fresh->status->value);
        $this->assertSame($this->servant->id, $fresh->reviewed_by);
    }

    public function test_the_api_exposes_the_canonical_reviewer_field(): void
    {
        $request = $this->pendingRequest(['name' => 'API Visible Name'], $this->servant);

        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/profile-update-requests/{$request->id}/approve")
            ->assertOk();

        // TestCase::call() forgets the guard after a request; re-authenticate.
        Sanctum::actingAs($this->admin);

        $this->getJson("/api/v1/profile-update-requests/{$request->id}")
            ->assertOk()
            ->assertJsonPath('data.reviewed_by', $this->admin->id)
            ->assertJsonMissingPath('data.reviewer_id');
    }

    /** @param array<string, string|null> $newValues */
    private function pendingRequest(array $newValues, User $assignedReviewer): ProfileUpdateRequest
    {
        return ProfileUpdateRequest::create([
            'user_id' => $this->member->id,
            'church_id' => $this->church->id,
            'reviewed_by' => $assignedReviewer->id,
            'status' => 'pending',
            'old_values' => [
                'name' => $this->member->name,
                'phone' => $this->member->phone,
            ],
            'new_values' => $newValues,
        ]);
    }
}
