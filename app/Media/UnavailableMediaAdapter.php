<?php

namespace App\Media;

use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use RuntimeException;

/**
 * The media disk when its settings cannot be used: MEDIA_DISK_DRIVER names
 * no supported driver, or the bucket settings are incomplete. Every call
 * fails, so nothing is written anywhere else, no storage client is built,
 * and the app still boots for koma:doctor and Health to name the variable.
 */
final class UnavailableMediaAdapter implements FilesystemAdapter
{
    public const REASON = 'media storage is not configured; run php artisan koma:doctor';

    public function fileExists(string $path): bool
    {
        throw UnableToCheckFileExistence::forLocation($path, self::cause());
    }

    public function directoryExists(string $path): bool
    {
        throw UnableToCheckDirectoryExistence::forLocation($path, self::cause());
    }

    public function write(string $path, string $contents, Config $config): void
    {
        throw UnableToWriteFile::atLocation($path, self::REASON);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        throw UnableToWriteFile::atLocation($path, self::REASON);
    }

    public function read(string $path): string
    {
        throw UnableToReadFile::fromLocation($path, self::REASON);
    }

    public function readStream(string $path)
    {
        throw UnableToReadFile::fromLocation($path, self::REASON);
    }

    public function delete(string $path): void
    {
        throw UnableToDeleteFile::atLocation($path, self::REASON);
    }

    public function deleteDirectory(string $path): void
    {
        throw UnableToDeleteDirectory::atLocation($path, self::REASON);
    }

    public function createDirectory(string $path, Config $config): void
    {
        throw UnableToCreateDirectory::atLocation($path, self::REASON);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, self::REASON);
    }

    public function visibility(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::visibility($path, self::REASON);
    }

    public function mimeType(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::mimeType($path, self::REASON);
    }

    public function lastModified(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::lastModified($path, self::REASON);
    }

    public function fileSize(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::fileSize($path, self::REASON);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        throw UnableToListContents::atLocation($path, $deep, self::cause());
    }

    public function move(string $source, string $destination, Config $config): void
    {
        throw UnableToMoveFile::because(self::REASON, $source, $destination);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        throw UnableToCopyFile::because(self::REASON, $source, $destination);
    }

    private static function cause(): RuntimeException
    {
        return new RuntimeException(self::REASON);
    }
}
