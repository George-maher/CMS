<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Church;
use App\Models\Classe;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Deterministic tenant used only by the Phase 6 browser verification.
 *
 * This seeder exists so a Playwright run can log in through the real UI as a
 * member who belongs to a class — the exact condition that reproduced the
 * `GET /api/v1/users/my-class-servants` 500. Without a class, the endpoint
 * returns early and never reaches the buggy code, which is why earlier checks
 * missed it.
 *
 * Safety contract:
 *  - it refuses to run in `production`;
 *  - the password is never stored in the repository — it must be supplied via
 *    the `E2E_FIXTURE_PASSWORD` environment variable;
 *  - it is idempotent (`firstOrCreate` / `updateOrCreate` by stable keys), so
 *    it can be re-run without duplicating the fixture;
 *
 *  - it touches only the `e2e-*@login.test` accounts and the
 *    `e2e-verification-church` tenant.
 */
class E2eFixtureSeeder extends Seeder
{
    private const CHURCH_SLUG = 'e2e-verification-church';

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('E2eFixtureSeeder refuses to run in production.');
        }

        $password = (string) env('E2E_FIXTURE_PASSWORD', '');

        if ($password === '') {
            throw new \RuntimeException(
                'E2E_FIXTURE_PASSWORD must be set to run E2eFixtureSeeder.'
            );
        }

        $this->call(PermissionSeeder::class);

        $church = Church::query()->firstOrCreate(
            ['slug' => self::CHURCH_SLUG],
            [
                'name' => 'E2E Verification Church',
                'priest_name' => 'Test Priest',
                'is_active' => true,
                'is_suspended' => false,
            ]
        );

        /** @var Church $church */
        $stage = Stage::query()->firstOrCreate(
            ['church_id' => $church->id, 'name' => 'E2E Stage'],
            ['display_order' => 1]
        );

        /** @var Stage $stage */
        $classe = Classe::query()->firstOrCreate(
            ['church_id' => $church->id, 'stage_id' => $stage->id, 'name' => 'E2E Class'],
            ['display_order' => 1]
        );

        /** @var Classe $classe */
        $servant = $this->upsertUser($church, $stage, $classe, UserRole::Servant, 'e2e-servant@login.test', 'E2E Servant', $password);
        $this->upsertUser($church, $stage, $classe, UserRole::Member, 'e2e-member@login.test', 'E2E Member', $password);

        // The roster is driven by the class_servant pivot, not by users.class_id,
        // so the servant must actually be attached for the endpoint to return a
        // non-empty list.
        $classe->servants()->syncWithoutDetaching([$servant->id]);

        $this->command?->info('E2E fixture ready: e2e-member@login.test / e2e-servant@login.test');
    }

    private function upsertUser(
        Church $church,
        Stage $stage,
        Classe $classe,
        UserRole $role,
        string $email,
        string $name,
        string $password,
    ): User {
        /** @var User $user */
        $user = User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => $password, // hashed by the model cast; never pre-hash here.
                'role' => $role,
                'church_id' => $church->id,
                'stage_id' => $stage->id,
                'class_id' => $classe->id,
                'scope' => $role->defaultScope(),
                'application_status' => 'approved',
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );

        return $user;
    }
}
