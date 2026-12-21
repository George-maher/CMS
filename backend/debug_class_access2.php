<?php

use App\Models\Classe;
use App\Models\User;
use App\Services\ScopeResolver;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$scopeResolver = ScopeResolver::class;
$resolver = resolve($scopeResolver);

$classes = Classe::all();
echo "All classes:\n";
foreach ($classes as $c) {
    echo '  ID: '.$c->id.', Name: '.substr($c->name, 0, 30).', Church ID: '.$c->church_id.', Stage ID: '.$c->stage_id."\n";
}

$admin = User::where('role', 'admin')->first();
if ($admin) {
    echo "\nAdmin: ID=".$admin->id.', church_id='.$admin->church_id.', role='.$admin->role->value."\n";
    $adminScope = $admin->getScope();
    echo 'Admin scope: '.$adminScope->value."\n";

    echo "\nClasses admin can access (canAccessClass):\n";
    foreach ($classes as $c) {
        $canAccess = $resolver->canAccessClass($admin, $c) ? 'YES' : 'NO';
        echo '  ID='.$c->id.', Name='.substr($c->name, 0, 20).', church_id='.$c->church_id.': '.$canAccess."\n";
    }

    echo "\nallowedClassIds result:\n";
    $allowed = $resolver->allowedClassIds($admin);
    if ($allowed === null) {
        echo "  null (Church scope - all classes in same church)\n";
    } else {
        echo '  '.count($allowed).' classes: '.implode(', ', $allowed)."\n";
    }
}
