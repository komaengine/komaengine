<?php

$releaseVersionPath = base_path('VERSION');
$releaseVersion = is_file($releaseVersionPath)
    ? trim((string) file_get_contents($releaseVersionPath))
    : '';

if (preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?\z/D', $releaseVersion) !== 1) {
    throw new RuntimeException('KomaEngine VERSION is missing or invalid.');
}

return [
    'version' => $releaseVersion,

    // Set by the shipped Docker Compose stack, which provides MariaDB.
    'runtime' => env('KOMA_RUNTIME', 'standard'),

    'release' => [
        'commit' => env('KOMA_RELEASE_COMMIT', 'unavailable'),
        'build_id' => env('KOMA_RELEASE_BUILD_ID', 'development'),
        'source_dirty' => env('KOMA_RELEASE_DIRTY', 'unknown'),
        'trusted' => env('KOMA_TRUSTED_BUILD', false),
        'metadata_path' => base_path('KOMA-BUILD-METADATA.txt'),
    ],

    // Where the admin's help links point. The same guides ship in docs/.
    'docs_url' => 'https://github.com/komaengine/komaengine/blob/main/docs',

    'paths' => [
        // Bundled with this release; a bundled slug always wins.
        'plugins' => base_path('plugins'),
        'themes' => base_path('themes'),
        // Installed from the directory or by upload. They live under storage/
        // so they persist on the Docker storage volume and in backups.
        'installed_plugins' => storage_path('app/extensions/plugins'),
        'installed_themes' => storage_path('app/extensions/themes'),
    ],

    'extensions' => [
        // KOMA_EXTENSION_INSTALLS=false turns off installing, uploading,
        // updating, and deleting extensions; enabling and activating still work.
        'installs' => (bool) env('KOMA_EXTENSION_INSTALLS', true),
        // The signed list of first-party packages, fetched only when an
        // administrator browses or installs from it.
        'directory_url' => 'https://komaengine.com/directory/index.json',
        // Largest package ZIP accepted, by upload or from the directory.
        'upload_max_kb' => 51200,
    ],

    'uploads' => [
        'page_mimes' => ['jpg', 'jpeg', 'png', 'webp'],
        'page_max_kb' => 20480,
        // Lets the uploader return per-file recovery feedback just above the
        // durable 20 MB limit instead of failing an entire browser selection.
        'page_temporary_max_kb' => 25600,
        // Pages one person may send from the uploader in a minute.
        'page_requests_per_minute' => 1200,
        'page_max_width' => 20000,
        'page_max_height' => 20000,
        'bulk_max_chapters' => 25,
        'bulk_max_pages_per_chapter' => 500,
    ],

    'images' => [
        // Guards decompression bombs before GD allocates the decoded bitmap.
        'decode_max_pixels' => 12000000,
        'pages' => [
            'max_width' => 2400,
            'max_height' => 4000,
        ],
        'covers' => [
            'width' => 1000,
            'height' => 1400,
            'thumbnail_width' => 300,
            'thumbnail_height' => 420,
        ],
        // Site logo and icon set under Settings → Branding.
        'branding' => [
            'logo_max_width' => 512,
            'logo_max_height' => 256,
            'icon_size' => 512,
        ],
        'quality' => [
            'webp' => 82,
            'jpeg' => 88,
            'png_compression' => 7,
        ],
    ],

    'watermark' => [
        // Seconds one queued batch works on the pages already on the site
        // before it saves its place and queues the next.
        'batch_seconds' => 60,

        // Seconds a marked copy stays after its page shows another file, for
        // readers whose request had already found it.
        'grace_seconds' => 5,
    ],

    'media_migration' => [
        // Seconds koma:media:migrate waits after pausing media changes, so
        // an upload that started just before it finishes before the last
        // copy pass lists the media.
        'settle_seconds' => 5,

        // Seconds one queued batch of a move started from Settings works
        // before it saves its progress and queues the next, well under any
        // queue worker's timeout. A batch that gets nothing done (a bucket
        // slow to list) gives the next one twice as long.
        'batch_seconds' => 60,
    ],

    'archives' => [
        'default_schema_version' => 2,
        'imports' => [
            'max_archive_kb' => 512000,
            'max_entries' => 10000,
            'max_manifest_bytes' => 5242880,
            'max_entry_bytes' => 26214400,
            'max_expanded_bytes' => 5368709120,
            'max_compression_ratio' => 200,
            // Record counts one manifest may describe. They are checked
            // before any per-record validation, and exports are held to the
            // same counts so every exported archive stays importable. Media
            // files are already bounded by max_entries.
            'max_genres' => 100,
            'max_tags' => 1000,
            'max_chapters' => 5000,
        ],
        // Applied to an imported external gallery when its manifest does not
        // say. Galleries land private and unpublished either way.
        'external_defaults' => [
            'series_status' => 'completed',
            'reading_direction' => 'rtl',
            'content_rating' => 'mature',
        ],
    ],

    'updates' => [
        // Fetched once a day, only after an administrator turns update checks
        // on. The request carries no query string, cookies, or site details.
        'feed_url' => 'https://komaengine.com/releases/latest.json',
        // KOMA_UPDATE_CHECK=false keeps checks off whatever the admin chooses.
        'allowed' => (bool) env('KOMA_UPDATE_CHECK', true),
        // The signed core update manifest, fetched in the same daily check
        // and when an administrator clicks Check now.
        'manifest_url' => 'https://komaengine.com/releases/update.json',
        // KOMA_SELF_UPDATE=false turns off one-click and automatic core updates.
        'self_update_allowed' => (bool) env('KOMA_SELF_UPDATE', true),
        // Rehearsals only: an HTTPS address serving releases/latest.json,
        // releases/update.json, and the ZIP it names, in place of
        // komaengine.com. Ignored when APP_ENV=production. See
        // App\Engine\Updates\TestUpdateFeed.
        'test_feed' => env('KOMA_TEST_UPDATE_FEED'),
    ],

    'trust' => [
        // Ed25519 public keys that sign update.json and the directory index.
        // Key id => base64 raw 32-byte public key, where the key id is the
        // first 16 hex characters of the key's SHA-256.
        'keys' => [
            // The production key, made November 23, 2026; its private half
            // stays offline with the maintainer.
            'c00c935ce583eb48' => 'HJhm9z4vbO2wEWA9R2gClK+wS/jkv974SlPRz/5SLLg=',
        ],
        // Comma-separated id:base64 pairs; ignored when APP_ENV=production.
        'test_keys' => env('KOMA_TRUST_TEST_KEYS'),
        'hosts' => ['https://komaengine.com/'],
    ],

    // Limits for unpacking a downloaded or uploaded package.
    'packages' => [
        'extension' => [
            'max_entries' => 2000,
            'max_expanded_bytes' => 52428800,
            'max_entry_bytes' => 20971520,
            'max_compression_ratio' => 200,
        ],
        // The release ZIP: 8,824 entries, 45 MB expanded, and 6,921 PHP files
        // in 1.4.0, which adds the AWS SDK trimmed to S3 (untrimmed it would
        // be 13,889 entries and 109 MB).
        'core' => [
            'max_entries' => 30000,
            'max_expanded_bytes' => 209715200,
            'max_entry_bytes' => 52428800,
            'max_compression_ratio' => 200,
        ],
    ],

    'queue' => [
        // When true, `schedule:run` also starts a queue worker every minute,
        // so a hosting panel needs one cron job. Keep it false wherever a
        // separate worker runs (Docker Compose, the Ubuntu systemd services).
        'via_scheduler' => (bool) env('KOMA_QUEUE_VIA_SCHEDULER', false),
    ],

    'reading' => [
        'series_per_page' => 24,
    ],

    'plugins' => [
        // Requests a minute one address may make to all plugin webhooks.
        'webhook_rate_limit_per_minute' => 120,
    ],

    'account' => [
        // Profile and password changes a minute one signed-in reader may make.
        'update_rate_limit_per_minute' => 6,
        // Password reset requests and attempts: per IP address a minute, and
        // per email address an hour, on top of the broker's one link a minute.
        'password_reset_per_minute' => 5,
        'password_reset_per_hour' => 5,
    ],

    'comments' => [
        'enabled' => true,
        'hold_for_moderation' => false,
        'body_min_length' => 2,
        'body_max_length' => 2000,
        'max_links' => 5,
        'owner_edit_window_minutes' => 15,
        'per_page' => 20,
        'rate_limit_per_minute' => 5,
        'report_rate_limit_per_minute' => 6,
        'report_details_max_length' => 1000,
        'minimum_submit_seconds' => 2,
        'form_token_max_age_seconds' => 7200,
    ],

    'hooks' => [
        [
            'name' => 'koma.booted',
            'type' => 'action',
            'arguments' => 'none',
            'trigger' => 'After the engine, active theme, and enabled plugins boot.',
        ],
        [
            'name' => 'series.saved',
            'type' => 'action',
            'arguments' => 'App\Models\Series $series',
            'trigger' => 'After a series is created or updated.',
        ],
        [
            'name' => 'series.deleted',
            'type' => 'action',
            'arguments' => 'App\Models\Series $series',
            'trigger' => 'After a series is deleted.',
        ],
        [
            'name' => 'chapter.saved',
            'type' => 'action',
            'arguments' => 'App\Models\Chapter $chapter',
            'trigger' => 'After a chapter is created or updated.',
        ],
        [
            'name' => 'chapter.deleted',
            'type' => 'action',
            'arguments' => 'App\Models\Chapter $chapter',
            'trigger' => 'After a chapter is deleted.',
        ],
        [
            'name' => 'chapter.published',
            'type' => 'action',
            'arguments' => 'App\Models\Chapter $chapter',
            'trigger' => 'When a chapter becomes publicly published, immediately or when its schedule is due.',
        ],
        [
            'name' => 'chapter.scheduled',
            'type' => 'action',
            'arguments' => 'App\Models\Chapter $chapter',
            'trigger' => 'When a chapter is scheduled or rescheduled for future publication.',
        ],
        [
            'name' => 'chapter.submitted',
            'type' => 'action',
            'arguments' => 'App\Models\Chapter $chapter',
            'trigger' => 'After a chapter is sent for review, on a site that reviews chapters before publishing.',
        ],
        [
            'name' => 'chapter.reviewed',
            'type' => 'action',
            'arguments' => 'App\Models\Chapter $chapter, string $decision, App\Models\User $editor',
            'trigger' => 'After an editor decides on a submitted chapter. The decision is "approved" or "returned".',
        ],
        [
            'name' => 'page.saved',
            'type' => 'action',
            'arguments' => 'App\Models\Page $page',
            'trigger' => 'After an existing chapter page is reordered or replaced.',
        ],
        [
            'name' => 'page.deleted',
            'type' => 'action',
            'arguments' => 'App\Models\Page $page',
            'trigger' => 'After a chapter page is deleted and the remaining order is durable.',
        ],
        [
            'name' => 'chapter.access',
            'type' => 'filter',
            'arguments' => 'App\Publishing\ChapterAccessDecision $decision, App\Models\Chapter $chapter, ?App\Models\User $viewer, string $context',
            'trigger' => 'When core allows a viewer to open a chapter in the reader, load one of its pages, or comment on it; a callback may only deny.',
        ],
        [
            'name' => 'reader.locked_panel',
            'type' => 'filter',
            'arguments' => 'Htmlable $content, App\Publishing\ChapterAccessDecision $decision, App\Models\Chapter $chapter, ?App\Models\User $viewer',
            'trigger' => 'When a theme renders the locked page for a chapter a plugin denied.',
        ],
        [
            'name' => 'chapter.badges',
            'type' => 'filter',
            'arguments' => 'array $badges, Illuminate\Support\Collection $chapters, ?App\Models\User $viewer',
            'trigger' => 'Once per chapter list a theme renders; returns plain-text labels keyed by chapter ID.',
        ],
        [
            'name' => 'reader.view',
            'type' => 'action',
            'arguments' => 'App\Models\Chapter $chapter',
            'trigger' => 'Before a published chapter reader response is rendered, once chapter access allows it.',
        ],
        [
            'name' => 'comment.created',
            'type' => 'action',
            'arguments' => 'App\Models\Comment $comment',
            'trigger' => 'After a reader comment is stored, approved or held for moderation.',
        ],
        [
            'name' => 'comment.reported',
            'type' => 'action',
            'arguments' => 'App\Models\CommentReport $report, App\Models\Comment $comment',
            'trigger' => 'After a unique reader report is stored.',
        ],
        [
            'name' => 'comment.moderated',
            'type' => 'action',
            'arguments' => 'App\Models\Comment $comment, string $action, App\Models\User $moderator',
            'trigger' => 'After a comment moderation action is durable.',
        ],
        [
            'name' => 'watermark.finished',
            'type' => 'action',
            'arguments' => 'string $action, int $changed, int $skipped',
            'trigger' => 'Once, after the watermark was added to (apply) or removed from (remove) the pages already on the site. page.saved does not run for each of them.',
        ],
        [
            'name' => 'user.registered',
            'type' => 'action',
            'arguments' => 'App\Models\User $user',
            'trigger' => 'After someone creates an account on the registration page, before they are signed in.',
        ],
        [
            'name' => 'archive.import.finished',
            'type' => 'action',
            'arguments' => 'App\Models\SeriesArchiveImport $import',
            'trigger' => 'When a queued archive import ends, whether it succeeded or failed.',
        ],
        [
            'name' => 'archive.gallery_adapters',
            'type' => 'filter',
            'arguments' => 'array $adapters (App\Archives\Contracts\GalleryArchiveAdapter instances)',
            'trigger' => 'When an archive import checks for gallery formats besides Koma Archive.',
        ],
        [
            'name' => 'archive.import.multiple_enabled',
            'type' => 'filter',
            'arguments' => 'bool $enabled',
            'trigger' => 'When the importer decides whether one upload may hold several archives; only a strict true enables it.',
        ],
        [
            'name' => 'archive.import.multiple_max_files',
            'type' => 'filter',
            'arguments' => 'int $maximum',
            'trigger' => 'When several archives per upload are enabled, to cap how many one upload may hold.',
        ],
        [
            'name' => 'admin.menu',
            'type' => 'filter',
            'arguments' => 'array $menu (primary, manage, system item lists)',
            'trigger' => 'When the admin sidebar is rendered; plugins may add items that link to their admin pages.',
        ],
        [
            'name' => 'admin.footer_text',
            'type' => 'filter',
            'arguments' => 'string $text',
            'trigger' => 'When the admin footer text is rendered.',
        ],
        [
            'name' => 'monetization.slot',
            'type' => 'filter',
            'arguments' => 'Htmlable $content, string $slot, array $context',
            'trigger' => 'For each ad spot of a page, while Community advertising is on. $slot is header, footer, home, browse, series, reader-before, reader-between, or reader-after.',
        ],
        [
            'name' => 'monetization.ad_free',
            'type' => 'filter',
            'arguments' => 'bool $adFree, ?User $viewer',
            'trigger' => 'Once per page view, before its first ad spot. Return true to show this reader no ads.',
        ],
        [
            'name' => 'analytics.event',
            'type' => 'action',
            'arguments' => 'App\\Engine\\Analytics\\CommunityAnalyticsEvent $event',
            'trigger' => 'After an authorized public series-detail or reader view is counted.',
        ],
    ],
];
