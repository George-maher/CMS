<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use SplFileInfo;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * `A-4`/`CC-1`: there used to be two `UserResource` classes that disagreed.
 *
 *   - `App\Http\Resources\UserResource` counted `isStageAdmin()` as staff and
 *     returned `null` for the legacy `member_address`;
 *   - `App\Modules\User\Resources\UserResource` did neither, and fell back to
 *     the class's stage when the user had no direct `stage_id`.
 *
 * As a result `member_id` was visible or hidden depending on which endpoint
 * serialised the same user. These tests pin one contract:
 *
 *   1. exactly one class serialises users;
 *   2. `/auth/me` and `/users/{id}` return the same key set for the same
 *      actor/target pair;
 *   3. the two behaviours that were unique to the module copy still exist
 *      (stage fallback, `member_address`), and the behaviour unique to the
 *      shared copy (stage admins are staff) is preserved.
 */
class UserResourceContractTest extends TestCase
{
    use RefreshDatabase;

    private Church $church;

    private Stage $stage;

    private Classe $classe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->church = Church::factory()->create();
        $this->stage = Stage::factory()->forChurch($this->church)->create();
        $this->classe = Classe::factory()->forChurch($this->church)
            ->state(['stage_id' => $this->stage->id])
            ->create();
    }

    private function actor(UserRole $role): User
    {
        return User::factory()->create([
            'name' => 'Actor '.Str::random(6),
            'email' => 'actor.'.uniqid().'@example.test',
            'phone' => '0100'.random_int(1000000, 9999999),
            'role' => $role,
            'church_id' => $this->church->id,
            'stage_id' => $role === UserRole::Admin ? null : $this->stage->id,
            'class_id' => null,
            'application_status' => 'approved',
            'is_active' => true,
        ]);
    }

    public function test_exactly_one_user_resource_class_exists(): void
    {
        $files = [];

        /** @var SplFileInfo $file */
        foreach (Finder::create()->files()->in(base_path('app'))->name('UserResource.php') as $file) {
            $files[] = str_replace('\\', '/', $file->getPathname());
        }

        $this->assertSame(
            [str_replace('\\', '/', base_path('app/Http/Resources/UserResource.php'))],
            $files,
            'A second UserResource exists. Both copies must collapse into App\Http\Resources\UserResource.',
        );
    }

    public function test_auth_me_and_user_detail_return_the_same_key_set(): void
    {
        $admin = $this->actor(UserRole::Admin);
        Sanctum::actingAs($admin);

        $me = $this->getJson('/api/v1/auth/me')->assertOk();

        // Re-authenticate: the testing harness forgets guards between
        // requests, so a single actingAs() only covers one call.
        Sanctum::actingAs($admin);
        $detail = $this->getJson('/api/v1/users/'.$admin->id)->assertOk();

        /** @var array<string, mixed> $meUser */
        $meUser = $me->json('data.user');
        /** @var array<string, mixed> $detailUser */
        $detailUser = $detail->json('data');

        $meKeys = array_keys($meUser);
        $detailKeys = array_keys($detailUser);
        sort($meKeys);
        sort($detailKeys);

        $this->assertSame(
            $meKeys,
            $detailKeys,
            'The same user must serialise with the same keys on every endpoint.',
        );
    }

    public function test_stage_admin_sees_member_id_on_the_management_endpoint(): void
    {
        $stageAdmin = $this->actor(UserRole::StageAdmin);
        Sanctum::actingAs($stageAdmin);

        $response = $this->getJson('/api/v1/users/'.$stageAdmin->id)->assertOk();

        // Regression for the divergence: the module copy omitted
        // `isStageAdmin()` from `$isStaff`, so this key disappeared here while
        // it was present on `/auth/me`.
        $this->assertArrayHasKey('member_id', $response->json('data'));
    }

    public function test_stage_falls_back_to_the_class_stage_when_the_user_has_none(): void
    {
        $admin = $this->actor(UserRole::Admin);

        $member = User::factory()->create([
            'name' => 'Member '.Str::random(6),
            'email' => 'member.'.uniqid().'@example.test',
            'phone' => '0100'.random_int(1000000, 9999999),
            'role' => UserRole::Member,
            'church_id' => $this->church->id,
            'stage_id' => null,
            'class_id' => $this->classe->id,
            'application_status' => 'approved',
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/users/'.$member->id)->assertOk();

        // This behaviour only existed on the module copy; after the merge it is
        // the single contract for every consumer.
        $response->assertJsonPath('data.stage.id', $this->stage->id);
        $response->assertJsonPath('data.stage.name', $this->stage->name);
    }

    public function test_legacy_member_address_is_still_serialised(): void
    {
        $admin = $this->actor(UserRole::Admin);
        $admin->forceFill(['member_address' => '12 Legacy Street'])->save();

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/users/'.$admin->id)->assertOk();

        $response->assertJsonPath('data.member_address', '12 Legacy Street');
    }
}
