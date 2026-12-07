<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Варіанти фото лендінгу й портфоліо (арх. 11.7, задача 1.3.1): публічна частина сховища, яку Caddy віддає
        // як /media/* з immutable-кешем (deploy/Caddyfile). Імена файлів — випадкові токени, тож не змінюються.
        'media' => [
            'driver' => 'local',
            'root' => storage_path('app/public/media'),
            'visibility' => 'public',
            'throw' => true,
            'report' => false,
        ],

        // Оригінали завантажених фото (з EXIF і GPS): лише для обробки в черзі media, назовні не віддаються.
        'media-originals' => [
            'driver' => 'local',
            'root' => storage_path('app/private/media-originals'),
            'throw' => true,
            'report' => false,
        ],

        // Аудіо голосових команд (voice_inputs, арх. 8.3, 9.6; задача 1.5.3): лише приватна частина сховища (том media
        // на сервері), назовні не віддається. Видаляє ai:prune-voice-audio після retention_until.
        'voice' => [
            'driver' => 'local',
            'root' => storage_path('app/private/voice'),
            'throw' => true,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
