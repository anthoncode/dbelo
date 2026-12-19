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
    | ── WHICH DISK HOLDS WHAT IS NOT DECIDED HERE ─────────────────────────────
    |
    | This file says what each disk IS. config/dbelo.php → storage says which
    | one each KIND of file goes to (master, download, preview, media,
    | avatars), and every row in sound_files remembers the disk it actually
    | landed on. That separation is what makes a provider change a change of
    | environment variables: new uploads can go to a bucket while the existing
    | catalogue stays on the old disk, and both are served correctly at the
    | same time.
    |
    | ── PUBLIC MEANS "HAS A URL" ──────────────────────────────────────────────
    |
    | App\Support\ObjectStorage::isPubliclyAddressable() answers by looking for
    | a configured `url` on the disk, and nothing else. A disk WITHOUT one
    | cannot be addressed by a browser and is served through a controller; a
    | disk WITH one is hotlinkable. Adding `url` to a disk that holds masters
    | is therefore not a cosmetic change — it is the whole access model.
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

        /*
        | Master audio files and paid downloads. Deliberately outside public/
        | so nobody can bypass the quota check by guessing a URL. Served only
        | through a controller that verifies session, plan and daily quota.
        */
        'sounds_private' => [
            'driver' => 'local',
            'root' => storage_path('app/sounds'),
            'throw' => false,
            'report' => false,
        ],

        /*
        | Where backups land.
        |
        | Its own disk so the destination is one line to change: today it is
        | this machine, and the day R2 is on it becomes 'r2' in config/backup.php
        | without touching anything else.
        |
        | A backup on the same disk as the database is not a backup — it is an
        | undo button. A useful one, because "I broke the data with a bad
        | query" is the most likely accident while building, but it survives
        | nothing that happens to the machine.
        */
        'backups' => [
            'driver' => 'local',
            'root' => storage_path('app/backups'),
            'throw' => false,
            'report' => false,
        ],

        /*
        | ── CLOUDFLARE R2, THE PRIVATE BUCKET ────────────────────────────────
        |
        | Masters and paid downloads. Speaks the S3 protocol, so it uses the
        | same driver with a custom endpoint. Chosen over S3 because R2 does
        | not charge for egress, and serving audio is almost entirely egress.
        |
        | NO `url`, AND THAT IS THE POINT. This bucket must have public access
        | DISABLED in the Cloudflare dashboard. Nothing in it is addressable;
        | DownloadController runs the claim, plan, quota and licence checks and
        | only then asks the bucket to sign a link that lives five minutes.
        | Give this disk a `url` and every master on the site becomes a public
        | file, silently, with no error anywhere to notice.
        */
        'r2' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('R2_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'throw' => false,
            'report' => false,
        ],

        /*
        | ── CLOUDFLARE R2, THE PUBLIC BUCKET ─────────────────────────────────
        |
        | Previews, waveform images and editor media: everything a browser is
        | meant to fetch directly and a CDN is meant to cache.
        |
        | A SECOND BUCKET RATHER THAN A FOLDER, because public access in R2 is
        | a property of the bucket, not of an object. One bucket holding both
        | would have to be public to serve previews, and then the masters in it
        | are public too — a prefix is a naming convention, not a boundary.
        | Separate buckets also mean the API token used by this application can
        | be scoped, so a mistake in one cannot reach the other.
        |
        | NO `visibility` KEY. Flysystem turns that into an x-amz-acl header on
        | every write, and R2 does not implement object ACLs — the write either
        | fails or the header is ignored, depending on the day. Public reading
        | is granted once, on the bucket, in the Cloudflare dashboard, not per
        | object on every upload.
        |
        | R2_PUBLIC_URL MUST BE A CUSTOM DOMAIN. The pub-*.r2.dev address that
        | R2 offers is, in Cloudflare's own words, rate-limited and for
        | development only: it is not CDN-cached and it is throttled. Admin →
        | Storage warns when it finds one, because the failure it produces
        | arrives under load, long after the day it looked fine.
        */
        'r2_public' => [
            'driver' => 's3',
            'key' => env('R2_ACCESS_KEY_ID'),
            'secret' => env('R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('R2_PUBLIC_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'url' => env('R2_PUBLIC_URL'),
            'use_path_style_endpoint' => true,
            'throw' => false,
            'report' => false,
        ],

        /*
        | Backblaze B2. Also S3-compatible — same driver, different endpoint.
        |
        | Cheaper per stored GB than R2, and egress is free up to three times
        | what you store, then unlimited through Cloudflare. It is here so the
        | choice between the two stays a change of environment variables
        | rather than a change of code: the point of this file is that the
        | application talks to ONE protocol and the provider is a detail.
        */
        'b2' => [
            'driver' => 's3',
            'key' => env('B2_ACCESS_KEY_ID'),
            'secret' => env('B2_SECRET_ACCESS_KEY'),
            'region' => env('B2_REGION', 'us-west-004'),
            'bucket' => env('B2_BUCKET'),
            'endpoint' => env('B2_ENDPOINT'),
            'url' => env('B2_PUBLIC_URL'),
            'use_path_style_endpoint' => true,
            'throw' => false,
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
