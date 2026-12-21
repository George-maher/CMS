<?php

namespace Tests\Feature;

use App\Contracts\UserRepositoryInterface;
use App\Enums\UserRole;
use App\Models\Church;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression for audit `SEC-2`: `User` bypassed the tenant scope.
 *
 * The scope is intentionally *not* `ChurchScope`. `ChurchScope` fails closed
 * with `1 = 0` for every unauthenticated request, which would break login,
 * registration, password reset and public invite acceptance. `UserTenantScope`
 * filters only once a principal has been resolved, so the tests below cover
 * both halves of that contract:
 *
 *   - an authenticated non-platform principal cannot resolve another tenant's
 *     user by key, and a principal with no church resolves nobody;
 *   - public credential flows (no actor) and the platform admin keep the
 *     visibility they need;
 *   - globally-unique email lookups still cross tenants on purpose.
 */
class UserTenantScopeTest extends TestCase
{
    use RefreshDatabase;

    private Church $churchA;

    private Church $churchB;

    private User $userA;

    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->churchA = Church::factory()->create(['name' => 'Scope Church A']);
        $this->churchB = Church::factory()->create(['name' => 'Scope Church B']);

        $this->userA = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $this->churchA->id,
            'email' => 'member-a@test.com',
        ]);

        $this->userB = User::factory()->create([
            'role' => UserRole::Member,
            'church_id' => $this->churchB->id,
            'email' => 'member-b@test.com',
        ]);
    }

    public function test_admin_can_resolve_a_user_in_their_own_church(): void
    {
        $this->actingAs($this->adminOf($this->churchA));

        $this->assertNotNull(User::find($this->userA->id));
    }

    public function test_admin_cannot_resolve_a_user_in_another_church(): void
    {
        $this->actingAs($this->adminOf($this->churchA));

        $this->assertNull(
            User::find($this->userB->id),
            'A church admin resolved a user belonging to another church.'
        );
    }

    public function test_tenant_scope_also_applies_to_list_queries(): void
    {
        $this->actingAs($this->adminOf($this->churchA));

        $ids = User::query()->pluck('id')->all();

        $this->assertContains($this->userA->id, $ids);
        $this->assertNotContains($this->userB->id, $ids);
    }

    public function test_authenticated_principal_without_church_fails_closed(): void
    {
        $scopeless = User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => null,
        ]);

        $this->actingAs($scopeless);

        $this->assertNull(User::find($this->userA->id));
        $this->assertNull(User::find($this->userB->id));
        $this->assertSame([], User::query()->pluck('id')->all());
    }

    public function test_platform_admin_keeps_global_visibility(): void
    {
        $platformAdmin = User::factory()->create([
            'role' => UserRole::PlatformAdmin,
            'church_id' => null,
        ]);

        $this->actingAs($platformAdmin);

        $this->assertNotNull(User::find($this->userA->id));
        $this->assertNotNull(User::find($this->userB->id));
    }

    public function test_public_credential_flow_resolves_users_without_an_actor(): void
    {
        // Login/registration run before any principal exists. The scope must
        // stay out of the way or nobody could ever log in.
        $this->assertGuest();

        $this->assertNotNull(User::where('email', 'member-b@test.com')->first());
    }

    public function test_global_email_lookup_still_crosses_tenants(): void
    {
        $this->actingAs($this->adminOf($this->churchA));

        /** @var UserRepositoryInterface $repository */
        $repository = app(UserRepositoryInterface::class);

        // Emails are globally unique, so the authentication primitive must see
        // the other church's row.
        $this->assertNotNull($repository->findByEmail('member-b@test.com'));
    }

    public function test_repository_find_by_id_stays_tenant_scoped(): void
    {
        $this->actingAs($this->adminOf($this->churchA));

        /** @var UserRepositoryInterface $repository */
        $repository = app(UserRepositoryInterface::class);

        $this->assertNotNull($repository->findById($this->userA->id));
        $this->assertNull(
            $repository->findById($this->userB->id),
            'The repository resolved a user belonging to another church.'
        );
    }

    public function test_member_cannot_resolve_a_user_from_another_church_even_with_a_valid_session(): void
    {
        $this->actingAs($this->userA);

        $this->assertNotNull(User::find($this->userA->id));
        $this->assertNull(User::find($this->userB->id));
    }

    private function adminOf(Church $church): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'church_id' => $church->id,
        ]);
    }
}
