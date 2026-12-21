<?php

use App\Enums\UserRole;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Simulate the test's setUp
// RefreshDatabase truncates the database
DB::table('role_permission')->delete();
DB::table('users')->delete();

// Seed the PermissionSeeder
$kernel = $app->make(Kernel::class);
$kernel->call('db:seed', ['--class' => 'PermissionSeeder', '--force' => true]);

// Check state
echo 'role_permission count: '.DB::table('role_permission')->count()."\n";
echo 'rolePermissionsSeeded: '.(Permission::rolePermissionsSeeded() ? 'yes' : 'no')."\n";

// Create admin user (as the test does)
$admin = new User([
    'name' => 'Test Admin',
    'email' => 'testadmin@example.com',
    'role' => UserRole::Admin->value,
    'church_id' => 1,
    'application_status' => 'approved',
    'is_active' => true,
    'password' => bcrypt('password'),
    'email_verified_at' => now(),
]);
$admin->save();

// Check user permissions
echo 'Admin has manage_users: '.(Permission::userHasPermission($admin, 'manage_users') ? 'yes' : 'no')."\n";
echo 'Admin has manage_members: '.(Permission::userHasPermission($admin, 'manage_members') ? 'yes' : 'no')."\n";
