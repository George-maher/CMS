<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates the platform administrator.
 *
 * Credentials are never hardcoded. They come from the environment so a
 * deployment can provision the account without the password living in the
 * repository:
 *
 *   PLATFORM_ADMIN_EMAIL     (required)
 *   PLATFORM_ADMIN_PASSWORD  (optional; a random one is generated and printed
 *                             once when it is not set)
 *   PLATFORM_ADMIN_NAME      (optional)
 *
 * Re-running the seeder never overwrites an existing account's password: an
 * operator who rotated the credential must not have it silently reset to the
 * value in `.env` by a later `db:seed`.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        /** @var string|null $email */
        $email = config('platform.admin_email');
        /** @var string|null $password */
        $password = config('platform.admin_password');
        /** @var string $name */
        $name = config('platform.admin_name', 'Platform Admin');

        if (! is_string($email) || trim($email) === '') {
            if (app()->environment('production')) {
                $this->command?->error(
                    'PLATFORM_ADMIN_EMAIL is not set. Refusing to create a platform admin in production '
                    .'without an explicit address.'
                );
            } else {
                $this->command?->warn(
                    'PLATFORM_ADMIN_EMAIL is not set — skipping platform admin creation. '
                    .'Set it in .env to provision the account.'
                );
            }

            return;
        }

        $email = strtolower(trim($email));
        $generated = false;

        if (! is_string($password) || $password === '') {
            $password = Str::password(20);
            $generated = true;
        }

        $existing = User::query()->where('email', $email)->first();

        if ($existing !== null) {
            // Never touch the password of an existing account. Only repair the
            // role/flags so a partially provisioned admin becomes usable.
            $existing->forceFill([
                'role' => UserRole::PlatformAdmin->value,
                'is_active' => true,
            ])->save();

            $this->command?->info("Platform admin already exists: {$email} (password left unchanged).");

            return;
        }

        User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => UserRole::PlatformAdmin->value,
            'is_active' => true,
            'email_verified_at' => Carbon::now(),
        ]);

        $this->command?->info("Platform admin created: {$email}");

        if ($generated) {
            $this->command?->warn("Generated password (shown once): {$password}");
            $this->command?->warn('Store it in a password manager, then rotate it after the first login.');
        }
    }
}
