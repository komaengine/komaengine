<?php

namespace App\Media\Watermark;

use App\Models\Page;
use Closure;
use Generator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use League\Flysystem\StorageAttributes;

/**
 * Deletes marked copies that no page shows, as a worker leaves when it is killed
 * between writing one and saving the page. Only files that PageMarker named are
 * looked at, so an original is never in question.
 */
final class StrayCopies
{
    /** What PageMarker adds to the original's name. */
    private const NAME = '/\A(.+)-[a-z0-9]{12}\.webp\z/';

    private const ORIGINALS = ['webp', 'png', 'jpg', 'jpeg', 'gif', 'avif'];

    /** Seconds after which a copy whose page never came is not an upload or import under way. */
    private const ABANDONED_AFTER = 86400;

    /** @param  Closure(): void  $beat  called now and then, to show that work goes on */
    public function delete(Closure $beat): int
    {
        $deleted = 0;

        foreach (LazyCollection::make(fn () => $this->copies())->chunk(500) as $files) {
            $beat();
            $shown = Page::query()->whereIn('image_path', $files->keys()->all())->pluck('image_path')->flip();

            foreach ($files->all() as $path => $modified) {
                if (! $shown->has($path) && $this->isStray($path, $modified) && $this->disk()->delete($path)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    /** @return Generator<string, int> path => when it was written */
    private function copies(): Generator
    {
        $disk = $this->disk();

        if (! $disk instanceof FilesystemAdapter) {
            return;
        }

        /** @var StorageAttributes $file */
        foreach ($disk->getDriver()->listContents('', true) as $file) {
            if ($file->isFile() && basename(dirname($file->path())) === PageMarker::FOLDER
                && preg_match(self::NAME, basename($file->path())) === 1) {
                yield $file->path() => (int) $file->lastModified();
            }
        }
    }

    /**
     * Asks for the original's page, and in one query: an upload may have saved
     * its pages since the first look, and then this copy is the one they show.
     */
    private function isStray(string $path, int $modified): bool
    {
        preg_match(self::NAME, basename($path), $name);
        $folder = dirname($path, 2);
        $originals = array_map(
            fn (string $extension): string => ($folder === '.' ? '' : $folder.'/').$name[1].'.'.$extension,
            self::ORIGINALS,
        );
        $pages = Page::query()->whereIn('clean_path', $originals)->orWhereIn('image_path', $originals)->pluck('image_path');

        return $pages->isEmpty() ? $modified < time() - self::ABANDONED_AFTER : ! $pages->contains($path);
    }

    private function disk(): Filesystem
    {
        return Storage::disk('media');
    }
}
