<?php

namespace Tests\Support;

use Illuminate\Filesystem\FilesystemAdapter;
use LogicException;

/**
 * A local-backed disk with no local path, as a bucket has none: tests use it
 * to prove that code reads and writes media without calling path().
 */
class PathlessDisk extends FilesystemAdapter
{
    public function path($path)
    {
        throw new LogicException("This disk has no local path for [{$path}].");
    }
}
