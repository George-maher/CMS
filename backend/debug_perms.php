<?php

use App\Models\Permission;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Check if role permissions are seeded
echo 'rolePermissionsSeeded: '.(Permission::rolePermissionsSeeded() ? 'yes' : 'no')."\n";

// Get permissions for Admin role - returns array of string keys
$rolePermissions = Permission::getPermissionsForRole('admin');
echo "Admin permission keys:\n";
foreach ($rolePermissions as $key) {
    echo '  - '.$key.'\n';
}

// Check permissions for a sample user
echo "\nChecking user permissions:\n";
$user = User::where('role', 'admin')->first();
if ($user) {
    echo 'User role: '.$user->role->value.'\n';
    $hasManageUsers = Permission::userHasPermission($user, 'manage_users');
    echo '  has manage_users: '.($hasManageUsers ? 'yes' : 'no').'\n';

    $hasManageMembers = Permission::userHasPermission($user, 'manage_members');
    echo '  has manage_members: '.($hasManageMembers ? 'yes' : 'no').'\n';
} else {
    echo "No admin user found\n";
}
