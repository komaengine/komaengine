<?php

namespace Tests\Support;

use Illuminate\Filesystem\FilesystemAdapter;

/**
 * Wraps a disk and counts the storage calls a test cares about, so it can
 * prove how many requests a page costs once the disk is a bucket.
 */
class CountingDisk extends FilesystemAdapter
{
    /** @var array<string, int> */
    public array $calls = [];

    public static function wrap(FilesystemAdapter $disk): self
    {
        return new self($disk->getDriver(), $disk->getAdapter(), $disk->getConfig());
    }

    public function count(string $method): int
    {
        return $this->calls[$method] ?? 0;
    }

    public function exists($path)
    {
        $this->record(__FUNCTION__);

        return parent::exists($path);
    }

    public function fileExists($path)
    {
        $this->record(__FUNCTION__);

        return parent::fileExists($path);
    }

    public function missing($path)
    {
        $this->record(__FUNCTION__);

        return parent::missing($path);
    }

    public function size($path)
    {
        $this->record(__FUNCTION__);

        return parent::size($path);
    }

    public function lastModified($path)
    {
        $this->record(__FUNCTION__);

        return parent::lastModified($path);
    }

    public function readStream($path)
    {
        $this->record(__FUNCTION__);

        return parent::readStream($path);
    }

    public function get($path)
    {
        $this->record(__FUNCTION__);

        return parent::get($path);
    }

    public function path($path)
    {
        $this->record(__FUNCTION__);

        return parent::path($path);
    }

    public function files($directory = null, $recursive = false)
    {
        $this->record(__FUNCTION__);

        return parent::files($directory, $recursive);
    }

    private function record(string $method): void
    {
        $this->calls[$method] = $this->count($method) + 1;
    }
}
