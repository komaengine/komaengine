<?php

namespace App\Media;

use App\Engine\Settings\Settings;
use App\Engine\Settings\SettingsConfigBridge;
use App\Media\Migration\MediaMigrationFailed;
use App\Media\Migration\MediaMigrationSides;
use App\Media\Migration\MediaMigrator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Settings' switch between the local disk and the saved bucket, for a
 * Settings-managed site that has no media yet. Nothing is copied, so the
 * switch is refused while the database names any media or the old storage
 * holds files; such a site moves with koma:media:migrate, which switches it
 * once every file is copied and checked.
 *
 * The switch runs under the migration lock while no migration or archive
 * import runs, claims the bucket prefix with this site's marker (O13), sets
 * media_disk, and asks queue workers to restart so none keeps the old disk.
 */
class MediaStorageSwitcher
{
    public function __construct(
        private readonly Settings $settings,
        private readonly MediaStorage $storage,
        private readonly StorageMarker $marker,
        private readonly MediaMigrator $migrator,
        private readonly MediaMigrationSides $sides,
    ) {}

    /**
     * Whether the database names any media file or the local media folder
     * holds a file. A bucket is not listed here.
     */
    public function hasMedia(): bool
    {
        foreach (ReferencedMedia::paths(DB::connection()) as $path) {
            return true;
        }

        try {
            foreach ($this->sides->local()->objects() as $object) {
                return true;
            }
        } catch (MediaMigrationFailed) {
            // A link or an unsafe name is something the switch must not leave behind.
            return true;
        }

        return false;
    }

    /**
     * Switches to local or s3 and returns what to tell the administrator.
     *
     * @throws StorageSwitchRefused|MediaMigrationFailed with the reason, when nothing was switched
     */
    public function switchTo(string $driver): string
    {
        if (MediaStorage::managedBy() !== MediaStorage::SETTINGS) {
            throw new StorageSwitchRefused('Media storage is set by the server environment, so it is switched there (MEDIA_DISK_DRIVER), not here.');
        }
        if (! in_array($driver, [MediaStorage::LOCAL, MediaStorage::S3], true)) {
            throw new StorageSwitchRefused('Choose the local disk or the bucket.');
        }
        if ($this->storage->driver() === $driver) {
            throw new StorageSwitchRefused($driver === MediaStorage::S3 ? 'Media is already kept in the bucket.' : 'Media is already kept on the local disk.');
        }

        return $this->migrator->whileIdle(function () use ($driver): string {
            if ($this->hasMedia()) {
                throw new StorageSwitchRefused('This site already has media, and switching would leave it behind. Move it with php artisan koma:media:migrate --to='
                    .($driver === MediaStorage::S3 ? 'bucket' : 'local').', which switches the site once every file is copied and checked.');
            }

            return $driver === MediaStorage::S3 ? $this->toBucket() : $this->toLocal();
        });
    }

    private function toBucket(): string
    {
        $config = (array) config('filesystems.media_bucket');
        if (($config['driver'] ?? null) !== MediaStorage::S3) {
            $status = new MediaStorageStatus(false, 'not_configured', invalid: (array) ($config['invalid'] ?? []));

            throw new StorageSwitchRefused('Save complete bucket settings first. '.$status->problem());
        }

        [$status, $prefix] = $this->storage->inspect($config);
        if (! $status->ready) {
            throw new StorageSwitchRefused('The saved bucket failed its check: '.$status->problem().' Nothing was switched.');
        }
        if ($prefix === 'other_site' || $prefix === 'foreign') {
            throw new StorageSwitchRefused(MediaStorage::problemText($prefix === 'other_site' ? 'marker_mismatch' : 'foreign_objects').' Nothing was switched.');
        }

        if ($prefix === 'empty') {
            $connect = $this->storage->connectConfig(array_merge($config, ['throw' => true]));
            if ($connect instanceof MediaStorageStatus) {
                throw new StorageSwitchRefused($connect->problem().' Nothing was switched.');
            }

            try {
                $code = $this->marker->claim(Storage::build($connect)->getDriver());
            } catch (Throwable $exception) {
                Log::warning('Media storage switch could not mark the bucket prefix.', MediaStorage::failureContext($exception));

                throw new StorageSwitchRefused('The bucket prefix could not be marked as this site\'s. Test the connection, then try again. Nothing was switched.');
            }
            if ($code !== null) {
                throw new StorageSwitchRefused(MediaStorage::problemText($code).' Nothing was switched.');
            }
        }

        $this->settings->set(MediaStorage::DISK_SETTING, MediaStorage::S3);

        return $this->finish(MediaStorage::S3, 'Media is now kept in '.MediaStorage::summarize(MediaStorage::describeBucket($config)).'.');
    }

    private function toLocal(): string
    {
        $config = (array) config('filesystems.disks.media');

        // The bucket must hold nothing but KomaEngine's own files. One that
        // cannot be read is left: the database names no media in it.
        if (($config['driver'] ?? null) === MediaStorage::S3
            && ! (($connect = $this->storage->connectConfig(array_merge($config, ['throw' => true]))) instanceof MediaStorageStatus)) {
            try {
                foreach (Storage::build($connect)->getDriver()->listContents('', true) as $item) {
                    if ($item->isFile() && ! str_starts_with($item->path(), '.koma/')) {
                        throw new StorageSwitchRefused('The bucket still holds media files. Move them with php artisan koma:media:migrate --to=local, which switches the site once every file is copied and checked.');
                    }
                }
            } catch (StorageSwitchRefused $refused) {
                throw $refused;
            } catch (Throwable $exception) {
                Log::warning('Media storage switch could not list the bucket.', MediaStorage::failureContext($exception));
            }
        }

        $this->settings->set(MediaStorage::DISK_SETTING, MediaStorage::LOCAL);

        return $this->finish(MediaStorage::LOCAL, 'Media is now kept on the local disk (storage/app/media).');
    }

    private function finish(string $driver, string $message): string
    {
        app(SettingsConfigBridge::class)->apply();
        $this->storage->forgetCheck();

        // Workers resolved the old disk when they started.
        Artisan::call('queue:restart');
        Log::info('Media storage switched in Settings.', ['to' => $driver]);

        return $message.' Queue workers were asked to restart so they use it too.';
    }
}
