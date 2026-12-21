<?php

use App\Models\Classe;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$classes = Classe::all();
echo "All classes:\n";
foreach ($classes as $c) {
    echo '  ID: '.$c->id.', Name: '.$c->name.', Church ID: '.$c->church_id.', Stage ID: '.$c->stage_id."\n";
}

$admin = User::where('role', 'admin')->first();
if ($admin) {
    echo "\nAdmin: ID=".$admin->id.', church_id='.$admin->church_id.', role='.$admin->role->value."\n";
    echo 'Admin scope: '.$admin->getScope()->value."\n";

    echo "\nClasses admin can access:\n";
    foreach ($classes as $c) {
        $canAccess = $admin->canAccessClass($c) ? 'YES' : 'NO';
        echo '  ID='.$c->id.', Name='.$c->name.', church_id='.$c->church_id.': '.$canAccess."\n";
    }
}
