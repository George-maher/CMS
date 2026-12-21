<?php

use App\Models\Permission;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$db = DB::connection();
echo 'Driver: '.$db->getDriverName()."\n";
echo 'Role permission exists: '.(Permission::rolePermissionsSeeded() ? 'yes' : 'no')."\n";
echo 'role_permission count: '.Illuminate\Support\Facades\DB::table('role_permission')->count()."\n";
