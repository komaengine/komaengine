<?php

namespace Tests\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Str;

/**
 * Wraps a disk so that writes under one prefix fail the way a full disk or a
 * refused bucket write does (`put` returns false), on any driver.
 */
class FailingWritesDisk extends FilesystemAdapter
{
    /** @var string|list<string> */
    private string|array $failingPrefix = '';

    /** @param  string|list<string>  $prefix */
    public static function wrap(FilesystemAdapter $disk, string|array $prefix): self
    {
        $failing = new self($disk->getDriver(), $disk->getAdapter(), $disk->getConfig());
        $failing->failingPrefix = $prefix;

        return $failing;
    }

    public function put($path, $contents, $options = [])
    {
        return $this->fails($path) ? false : parent::put($path, $contents, $options);
    }

    public function writeStream($path, $resource, array $options = [])
    {
        return $this->fails($path) ? false : parent::writeStream($path, $resource, $options);
    }

    private function fails(string $path): bool
    {
        return Str::startsWith(ltrim($path, '/'), $this->failingPrefix);
    }
}
