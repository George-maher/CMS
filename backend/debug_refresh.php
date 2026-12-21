<?php

use App\Enums\UserRole;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Simulate: RefreshDatabase truncates role_permission, then seeder runs
echo "Step 1: Simulating RefreshDatabase truncation...\n";
DB::table('role_permission')->delete();  // Delete all rows

// Check state after truncation
echo 'role_permission count after delete: '.DB::table('role_permission')->count()."\n";
echo 'rolePermissionsSeeded: '.(Permission::rolePermissionsSeeded() ? 'yes' : 'no')."\n";

// Step 2: Run PermissionSeeder
echo "\nStep 2: Running PermissionSeeder...\n";
$kernel = $app->make(Kernel::class);
$kernel->call('db:seed', ['--class' => 'PermissionSeeder', '--force' => true]);

// Check state after seeder
echo 'role_permission count after seeder: '.DB::table('role_permission')->count()."\n";
echo 'rolePermissionsSeeded: '.(Permission::rolePermissionsSeeded() ? 'yes' : 'no')."\n";

// Step 3: Create admin user (as the test does)
echo "\nStep 3: Creating admin user...\n";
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

// Step 4: Check user permissions
echo "\nStep 4: Checking user permissions...\n";
echo '  has manage_users: '.(Permission::userHasPermission($admin, 'manage_users') ? 'yes' : 'no')."\n";
echo '  has manage_members: '.(Permission::userHasPermission($admin, 'manage_members') ? 'yes' : 'no')."\n";

// Step 5: Clear cache (as might be needed)
echo "\nStep 5: Clearing permission cache...\n";
Permission::clearCache();

// Step 6: Check permissions after cache clear
echo "\nStep 6: Checking user permissions after cache clear...\n";
echo '  has manage_users: '.(Permission::userHasPermission($admin, 'manage_users') ? 'yes' : 'no')."\n";
echo '  has manage_members: '.(Permission::userHasPermission($admin, 'manage_members') ? 'yes' : 'no')."\n";

echo "\n=== COMPLETE ===\n";
