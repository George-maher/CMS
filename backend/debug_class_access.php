<?php

use App\Models\Church;
use App\Models\Classe;
use App\Models\User;
use App\Services\ScopeResolver;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$churchA = Church::first();
$admin = User::where('role', 'admin')->first();
$classA1 = Classe::where('name', 'A1-C1')->first();
$classA2 = Classe::where('name', 'A2-C1')->first();

echo 'Admin ID: '.$admin->id.', church_id: '.$admin->church_id."\n";
echo 'Class A1 church_id: '.$classA1->church_id.', stage_id: '.$classA1->stage_id."\n";
echo 'Class A2 church_id: '.$classA2->church_id.', stage_id: '.$classA2->stage_id."\n";
echo 'Admin scope: '.$admin->getScope()->value."\n";

// Check ScopeResolver
$resolver = ScopeResolver::class;
$r = resolve($resolver);
echo 'canAccessClass A1: '.($r->canAccessClass($admin, $classA1) ? 'YES' : 'NO')."\n";
echo 'canAccessClass A2: '.($r->canAccessClass($admin, $classA2) ? 'YES' : 'NO')."\n";
echo 'allowedClassIds: '.print_r($r->allowedClassIds($admin), true)."\n";
