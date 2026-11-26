<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Supabase Storage
    |--------------------------------------------------------------------------
    |
    | Native Supabase Storage API configuration.
    | Uses REST API directly — no S3-compatible layer.
    |
    */

    'project_url' => env('SUPABASE_URL'),

    'anon_key' => env('SUPABASE_ANON_KEY'),

    'service_role_key' => env('SUPABASE_SERVICE_ROLE_KEY'),

    'base_url' => env('SUPABASE_STORAGE_URL'),

    'max_image_size' => (int) env('SUPABASE_MAX_IMAGE_SIZE', 5120),

    'max_document_size' => (int) env('SUPABASE_MAX_DOCUMENT_SIZE', 10240),

    /*
    |--------------------------------------------------------------------------
    | Allowed image types
    |--------------------------------------------------------------------------
    |
    | Single source of truth for accepted image uploads: the request
    | validation, the local storage driver and the Supabase driver all read
    | this map. The key is the content MIME type detected from the file
    | bytes; the value is the extension used to build the storage key, so a
    | client-supplied filename can never decide the extension.
    |
    | Keep this list limited to formats every storage backend can serve
    | without conversion.
    |
    */

    'image_types' => [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage Buckets
    |--------------------------------------------------------------------------
    |
    | Buckets that are automatically created via the supabase:create-buckets
    | command or the storage migration.
    |
    */
    'buckets' => [
        'profiles' => [
            'name' => 'profiles',
            'public' => true,
        ],
        'events' => [
            'name' => 'events',
            'public' => true,
        ],
        'documents' => [
            'name' => 'documents',
            'public' => true,
        ],
        'ids' => [
            'name' => 'ids',
            'public' => true,
        ],
        'attachments' => [
            'name' => 'attachments',
            'public' => false,
        ],
    ],

];
