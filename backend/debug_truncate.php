<?php

use App\Enums\UserRole;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Simulate what the test does
// First, truncate the role_permission table (like RefreshDatabase would)
DB::table('role_permission')->truncate();

// Then seed the PermissionSeeder
$kernel = $app->make(Kernel::class);
$kernel->call('db:seed', ['--class' => 'PermissionSeeder', '--force' => true]);

// Check the state
echo 'role_permission count after seeder: '.DB::table('role_permission')->count()."\n";
echo 'rolePermissionsSeeded: '.(Permission::rolePermissionsSeeded() ? 'yes' : 'no')."\n";

// Get Admin permissions
$rolePermissions = Permission::getPermissionsForRole('admin');
echo "Admin permission keys: \n";
foreach ($rolePermissions as $key) {
    echo "  - $key\n";
}

// Create an admin user and check permissions
$user = new User;
$user->forceFill(['role' => UserRole::Admin]);
$user->save();

// Check user permissions
echo "\nUser permissions after save:\n";
echo '  has manage_users: '.(Permission::userHasPermission($user, 'manage_users') ? 'yes' : 'no')."\n";
echo '  has manage_members: '.(Permission::userHasPermission($user, 'manage_members') ? 'yes' : 'no')."\n";
