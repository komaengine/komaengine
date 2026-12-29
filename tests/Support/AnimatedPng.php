<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

/** A PNG with an animation control chunk, as an animated one has. */
final class AnimatedPng
{
    public static function bytes(int $width = 80, int $height = 120): string
    {
        $png = UploadedFile::fake()->image('still.png', $width, $height)->getContent();

        // After the signature (8 bytes) and IHDR (25).
        return substr($png, 0, 33).self::chunk('acTL', pack('NN', 2, 0)).substr($png, 33);
    }

    public static function chunk(string $name, string $data): string
    {
        return pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data));
    }
}
