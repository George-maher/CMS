<?php

use App\Enums\UserRole;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Simulate RefreshDatabase: truncate role_permission table
echo "Step 1: Truncating role_permission...\n";
DB::table('role_permission')->truncate();

// Simulate the test's setUp: seed PermissionSeeder
echo "Step 2: Running PermissionSeeder...\n";
$kernel = $app->make(Kernel::class);
$kernel->call('db:seed', ['--class' => 'PermissionSeeder', '--force' => true]);

// Check state
echo 'role_permission count: '.DB::table('role_permission')->count()."\n";
echo 'rolePermissionsSeeded: '.(Permission::rolePermissionsSeeded() ? 'yes' : 'no')."\n";

// Simulate the test: create admin user with factory override
echo "Step 3: Creating admin user...\n";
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
echo "Step 4: Checking user permissions...\n";
$hasManageUsers = Permission::userHasPermission($admin, 'manage_users');
echo '  has manage_users: '.($hasManageUsers ? 'yes' : 'no')."\n";

$hasManageMembers = Permission::userHasPermission($admin, 'manage_members');
echo '  has manage_members: '.($hasManageMembers ? 'yes' : 'no')."\n";

// Now simulate actingAs and posting
echo "Step 5: Checking would-acting-As behavior...\n";

// Use the authorization facade to check
$canCreateUsers = Permission::userHasPermission($admin, 'manage_users');
echo '  Admin can manage users: '.($canCreateUsers ? 'YES' : 'NO')."\n";
