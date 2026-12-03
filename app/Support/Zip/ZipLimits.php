<?php

namespace App\Support\Zip;

/**
 * How much one ZIP may hold before {@see SafeZipExtractor} refuses it.
 * The presets read `config('koma.packages.*')`.
 */
final class ZipLimits
{
    public function __construct(
        public readonly int $maxEntries,
        public readonly int $maxExpandedBytes,
        public readonly int $maxEntryBytes,
        public readonly int $maxCompressionRatio,
    ) {}

    /** A plugin or theme package. */
    public static function extension(): self
    {
        return self::fromConfig('extension', 2000, 50 * 1024 * 1024, 20 * 1024 * 1024);
    }

    /** The core update package (the release ZIP). */
    public static function corePackage(): self
    {
        return self::fromConfig('core', 30000, 200 * 1024 * 1024, 50 * 1024 * 1024);
    }

    private static function fromConfig(string $preset, int $entries, int $expanded, int $entry): self
    {
        $value = fn (string $key, int $default): int => max(1, (int) config("koma.packages.{$preset}.{$key}", $default));

        return new self(
            $value('max_entries', $entries),
            $value('max_expanded_bytes', $expanded),
            $value('max_entry_bytes', $entry),
            $value('max_compression_ratio', 200),
        );
    }
}
