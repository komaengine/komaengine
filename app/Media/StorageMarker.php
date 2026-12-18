<?php

namespace App\Media;

use App\Engine\Settings\Settings;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;

/**
 * Ties a bucket prefix to one copy of the site (O13). The prefix holds
 * .koma/site.json with a random binding id, and the settings table holds the
 * same id, so a restored or staging copy pointed at the live prefix fails
 * koma:doctor instead of writing over, or deleting, the live site's media.
 * The marker holds no secret.
 */
final class StorageMarker
{
    public const PATH = '.koma/site.json';

    public const SETTING = 'media_storage_binding';

    public const FORMAT = 'koma-media-storage-v1';

    public function __construct(private readonly Settings $settings) {}

    /**
     * The prefix's marker, or null when it has none. A marker that is not
     * KomaEngine's JSON reads as an empty array, which matches no site.
     *
     * @return array<string, mixed>|null
     */
    public function read(FilesystemOperator $disk): ?array
    {
        try {
            $json = $disk->read(self::PATH);
        } catch (UnableToReadFile $exception) {
            $aws = MediaStorage::awsCause($exception);
            $code = $aws?->getAwsErrorCode();

            if ($aws !== null && ($code === 'NoSuchKey' || ($code === null && $aws->getStatusCode() === 404))) {
                return null;
            }

            throw $exception;
        }

        $marker = json_decode($json, true);

        return is_array($marker) && ($marker['format'] ?? null) === self::FORMAT ? $marker : [];
    }

    /**
     * Null when the marker names this site, otherwise the failure code. A
     * site whose database has no binding yet (a new install, or settings not
     * migrated) does not own a prefix that already has a marker. $binding,
     * when given, is the one to compare instead of the stored one.
     *
     * @param  array<string, mixed>  $marker
     */
    public function verify(array $marker, ?string $binding = null): ?string
    {
        $theirs = $marker['binding'] ?? null;
        $ours = $binding ?? $this->settings->get(self::SETTING);

        return is_string($theirs) && is_string($ours) && $ours !== '' && hash_equals($ours, $theirs)
            ? null : 'marker_mismatch';
    }

    /**
     * Claims a prefix that has no marker: only when it holds nothing but
     * KomaEngine's own .koma/ files. The binding id is stored before the
     * marker is written, so an interrupted claim is finished by the next
     * check instead of leaving a marker no site owns. Before the settings
     * table exists there is nothing to bind to yet, so the claim waits.
     */
    public function claim(FilesystemOperator $disk): ?string
    {
        foreach ($disk->listContents('', true) as $item) {
            if ($item->isFile() && ! str_starts_with($item->path(), '.koma/')) {
                return 'foreign_objects';
            }
        }

        if (! $this->settings->available()) {
            return null;
        }

        $binding = $this->settings->add(self::SETTING, self::newBinding());

        self::write($disk, $binding);

        return null;
    }

    /** A random binding id. */
    public static function newBinding(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Writes the marker for a binding. A restore into a bucket uses this for
     * the restored copy's own id, which goes into the restored database, not
     * this site's.
     */
    public static function write(FilesystemOperator $disk, string $binding): void
    {
        $disk->write(self::PATH, json_encode([
            'format' => self::FORMAT,
            'binding' => $binding,
            'created_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }
}
