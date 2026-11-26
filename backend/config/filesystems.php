<?php

/*
|--------------------------------------------------------------------------
| Public media base
|--------------------------------------------------------------------------
|
| Every locally stored file (event images, avatars, ID scans, …) is served
| from this application at `<base>/storage/<key>`. The base MUST be the
| public origin the browser uses to reach this backend; a placeholder value
| here makes every stored image resolve to a host that does not exist, which
| the browser reports as a broken image.
|
| `MEDIA_URL` exists so a deployment can point media at a different origin
| (CDN, object storage, dedicated media host) without changing `APP_URL`,
| which also drives signed URLs, redirects and notifications.
|
*/

$mediaBase = rtrim((string) (env('MEDIA_URL') ?: env('APP_URL', 'http://localhost')), '/');

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | When using Supabase Storage (SUPABASE_URL + SUPABASE_SERVICE_ROLE_KEY set),
    | the actual storage is handled by SupabaseStorageService via REST API.
    | This disk setting only applies to Laravel's filesystem operations.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // Signed URL serving is disabled: no part of the application
            // generates signed storage URLs, and leaving it enabled registers
            // a framework GET|PUT /storage/{path} route that shadows the
            // explicit public-file fallback in routes/web.php. Private files
            // are only ever served through authenticated API endpoints.
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => $mediaBase.'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        /*
        |--------------------------------------------------------------------------
        | Local Fallback for Supabase Storage
        |--------------------------------------------------------------------------
        |
        | When Supabase is not configured, uploaded files are stored here
        | and served via the public/storage symlink.
        |
        */

        'local_uploads' => [
            'driver' => 'local',
            'root' => storage_path('app/public/uploads'),
            'url' => $mediaBase.'/storage/uploads',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

    ],

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
