<?php

namespace App\Media;

use App\Models\Page;
use Aws\Exception\AwsException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

/**
 * Which of a chapter's pages have their image on the media disk. The reader
 * marks the others "unavailable". One listing per page folder (normally one
 * per chapter) replaces a check per page, which on a bucket is a request
 * each. If the listing fails (Flysystem wraps local errors; a bucket's SDK
 * errors arrive as they are), every page counts as present and its own image
 * request answers instead. The failure is logged with a fixed message, since
 * an SDK message names the bucket's endpoint.
 */
final class PageAvailability
{
    /**
     * @param  array<string, true>|null  $present
     */
    private function __construct(private readonly ?array $present) {}

    /**
     * @param  iterable<Page>  $pages
     */
    public static function of(iterable $pages, ?Filesystem $disk = null): self
    {
        $disk ??= Storage::disk('media');
        $directories = [];

        foreach ($pages as $page) {
            $directory = dirname((string) $page->image_path);
            $directories[$directory === '.' ? '' : $directory] = true;
        }

        $present = [];
        $directory = '';

        try {
            foreach (array_keys($directories) as $directory) {
                foreach ($disk->files($directory) as $path) {
                    $present[$path] = true;
                }
            }
        } catch (FilesystemException|AwsException $exception) {
            Log::warning('Media storage could not list a page folder, so every page counts as present.', [
                'directory' => $directory,
            ] + MediaStorage::failureContext($exception));

            return new self(null);
        }

        return new self($present);
    }

    public function has(Page $page): bool
    {
        return $this->present === null || isset($this->present[$page->image_path]);
    }
}
