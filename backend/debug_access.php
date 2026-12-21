<?php

use App\Models\Church;
use App\Models\Classe;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$churchA = Church::first();
$admin = User::where('role', 'admin')->first();
$classA1 = Classe::where('name', 'A1-C1')->first();
$classA2 = Classe::where('name', 'A2-C1')->first();

echo 'Church A ID: '.$churchA->id."\n";
echo 'Admin church_id: '.$admin->church_id."\n";
echo 'Class A1 church_id: '.$classA1->church_id."\n";
echo 'Class A2 church_id: '.$classA2->church_id."\n";
echo 'Admin can access A1: '.($admin->canAccessClass($classA1) ? 'yes' : 'no')."\n";
echo 'Admin can access A2: '.($admin->canAccessClass($classA2) ? 'yes' : 'no')."\n";
echo 'Admin scope: '.$admin->getScope()."\n";
echo 'Admin role: '.$admin->role->value."\n";
