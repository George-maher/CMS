<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform Administrator Bootstrap
    |--------------------------------------------------------------------------
    |
    | Used by Database\Seeders\AdminUserSeeder. The password is optional: when
    | it is omitted a random one is generated and printed once by the seeder.
    | No credential ever lives in the repository.
    |
    */

    'admin_email' => env('PLATFORM_ADMIN_EMAIL'),

    'admin_password' => env('PLATFORM_ADMIN_PASSWORD'),

    'admin_name' => env('PLATFORM_ADMIN_NAME', 'Platform Admin'),

];
