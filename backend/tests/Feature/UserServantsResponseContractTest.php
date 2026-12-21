<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Permission;
use App\Models\Stage;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 1 — `/users/servants` must expose the same allowlisted contract to
 * every actor that is permitted to call it.
 *
 * Regression: the stage-scoped branch returned raw Eloquent models while the
 * church-scoped branch returned `UserResource`. Raw models serialise every
 * column that is not listed in `$hidden` (only `password` and
 * `remember_token`), so stage admins received `attendance_qr_token`,
 * `email_verification_token` and internal identifiers that no client needs.
 */
class UserServantsResponseContractTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Columns that must never appear in a servants listing, regardless of the
     * values they hold. Key-name assertions are deliberate: a raw model leaks
     * the key even when the column is null.
     *
     * @var array<int, string>
     */
    private const FORBIDDEN_KEYS = [
        'password',
        'remember_token',
        'attendance_qr_token',
        'email_verification_token',
        'email_verification_token_expires_at',
        'invite_id',
        'church_application_id',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        Permission::clearCache();
    }

    private function actAs(User $user): self
    {
        return $this->withHeader(
            'Authorization',
            'Bearer '.$user->createToken('test', [$user->role->value])->plainTextToken
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeUser(Church $church, UserRole $role, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'church_id' => $church->id,
            'application_status' => 'approved',
            'is_active' => true,
        ], $attributes));
    }

    /**
     * @return array<string, mixed>
     */
    private function stageScopedFixture(): array
    {
        $church = Church::factory()->create();
        $stage = Stage::factory()->create(['church_id' => $church->id]);

        $stageAdmin = $this->makeUser($church, UserRole::StageAdmin, [
            'stage_id' => $stage->id,
        ]);

        $servant = $this->makeUser($church, UserRole::Servant, [
            'stage_id' => $stage->id,
            'attendance_qr_token' => Str::random(60),
            'email_verification_token' => Str::random(60),
        ]);

        return [$church, $stage, $stageAdmin, $servant];
    }

    public function test_stage_scoped_servants_payload_contains_no_secret_user_columns(): void
    {
        [, , $stageAdmin, $servant] = $this->stageScopedFixture();

        $response = $this->actAs($stageAdmin)->getJson('/api/v1/users/servants');

        $response->assertStatus(200);

        /** @var array<int, array<string, mixed>> $items */
        $items = $response->json('data');
        $this->assertNotEmpty($items, 'The stage-scoped branch must return the stage servant.');

        $row = collect($items)->firstWhere('id', $servant->id);
        $this->assertIsArray($row, 'The stage servant is missing from the payload.');

        foreach (self::FORBIDDEN_KEYS as $key) {
            $this->assertArrayNotHasKey(
                $key,
                $row,
                "`{$key}` leaked through the stage-scoped servants payload."
            );
        }

        $this->assertArrayNotHasKey('attendance_qr_token', $row);
        $this->assertStringNotContainsString(
            (string) $servant->attendance_qr_token,
            $response->getContent() ?: '',
            'The attendance QR secret was serialised in the response body.'
        );
    }

    public function test_church_and_stage_scoped_payloads_share_the_same_contract(): void
    {
        $church = Church::factory()->create();
        $stage = Stage::factory()->create(['church_id' => $church->id]);

        $admin = $this->makeUser($church, UserRole::Admin);
        $stageAdmin = $this->makeUser($church, UserRole::StageAdmin, ['stage_id' => $stage->id]);

        $this->makeUser($church, UserRole::Servant, ['stage_id' => $stage->id]);

        $churchPayload = $this->actAs($admin)->getJson('/api/v1/users/servants');
        $stagePayload = $this->actAs($stageAdmin)->getJson('/api/v1/users/servants');

        $churchPayload->assertStatus(200);
        $stagePayload->assertStatus(200);

        $churchItem = $churchPayload->json('data.0');
        $stageItem = $stagePayload->json('data.0');

        $this->assertIsArray($churchItem);
        $this->assertIsArray($stageItem);

        $this->assertSame(
            array_keys($churchItem),
            array_keys($stageItem),
            'The same actor/target pair must receive the same field set from both branches.'
        );
    }
}
