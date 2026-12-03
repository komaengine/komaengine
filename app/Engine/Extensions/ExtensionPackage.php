<?php

namespace App\Engine\Extensions;

/** A plugin or theme package unpacked in staging and checked, ready to move into place. */
final class ExtensionPackage
{
    /**
     * @param  'plugin'|'theme'  $type
     * @param  'directory'|'upload'  $source
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        public readonly string $type,
        public readonly string $slug,
        public readonly string $version,
        public readonly string $path,
        public readonly array $manifest,
        public readonly string $sha256,
        public readonly string $source,
        public readonly bool $verified,
    ) {}
}
