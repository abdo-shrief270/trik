<?php

declare(strict_types=1);

/*
 * Media storage and scanning (#94, #65): WhatsApp media both ways and other uploads (deposit proofs, #563). Files are
 * private objects on MEDIA_DISK, served only through short-lived signed URLs, after a virus scan.
 */
return [
    // A disk from config/filesystems.php: `media` (the private local disk, the default) or `media_s3` (S3 or MinIO,
    // MEDIA_S3_*). Production: the API, the workers and the scheduler must see the same files, so either media_s3 or the
    // shared `app_private` volume (infra/production/compose.yml).
    'disk' => env('MEDIA_DISK', 'media'),

    // How long a signed download URL works (seconds).
    'url_ttl_seconds' => (int) env('MEDIA_URL_TTL_SECONDS', 300),

    // Message media is deleted this many days after it was stored (0 = kept). The message stays, without its file.
    'retention_days' => (int) env('MEDIA_RETENTION_DAYS', 180),
    // An upload never attached to a message is deleted after this many hours.
    'unattached_hours' => (int) env('MEDIA_UNATTACHED_HOURS', 24),
    // Infected files stay in quarantine this long (for a look by staff), then are deleted.
    'quarantine_days' => (int) env('MEDIA_QUARANTINE_DAYS', 30),
    // Stored bytes no file row stands for (a store whose transaction rolled back, a worker killed mid-store) are deleted
    // by the daily media:prune once they are this many hours old.
    'orphan_hours' => (int) env('MEDIA_ORPHAN_HOURS', 6),
    // Bytes a workspace may keep, in MB (0 = no limit).
    'workspace_quota_mb' => (int) env('MEDIA_WORKSPACE_QUOTA_MB', 0),
    // Bytes one member may hold in uploads not sent yet, in MB (0 = no limit): ten 100 MB documents by default. Sent
    // files count against the workspace's quota only.
    'member_quota_mb' => (int) env('MEDIA_MEMBER_QUOTA_MB', 1024),

    // The most a file of each kind may weigh, in KB. Defaults are WhatsApp's own limits.
    'max_kb' => [
        'image' => (int) env('MEDIA_MAX_IMAGE_KB', 5 * 1024),
        'video' => (int) env('MEDIA_MAX_VIDEO_KB', 16 * 1024),
        'audio' => (int) env('MEDIA_MAX_AUDIO_KB', 16 * 1024),
        'document' => (int) env('MEDIA_MAX_DOCUMENT_KB', 100 * 1024),
        'sticker' => (int) env('MEDIA_MAX_STICKER_KB', 500),
    ],

    'scanner' => [
        // clamav (clamd over a socket), none (no scan: files are served unscanned; an explicit choice), fake (tests and
        // local; refused in production, where files would stay pending)
        'driver' => env('MEDIA_SCANNER', env('APP_ENV', 'production') === 'production' ? 'clamav' : 'fake'),
        'clamav' => [
            // a unix socket (e.g. /run/clamav/clamd.ctl) wins over host and port
            'socket' => env('CLAMAV_SOCKET'),
            'host' => env('CLAMAV_HOST', '127.0.0.1'),
            'port' => (int) env('CLAMAV_PORT', 3310),
            'timeout' => (int) env('CLAMAV_TIMEOUT', 30),
            // clamd's StreamMaxLength must be at least the largest file (100 MB for documents)
            'chunk_bytes' => 65536,
        ],
    ],

    // ffmpeg turns a browser's WebM voice recording into an Ogg/Opus voice note. Unset or not executable: the recording
    // is sent as a document (WhatsApp has no WebM audio).
    'ffmpeg' => env('MEDIA_FFMPEG_PATH'),

    'queue' => env('MEDIA_QUEUE', env('WHATSAPP_QUEUE', 'default')),
];
