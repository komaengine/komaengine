<?php

namespace App\Engine\Updates;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Deletes what one-click updates keep for rolling back once it is old enough
 * (D8, O5): the `<app>.previous-<version>` and `<app>.failed-<version>`
 * folders beside the site, and the database copy and download in each
 * storage/app/updates/<id>/ folder. Each is kept 14 days, or until the next
 * successful update after it, whichever is later, so the newest previous
 * version always stays. Each update's state.json record is kept. Nothing is
 * deleted while an update is under way.
 */
class UpdateRetention
{
    public const DAYS = 14;

    private ?string $root = null;

    public function __construct(private UpdateState $state) {}

    /** Work on another application folder than base_path(); for tests. */
    public function useRoot(string $root): static
    {
        $this->root = rtrim($root, '/');

        return $this;
    }

    /**
     * Delete what is past its keeping time.
     *
     * @return list<string> the folders and files deleted
     */
    public function prune(): array
    {
        $successAt = $this->lastSuccessfulUpdate();

        if ($successAt === null || is_file($this->state->path()) || ! $this->state->lock()) {
            return [];
        }

        try {
            // Checked again under the lock, which a starting update takes.
            if (is_file($this->state->path())) {
                return [];
            }

            $cutoff = time() - self::DAYS * 86400;
            $due = fn (int $madeAt): bool => $madeAt < $cutoff && $madeAt < $successAt;
            $deleted = [];

            foreach ($this->trees() as $tree) {
                if ($due((int) filemtime($tree)) && File::deleteDirectory($tree)) {
                    $deleted[] = $tree;
                }
            }

            foreach (glob(dirname($this->state->path()).'/*', GLOB_ONLYDIR) ?: [] as $folder) {
                if (is_link($folder) || ! UpdateState::validId(basename($folder))) {
                    continue;
                }

                $files = array_values(array_filter(scandir($folder) ?: [], fn (string $name) => ! in_array($name, ['.', '..', 'state.json'], true)));
                $madeAt = max(array_map(fn (string $name) => (int) lstat($folder.'/'.$name)['mtime'], $files) ?: [PHP_INT_MAX]);

                if ($files === [] || ! $due($madeAt)) {
                    continue;
                }

                foreach ($files as $name) {
                    $path = $folder.'/'.$name;

                    if ((is_dir($path) && ! is_link($path)) ? File::deleteDirectory($path) : @unlink($path)) {
                        $deleted[] = $path;
                    }
                }
            }

            foreach ($deleted as $path) {
                Log::info("Deleted {$path}: kept for rolling back an update, it is past its ".self::DAYS.' days and a later update succeeded.');
            }

            return $deleted;
        } finally {
            $this->state->unlock();
        }
    }

    /**
     * The previous and failed version folders beside the site that may be
     * deleted, leaving out the newest previous version and any folder that
     * holds a storage/ with updates in it.
     *
     * @return list<string>
     */
    private function trees(): array
    {
        $root = $this->root ?? base_path();
        $parent = dirname($root);
        $name = basename($root);
        $version = '\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?';
        $previous = [];
        $failed = [];

        foreach (scandir($parent) ?: [] as $entry) {
            $path = $parent.'/'.$entry;

            if (is_link($path) || ! is_dir($path) || is_dir($path.'/storage/app/updates')) {
                continue;
            }

            if (preg_match('/\A'.preg_quote($name.CoreUpdater::PREVIOUS, '/').'('.$version.')\z/D', $entry, $match) === 1) {
                $previous[$match[1]] = $path;
            } elseif (preg_match('/\A'.preg_quote($name.CoreUpdater::FAILED, '/').$version.'(?:-\d{8}-\d{6})?\z/D', $entry) === 1) {
                $failed[] = $path;
            }
        }

        uksort($previous, 'version_compare');
        array_pop($previous);

        return [...array_values($previous), ...$failed];
    }

    /** When the latest update that finished was requested (a Unix time), or null if none did. */
    private function lastSuccessfulUpdate(): ?int
    {
        $directory = dirname($this->state->path());
        $records = [$this->state->lastPath(), ...(glob($directory.'/*/state.json') ?: [])];
        $latest = null;

        foreach ($records as $record) {
            $state = is_file($record) && ! is_link($record) ? json_decode((string) file_get_contents($record), true) : null;
            $at = is_array($state) && ($state['phase'] ?? null) === 'done' && is_string($state['requested_at'] ?? null)
                ? strtotime($state['requested_at']) : false;

            if ($at !== false) {
                $latest = max($latest ?? $at, $at);
            }
        }

        return $latest;
    }
}
