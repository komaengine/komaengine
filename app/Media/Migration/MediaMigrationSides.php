<?php

namespace App\Media\Migration;

use App\Media\MediaStorage;
use Illuminate\Support\Facades\Storage;

/**
 * Where a media migration's two ends come from, and who switches the site
 * between them.
 *
 * The end the media disk is now comes from the media disk's settings; the
 * other from config/filesystems.php's media_local (the local media folder)
 * or media_bucket: the MEDIA_S3_* values, read while MEDIA_DISK_DRIVER is
 * still local, or on a Settings-managed site the bucket values in Settings
 * (SettingsConfigBridge). MediaStorage::managedBy() says which: when the
 * environment chooses, the operator makes the switch by changing
 * MEDIA_DISK_DRIVER and the migration waits for that; when Settings do, the
 * migration switches media_disk itself.
 */
class MediaMigrationSides
{
    /** The server environment chooses the media disk; the operator switches it. */
    public const ENVIRONMENT = 'environment';

    /** The settings table chooses the media disk; the migration switches it. */
    public const SETTINGS = 'settings';

    public function __construct(protected MediaStorage $storage) {}

    /** local or bucket: the kind of the media disk now, or null when its driver is unsupported. */
    public function activeKind(): ?string
    {
        return match ($this->storage->driver()) {
            MediaStorage::LOCAL => MediaSide::LOCAL,
            MediaStorage::S3 => MediaSide::BUCKET,
            default => null,
        };
    }

    /**
     * The media disk as MediaStorage::describe() gives it.
     *
     * @return array<string, string>
     */
    public function activeDescription(): array
    {
        return $this->storage->describe();
    }

    public function side(string $kind): MediaSide
    {
        return $kind === MediaSide::LOCAL ? $this->local() : $this->bucket();
    }

    public function local(): LocalMediaSide
    {
        $config = $this->storage->isLocal()
            ? (array) config('filesystems.disks.media')
            : (array) config('filesystems.media_local');

        return new LocalMediaSide((string) ($config['root'] ?? storage_path('app/media')));
    }

    /** @throws MediaMigrationFailed when the bucket settings cannot be used */
    public function bucket(): BucketMediaSide
    {
        $config = $this->storage->driver() === MediaStorage::S3
            ? (array) config('filesystems.disks.media')
            : (array) config('filesystems.media_bucket');

        if (($config['driver'] ?? null) !== MediaStorage::S3) {
            $problems = [];
            foreach ((array) ($config['invalid'] ?? []) as $name => $reason) {
                $problems[] = "{$name} {$reason}";
            }

            throw new MediaMigrationFailed('not_configured', 'The bucket settings cannot be used: '
                .($problems === [] ? 'they are incomplete' : implode('; ', $problems)).'. See docs/storage.md.');
        }

        return new BucketMediaSide($config);
    }

    /** Who switches the site to the target: ENVIRONMENT or SETTINGS. */
    public function managedBy(): string
    {
        return MediaStorage::managedBy() === MediaStorage::SETTINGS ? self::SETTINGS : self::ENVIRONMENT;
    }

    /**
     * Makes this process use the target as its media disk, after a
     * settings-managed switch has stored it.
     */
    public function useInThisProcess(MediaSide $target): void
    {
        config(['filesystems.disks.media' => $target->diskConfig()]);
        Storage::forgetDisk('media');
    }
}
