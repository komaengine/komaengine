<?php

// Media on the local disk: a private folder, as on every site before 1.4.
$mediaLocal = [
    'driver' => 'local',
    'root' => storage_path('app/media'),
    'visibility' => 'private',
    'throw' => false,
    'report' => false,
];

// The bucket values, read whatever MEDIA_DISK_DRIVER says, so a local site can
// move its media into the bucket they describe (koma:media:migrate).
$mediaBucket = [
    'MEDIA_S3_BUCKET' => env('MEDIA_S3_BUCKET'),
    'MEDIA_S3_REGION' => env('MEDIA_S3_REGION'),
    'MEDIA_S3_ENDPOINT' => env('MEDIA_S3_ENDPOINT'),
    'MEDIA_S3_ACCESS_KEY_ID' => env('MEDIA_S3_ACCESS_KEY_ID'),
    'MEDIA_S3_SECRET_ACCESS_KEY' => env('MEDIA_S3_SECRET_ACCESS_KEY'),
    'MEDIA_S3_PATH_STYLE' => env('MEDIA_S3_PATH_STYLE'),
    'MEDIA_S3_PREFIX' => env('MEDIA_S3_PREFIX'),
    'MEDIA_S3_ALLOW_HTTP' => env('MEDIA_S3_ALLOW_HTTP'),
];

// Who chooses media storage (docs/storage.md): the server environment when it
// sets MEDIA_DISK_DRIVER to anything but local, or any bucket value; otherwise
// Settings → Media & Storage, which SettingsConfigBridge applies at boot. The
// two flags alone do not count: Docker sets them to false for every site.
$mediaFromEnvironment = ! in_array(env('MEDIA_DISK_DRIVER'), [null, '', 'local'], true)
    || array_filter(array_diff_key($mediaBucket, ['MEDIA_S3_PATH_STYLE' => 0, 'MEDIA_S3_ALLOW_HTTP' => 0]),
        fn ($value) => is_string($value) && trim($value) !== '') !== [];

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
            'url' => env('APP_URL', '').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Media stays on the local disk unless MEDIA_DISK_DRIVER=s3 selects a
        // private bucket from the MEDIA_S3_* values, never from AWS_*
        // (docs/storage.md), or Settings select one (media_managed_by below).
        // Values that cannot be used give a disk that refuses every call, and
        // koma:doctor names the value to fix.
        'media' => env('MEDIA_DISK_DRIVER', 'local') === 'local'
            ? $mediaLocal
            : App\Media\MediaStorage::diskConfig(['MEDIA_DISK_DRIVER' => env('MEDIA_DISK_DRIVER')] + $mediaBucket),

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

    /*
    |--------------------------------------------------------------------------
    | Media Migration
    |--------------------------------------------------------------------------
    |
    | The two places koma:media:migrate moves media between, whichever one the
    | media disk is now: the local media folder, and the bucket the MEDIA_S3_*
    | values describe, or Settings' bucket values on a Settings-managed site
    | (docs/storage.md). Neither is used for anything else.
    |
    */

    'media_local' => $mediaLocal,

    'media_bucket' => App\Media\MediaStorage::diskConfig(['MEDIA_DISK_DRIVER' => 's3'] + $mediaBucket),

    /*
    |--------------------------------------------------------------------------
    | Media Storage Source
    |--------------------------------------------------------------------------
    |
    | environment: the MEDIA_* values above choose the media disk, and Settings
    | shows them read-only. settings: the settings table's media_disk and bucket
    | values replace the media and media_bucket disks at boot. media_allow_http
    | lets a bucket address typed in Settings use http://, for a test server.
    |
    */

    'media_managed_by' => $mediaFromEnvironment ? 'environment' : 'settings',

    'media_allow_http' => env('MEDIA_S3_ALLOW_HTTP'),

    /*
    |--------------------------------------------------------------------------
    | Media CDN
    |--------------------------------------------------------------------------
    |
    | An https:// address of a CDN that pulls /media/ and /branding/ from this
    | site, so media that is public to everyone is linked and cached there
    | (App\Media\MediaCdn, docs/storage.md). MEDIA_CDN_URL wins; when it is
    | empty, SettingsConfigBridge puts the address saved in Settings → Media &
    | Storage here at boot. Empty means no CDN, and nothing changes.
    |
    */

    'media_cdn_url' => env('MEDIA_CDN_URL'),

    'media_cdn_from_environment' => is_string(env('MEDIA_CDN_URL')) && trim(env('MEDIA_CDN_URL')) !== '',

];
