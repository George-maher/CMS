<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * @covers \Database\Seeders\AdminUserSeeder
 */
class AdminUserSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_created_when_config_provided(): void
    {
        config()->set('platform.admin_email', 'platform-admin@example.com');
        config()->set('platform.admin_password', 'SecretPassword123!');
        config()->set('platform.admin_name', 'Platform Admin');

        $this->seed(AdminUserSeeder::class);

        $this->assertDatabaseHas('users', [
            'email' => 'platform-admin@example.com',
            'role' => UserRole::PlatformAdmin->value,
            'is_active' => true,
        ]);

        $user = User::where('email', 'platform-admin@example.com')->first();
        $this->assertNotNull($user);
        $this->assertTrue(Hash::check('SecretPassword123!', $user->password));
    }

    public function test_platform_admin_idempotent_on_rerun(): void
    {
        config()->set('platform.admin_email', 'platform-admin2@example.com');
        config()->set('platform.admin_password', 'SecretPassword456!');
        config()->set('platform.admin_name', 'Platform Admin');

        $this->seed(AdminUserSeeder::class);
        $this->seed(AdminUserSeeder::class);

        $user = User::where('email', 'platform-admin2@example.com')->first();
        $this->assertNotNull($user);
        // The stored password keeps matching the original credential (the
        // second run must not overwrite or rehash it).
        $this->assertTrue(Hash::check('SecretPassword456!', $user->password));
        $this->assertSame(UserRole::PlatformAdmin, $user->role);
        $this->assertTrue($user->is_active);
    }

    public function test_platform_admin_password_not_overwritten_when_account_exists(): void
    {
        config()->set('platform.admin_email', 'platform-admin3@example.com');
        config()->set('platform.admin_password', 'IgnoredNewPassword!');
        config()->set('platform.admin_name', 'Platform Admin');

        $existingPassword = 'ExistingPassword789!';
        User::factory()->create([
            'email' => 'platform-admin3@example.com',
            'password' => Hash::make($existingPassword),
            'role' => UserRole::Member,
            'is_active' => false,
        ]);

        $this->seed(AdminUserSeeder::class);

        $freshUser = User::where('email', 'platform-admin3@example.com')->first();
        $this->assertNotNull($freshUser);
        $this->assertTrue(Hash::check($existingPassword, $freshUser->password));
        $this->assertFalse(Hash::check('IgnoredNewPassword!', $freshUser->password));
        $this->assertSame(UserRole::PlatformAdmin, $freshUser->role);
        $this->assertTrue($freshUser->is_active);
    }

    public function test_platform_admin_generates_password_when_not_set(): void
    {
        config()->set('platform.admin_email', 'platform-admin4@example.com');
        config()->set('platform.admin_password', null);

        $this->seed(AdminUserSeeder::class);

        $user = User::where('email', 'platform-admin4@example.com')->first();
        $this->assertNotNull($user);
        // A generated password must still be stored as a bcrypt hash.
        $this->assertMatchesRegularExpression('/^\$2[aby]\$\d{2}\$/', $user->password);
        $this->assertSame(UserRole::PlatformAdmin, $user->role);
        $this->assertTrue($user->is_active);
    }

    public function test_platform_admin_email_validated_not_empty(): void
    {
        config()->set('platform.admin_email', '');
        config()->set('platform.admin_password', 'SomePassword');
        config()->set('platform.admin_name', 'Platform Admin');

        $this->seed(AdminUserSeeder::class);

        $this->assertDatabaseMissing('users', [
            'email' => '',
        ]);
    }

    public function test_platform_admin_role_assigned_correctly(): void
    {
        config()->set('platform.admin_email', 'platform-admin5@example.com');
        config()->set('platform.admin_password', 'Password999!');
        config()->set('platform.admin_name', 'Platform Admin');

        $this->seed(AdminUserSeeder::class);

        $user = User::where('email', 'platform-admin5@example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame(UserRole::PlatformAdmin, $user->role);
    }
}
