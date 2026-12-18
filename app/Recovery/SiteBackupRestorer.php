<?php

namespace App\Recovery;

use App\Engine\Plugins\PluginManager;
use App\Engine\Themes\ThemeManager;
use App\Media\MediaStorage;
use App\Media\StorageMarker;
use FilesystemIterator;
use Illuminate\Support\Facades\Log;
use League\Flysystem\FilesystemOperator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

class SiteBackupRestorer
{
    private readonly MySqlSiteBackupRestorer $mySqlRestorer;

    /** @var array{plugins: list<string>, themes: list<string>}|null */
    private ?array $bundled = null;

    public function __construct(
        private readonly SiteBackupVerifier $verifier,
        ?MySqlSiteBackupRestorer $mySqlRestorer = null,
    ) {
        $this->mySqlRestorer = $mySqlRestorer ?? new MySqlSiteBackupRestorer;
    }

    /**
     * Verify a backup and describe the exact isolated target writes.
     * This method never creates or changes the target path.
     */
    public function inspect(
        string $backupPath,
        string $targetRoot,
        ?string $databaseCredentials = null,
        ?string $databaseTarget = null,
        ?string $mediaTarget = null,
        ?string $mediaCredentials = null,
    ): SiteBackupRestorePlan {
        $backup = $this->verifier->verify($backupPath);
        $target = $this->validateTarget($targetRoot, $backup->path);
        $this->assertNoInterruptedStaging($target);
        $database = $this->databaseTarget($backup, $databaseCredentials, $databaseTarget);
        $bucket = $this->bucketTarget($backup, $mediaTarget, $mediaCredentials);

        return new SiteBackupRestorePlan($backup, $target, $this->plannedActions($backup, $database, $bucket), $database, $bucket);
    }

    /**
     * Restore a previously inspected backup into a new isolated target.
     * The caller is responsible for the command-level explicit --force guard.
     */
    public function restore(
        string $backupPath,
        string $targetRoot,
        bool $force = false,
        ?string $databaseCredentials = null,
        ?string $databaseTarget = null,
        ?string $mediaTarget = null,
        ?string $mediaCredentials = null,
    ): SiteBackupRestorePlan {
        if (! $force) {
            throw new SiteBackupException('Site restore requires explicit force confirmation.');
        }

        $plan = $this->inspect($backupPath, $targetRoot, $databaseCredentials, $databaseTarget, $mediaTarget, $mediaCredentials);
        $stage = $this->stagePath($plan->targetRoot);
        // Null until the logical import starts writing to the target database.
        $databaseState = null;
        $database = null;
        // Null until the first media upload to a bucket target.
        $bucket = null;
        $mediaState = null;
        $uploaded = 0;

        try {
            // Re-verify immediately before the first write so an inspect result
            // cannot authorize a changed backup later in the same command.
            $backup = $this->verifier->verify($plan->backup->path);
            $database = $this->databaseTarget($backup, $databaseCredentials, $databaseTarget);
            $bucket = $this->bucketTarget($backup, $mediaTarget, $mediaCredentials);

            if (! mkdir($stage, 0700)) {
                throw new SiteBackupException('Restore staging directory could not be created.');
            }

            foreach ($backup->manifest['files'] as $file) {
                if (! is_array($file)) {
                    throw new SiteBackupException('Backup file inventory is invalid for restore.');
                }
                if ($database !== null && ($file['role'] ?? null) === 'database') {
                    continue;
                }
                // A bucket target gets media straight from the verified backup.
                if ($bucket !== null && ($file['role'] ?? null) === 'public_media') {
                    continue;
                }

                $source = $backup->path.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, (string) ($file['path'] ?? ''));
                $destination = $stage.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $this->targetPathFor($file));
                $this->copyVerifiedFile($source, $destination, $file);

                $installed = $this->installedTargetFor($file);
                if ($installed !== null) {
                    $this->copyVerifiedFile($source, $stage.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $installed), $file);
                }
            }

            // Empty durable directories are meaningful even though they contain
            // no inventory records. Cache and view directories are deliberately
            // new disposable state, not captured application state.
            $this->ensureDirectory($stage.'/storage/app/media');
            $this->ensureDirectory($stage.'/storage/app/private');
            // Manga media no longer lives under the public disk, so a backup
            // may hold nothing for it. The public link must still resolve.
            $this->ensureDirectory($stage.'/storage/app/public');
            $this->ensureDirectory($stage.'/storage/app/extensions/plugins');
            $this->ensureDirectory($stage.'/storage/app/extensions/themes');
            $this->ensureDirectory($stage.'/storage/framework/cache');
            $this->ensureDirectory($stage.'/storage/framework/views');
            $this->createStorageLink($stage);

            // The restored copy's media binding (O13) names the bucket target's
            // new marker, or nothing for local media, so the copy can never
            // pass the marker check against the source site's bucket. Its
            // media_disk names where its media is now, and the source's
            // Settings bucket values and secret are removed, so a copy never
            // starts on the source's bucket (bindSqliteDatabase()).
            $settings = $this->settingsTable();
            $binding = null;
            if ($bucket !== null) {
                // Everything that can refuse is asked before the bucket is written.
                if ($database === null && ! $this->sqliteHasTable($stage, $settings)) {
                    throw new SiteBackupException("The backup's database has no {$settings} table, so a bucket target could not be bound to it. Nothing was written.");
                }
                if ($database !== null) {
                    $this->mySqlRestorer->preflight($database);
                }

                $binding = StorageMarker::newBinding();
                $disk = $this->mediaBucket($bucket);
                $mediaState = 'uploading';
                $this->uploadMedia($backup, $disk, $uploaded);
                if ($database === null) {
                    $this->bindSqliteDatabase($stage, $settings, $binding);
                }
                $this->writeMarker($disk, $binding);
                $mediaState = 'uploaded';
            } elseif ($database === null) {
                $this->bindSqliteDatabase($stage, $settings, null);
            }

            $this->beforePublish($stage);

            // Re-check the exact target immediately before the atomic publish.
            // A concurrent creator therefore cannot be overwritten.
            if ($this->validateTarget($plan->targetRoot, $backup->path) !== $plan->targetRoot) {
                throw new SiteBackupException('Restore target changed before publication.');
            }
            if ($database !== null) {
                $this->mySqlRestorer->preflight($database);
                $databaseState = 'loading';
                $this->mySqlRestorer->restore($database);
                $databaseState = 'loaded';
                $this->afterDatabaseLoad($stage);
                $this->mySqlRestorer->bindMedia($database, $settings, $binding);
            }
            if (! rename($stage, $plan->targetRoot)) {
                throw new SiteBackupException('Restore staging directory could not be published atomically.');
            }

            return new SiteBackupRestorePlan($backup, $plan->targetRoot, $plan->actions, $database, $bucket);
        } catch (Throwable $exception) {
            // Neither a bucket upload nor a logical import can be undone from
            // here. Say exactly what was written instead of inviting a retry
            // against it.
            $bucketWritten = $bucket !== null && $mediaState !== null
                ? ' The bucket target ('.$bucket->summary().') was written to as well: do not reuse that prefix either; use a new, empty prefix.'
                : '';
            if ($database !== null && $databaseState === 'loading') {
                throw new SiteBackupException(
                    "Logical database restore failed after it began writing to database [{$database->database}]. "
                    .'Nothing was published and the backup is unchanged. That database may be partly populated: '
                    .'do not reuse it. Provision a new empty database and run the restore again.'.$bucketWritten,
                );
            }
            if ($database !== null && $databaseState === 'loaded') {
                throw new SiteBackupException(
                    "The logical database was restored into [{$database->database}], but the site files were not "
                    .'published, so no restored site exists. The backup is unchanged. That database has no matching '
                    .'files: do not reuse it. Provision a new empty database and run the restore again.'.$bucketWritten,
                );
            }
            if ($bucket !== null && $mediaState !== null) {
                $reason = $exception instanceof SiteBackupException ? ' '.$exception->getMessage() : '';
                $total = count(array_filter($plan->backup->manifest['files'], fn ($file) => is_array($file) && ($file['role'] ?? null) === 'public_media'));

                throw new SiteBackupException(
                    'Site restore stopped after it began writing media to the bucket target ('.$bucket->summary().').'
                    .$reason." {$uploaded} of {$total} media files were uploaded and checked. Nothing was published and "
                    .'the backup is unchanged. That prefix is partly written: do not reuse it. Use a new, empty prefix '
                    .'and run the restore again.',
                );
            }

            throw $exception instanceof SiteBackupException
                ? $exception
                : new SiteBackupException('Site restore failed before publication.');
        } finally {
            if (is_dir($stage) || is_link($stage)) {
                $this->deleteDirectory($stage);
            }
        }
    }

    /** Hook retained solely to make interrupted restore staging cleanup testable. */
    protected function beforePublish(string $stage): void {}

    /** Hook retained solely to make a failure between database load and publication testable. */
    protected function afterDatabaseLoad(string $stage): void {}

    /**
     * A restore that was killed outright cannot remove its own staging
     * directory. That directory is a private copy of backup content, and may
     * belong to a restore that is still running, so it is reported and never
     * removed or reused automatically.
     */
    private function assertNoInterruptedStaging(string $target): void
    {
        $prefix = '.'.basename($target).'.restore-staging-';

        foreach (scandir(dirname($target)) ?: [] as $name) {
            if (str_starts_with($name, $prefix)) {
                throw new SiteBackupException(
                    "A restore staging directory already exists beside this target: {$name}. "
                    .'Confirm no restore is running, then remove it. If that restore had started loading a '
                    .'database, provision a new empty database before running the restore again.',
                );
            }
        }
    }

    private function databaseTarget(
        SiteBackup $backup,
        ?string $databaseCredentials,
        ?string $databaseTarget,
    ): ?MySqlRestoreTarget {
        $driver = $backup->manifest['database']['driver'] ?? null;
        if ($driver === 'sqlite') {
            if ($databaseCredentials !== null || $databaseTarget !== null) {
                throw new SiteBackupException('SQLite restore does not accept logical database target options.');
            }

            return null;
        }
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new SiteBackupException('Site backup restore supports SQLite, MySQL, and MariaDB only.');
        }

        $artifact = $backup->manifest['database']['artifact']['path'] ?? null;
        if (! is_string($artifact)) {
            throw new SiteBackupException('Logical database artifact is invalid for restore.');
        }

        $target = $this->mySqlRestorer->target(
            $driver,
            $backup->path.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $artifact),
            $databaseCredentials,
            $databaseTarget,
        );
        $this->assertDatabaseTargetIsDistinct($target);

        return $target;
    }

    private function assertDatabaseTargetIsDistinct(MySqlRestoreTarget $target): void
    {
        $connection = config('database.connections.'.config('database.default'));
        if (! is_array($connection) || ! in_array($connection['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            return;
        }

        $sourceDatabase = $connection['database'] ?? null;
        $sourceSocket = $connection['unix_socket'] ?? null;
        if (is_string($sourceSocket) && $sourceSocket !== '') {
            $sourceEndpoint = 'socket:'.$sourceSocket;
        } else {
            $sourceHost = $connection['host'] ?? null;
            $sourcePort = $connection['port'] ?? '3306';
            if (! is_string($sourceHost) || $sourceHost === '' || ! is_scalar($sourcePort)) {
                throw new SiteBackupException('Active database endpoint could not be compared with the restore target.');
            }
            $sourceEndpoint = 'tcp:'.strtolower($sourceHost).':'.(int) $sourcePort;
        }

        if (is_string($sourceDatabase) && $sourceDatabase !== ''
            && $sourceEndpoint === $target->endpoint && $sourceDatabase === $target->database) {
            throw new SiteBackupException('Logical database restore target must differ from the active source database.');
        }
    }

    private function validateTarget(string $targetRoot, string $backupRoot): string
    {
        if (! str_starts_with($targetRoot, DIRECTORY_SEPARATOR) || str_contains($targetRoot, "\0")) {
            throw new SiteBackupException('Restore target root must be an absolute path.');
        }
        if (file_exists($targetRoot) || is_link($targetRoot)) {
            throw new SiteBackupException('Restore target root must not already exist.');
        }

        $parent = dirname($targetRoot);
        $name = basename($targetRoot);
        if ($name === '' || $name === '.' || $name === DIRECTORY_SEPARATOR
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D', $name) !== 1
            || ! is_dir($parent) || ! is_writable($parent)) {
            throw new SiteBackupException('Restore target parent must be an existing writable directory and target name must be safe.');
        }
        $this->assertNoSymlinks($parent, 'Restore target path');
        $parent = realpath($parent);
        if ($parent === false) {
            throw new SiteBackupException('Restore target parent could not be resolved.');
        }
        $target = $parent.DIRECTORY_SEPARATOR.$name;

        $unsafeRoots = [
            $backupRoot,
            base_path(),
            storage_path(),
            database_path(),
            public_path(),
            (string) config('filesystems.disks.media.root', storage_path('app/media')),
            (string) config('filesystems.disks.local.root', storage_path('app/private')),
            (string) config('installer.public_storage_link', public_path('storage')),
            (string) config('installer.public_storage_target', storage_path('app/public')),
        ];
        $database = config('database.connections.'.config('database.default').'.database');
        if (is_string($database) && str_starts_with($database, DIRECTORY_SEPARATOR)) {
            $unsafeRoots[] = $database;
        }

        foreach ($unsafeRoots as $unsafeRoot) {
            $root = $this->canonicalPath($unsafeRoot);
            if ($root !== null && $this->overlaps($target, $root)) {
                throw new SiteBackupException('Restore target must be isolated from the backup, application, and active configured paths.');
            }
        }

        return $target;
    }

    /**
     * @return list<array{action: string, source: string|null, target: string}>
     */
    private function plannedActions(SiteBackup $backup, ?MySqlRestoreTarget $databaseTarget, ?BucketMediaTarget $bucket = null): array
    {
        $actions = [];
        foreach ($backup->manifest['files'] as $file) {
            if (! is_array($file)) {
                throw new SiteBackupException('Backup file inventory is invalid for restore.');
            }
            if ($databaseTarget !== null && ($file['role'] ?? null) === 'database') {
                $actions[] = [
                    'action' => 'load',
                    'source' => (string) ($file['path'] ?? ''),
                    'target' => 'database service: '.$databaseTarget->database,
                ];
            } elseif ($bucket !== null && ($file['role'] ?? null) === 'public_media') {
                $actions[] = [
                    'action' => 'upload',
                    'source' => (string) ($file['path'] ?? ''),
                    'target' => 'media bucket: '.$this->mediaKeyFor($file),
                ];
            } else {
                $actions[] = [
                    'action' => 'copy',
                    'source' => (string) ($file['path'] ?? ''),
                    'target' => $this->targetPathFor($file),
                ];

                $installed = $this->installedTargetFor($file);
                if ($installed !== null) {
                    $actions[] = ['action' => 'copy', 'source' => (string) $file['path'], 'target' => $installed];
                }
            }
        }
        if ($bucket !== null) {
            $actions[] = ['action' => 'mark', 'source' => null, 'target' => 'media bucket: '.StorageMarker::PATH.' (a new binding)'];
            $actions[] = ['action' => 'bind', 'source' => null, 'target' => 'restored database: '.StorageMarker::SETTING
                .', '.MediaStorage::DISK_SETTING.' = s3, the source\'s bucket settings removed'];
        }
        $actions[] = ['action' => 'rebuild', 'source' => null, 'target' => 'storage/framework/cache'];
        $actions[] = ['action' => 'rebuild', 'source' => null, 'target' => 'storage/framework/views'];
        $actions[] = ['action' => 'link', 'source' => null, 'target' => 'public/storage -> ../storage/app/public'];

        return $actions;
    }

    /**
     * The bucket a restore puts media into, or null for the target root's
     * storage/app/media. A bucket target must be usable, must not be this
     * site's own media prefix, and must hold no object at all.
     */
    private function bucketTarget(SiteBackup $backup, ?string $mediaTarget, ?string $mediaCredentials): ?BucketMediaTarget
    {
        $mediaTarget ??= 'local';
        if ($mediaTarget === 'local') {
            if ($mediaCredentials !== null) {
                throw new SiteBackupException('--media-credentials is only used with --media-target=bucket.');
            }

            return null;
        }
        if ($mediaTarget !== 'bucket') {
            throw new SiteBackupException('The media target must be local or bucket.');
        }

        $bucket = BucketMediaTarget::fromCredentialsFile($mediaCredentials);
        if ($bucket->overlaps((array) config('filesystems.disks.media'))) {
            throw new SiteBackupException('The bucket media target is this site\'s own media bucket and prefix, or a folder that holds it or sits inside it. Restore into a new, empty prefix of its own.');
        }

        foreach ($backup->manifest['files'] as $file) {
            if (is_array($file) && ($file['role'] ?? null) === 'public_media') {
                $key = $this->mediaKeyFor($file);
                if (MediaKeys::isOwn($key) || ! MediaKeys::isSafe($key)) {
                    throw new SiteBackupException('The backup holds a media file that cannot become a bucket object: "'
                        .MediaKeys::printable($key).'". Restore it into a local media target instead.');
                }
            }
        }

        try {
            foreach ($this->mediaBucket($bucket)->listContents('', true) as $item) {
                if ($item->isFile()) {
                    throw new SiteBackupException('The bucket media target already holds files. A restore needs a new, empty prefix: set another MEDIA_S3_PREFIX in the media credentials file.');
                }
            }
        } catch (SiteBackupException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $code = $this->logBucketFailure('list', null, $exception);

            throw new SiteBackupException("The bucket media target could not be listed ({$code}). "
                .str_replace(':step', 'list', MediaStorage::PROBLEMS[$code] ?? MediaStorage::PROBLEMS['unexpected'])
                .' The values come from the media credentials file.');
        }

        return $bucket;
    }

    /** The bucket target's disk; a seam for tests that stand in for a provider. */
    protected function mediaBucket(BucketMediaTarget $bucket): FilesystemOperator
    {
        return $bucket->disk();
    }

    /**
     * Uploads every media file from the verified backup, then reads it back
     * and compares its size and SHA-256 with the manifest before the next.
     */
    private function uploadMedia(SiteBackup $backup, FilesystemOperator $disk, int &$uploaded): void
    {
        foreach ($backup->manifest['files'] as $file) {
            if (! is_array($file) || ($file['role'] ?? null) !== 'public_media') {
                continue;
            }

            $key = $this->mediaKeyFor($file);
            $source = $backup->path.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, (string) $file['path']);
            if (! is_file($source) || is_link($source)) {
                throw new SiteBackupException('Verified backup artifact is missing or unsafe during restore.');
            }
            $this->assertNoSymlinks($source, 'Backup artifact path');

            $step = 'write';
            try {
                $input = fopen($source, 'rb');
                if ($input === false) {
                    throw new SiteBackupException('Verified backup artifact could not be read during restore.');
                }
                try {
                    $disk->writeStream($key, $input);
                } finally {
                    if (is_resource($input)) {
                        fclose($input);
                    }
                }

                $step = 'read';
                [$bytes, $hash] = $this->hashStream($disk->readStream($key));
            } catch (SiteBackupException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                $code = $this->logBucketFailure($step, $key, $exception);

                throw new SiteBackupException('Media file "'.MediaKeys::printable($key).'" could not be '
                    .($step === 'write' ? 'uploaded to' : 'read back from')." the bucket target ({$code}).");
            }

            if ($bytes !== ($file['bytes'] ?? null) || ! is_string($file['sha256'] ?? null) || ! hash_equals($file['sha256'], $hash)) {
                throw new SiteBackupException('Media file "'.MediaKeys::printable($key).'" read back from the bucket target does not match the backup.');
            }

            $uploaded++;
        }
    }

    private function writeMarker(FilesystemOperator $disk, string $binding): void
    {
        try {
            StorageMarker::write($disk, $binding);
        } catch (Throwable $exception) {
            $code = $this->logBucketFailure('write', StorageMarker::PATH, $exception);

            throw new SiteBackupException("The marker could not be written to the bucket target ({$code}).");
        }
    }

    /**
     * @param  resource|mixed  $stream
     * @return array{0: int, 1: string}
     */
    private function hashStream(mixed $stream): array
    {
        if (! is_resource($stream)) {
            throw new SiteBackupException('The bucket target returned no data.');
        }

        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);
                if ($chunk === false || ($chunk === '' && (stream_get_meta_data($stream)['timed_out'] ?? false))) {
                    throw new SiteBackupException('The bucket target stopped answering while a media file was read back.');
                }
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
            }
        } finally {
            fclose($stream);
        }

        return [$bytes, hash_final($hash)];
    }

    /** Logs fixed fields of a bucket failure, never its message, and returns its code. */
    private function logBucketFailure(string $step, ?string $key, Throwable $exception): string
    {
        $code = MediaStorage::failureCode($exception, $step);
        Log::warning('A full-site restore could not use the bucket media target.', ['code' => $code, 'step' => $step, 'key' => $key]
            + MediaStorage::failureContext($exception));

        return $code;
    }

    /**
     * @param  array<string, mixed>  $file
     */
    private function mediaKeyFor(array $file): string
    {
        return $this->mapInventoryPath((string) ($file['path'] ?? ''), 'storage/public/media/', '');
    }

    /** The settings table under the running site's table prefix (DB_PREFIX). */
    private function settingsTable(): string
    {
        $prefix = config('database.connections.'.config('database.default').'.prefix', '');
        if (! is_string($prefix) || preg_match('/\A[A-Za-z0-9_]*\z/D', $prefix) !== 1) {
            throw new SiteBackupException('The database table prefix (DB_PREFIX) is invalid for restore.');
        }

        return $prefix.'settings';
    }

    private function sqliteHasTable(string $stage, string $table): bool
    {
        try {
            $database = new PDO('sqlite:'.$stage.'/database/database.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $query = $database->prepare("select count(*) from sqlite_master where type = 'table' and name = ?");
            $query->execute([$table]);

            return (int) $query->fetchColumn() > 0;
        } catch (Throwable) {
            throw new SiteBackupException('The restored SQLite database could not be read.');
        } finally {
            $query = $database = null;
        }
    }

    /**
     * Points the restored SQLite database's media settings at the restored
     * media. A bucket target: the new binding, media_disk s3, and none of
     * the source's bucket values, so the copy fails its check until its own
     * bucket is set (in Settings or the environment). Local media ($binding
     * null): no binding, no bucket values, and media_disk local. A database
     * that needs no change is left byte for byte as it was.
     */
    private function bindSqliteDatabase(string $stage, string $table, ?string $binding): void
    {
        if (! $this->sqliteHasTable($stage, $table)) {
            return;
        }

        $quoted = '"'.$table.'"';
        $remove = $binding === null ? [StorageMarker::SETTING, ...MediaStorage::bucketSettingKeys()] : MediaStorage::bucketSettingKeys();
        $marks = implode(', ', array_fill(0, count($remove), '?'));
        try {
            $database = new PDO('sqlite:'.$stage.'/database/database.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $now = now()->format('Y-m-d H:i:s');
            $query = $database->prepare("select count(*) from {$quoted} where \"key\" in ({$marks})");
            $query->execute($remove);
            if ((int) $query->fetchColumn() > 0) {
                $database->prepare("delete from {$quoted} where \"key\" in ({$marks})")->execute($remove);
            }

            if ($binding === null) {
                $local = [MediaStorage::DISK_SETTING, json_encode(MediaStorage::LOCAL)];
                $query = $database->prepare("select count(*) from {$quoted} where \"key\" = ? and \"value\" <> ?");
                $query->execute($local);
                if ((int) $query->fetchColumn() > 0) {
                    $database->prepare("update {$quoted} set \"value\" = ?, \"updated_at\" = ? where \"key\" = ? and \"value\" <> ?")
                        ->execute([$local[1], $now, ...$local]);
                }
            } else {
                $upsert = $database->prepare("insert into {$quoted} (\"key\", \"value\", \"created_at\", \"updated_at\") values (?, ?, ?, ?) "
                    .'on conflict ("key") do update set "value" = excluded."value", "updated_at" = excluded."updated_at"');
                $upsert->execute([StorageMarker::SETTING, json_encode($binding, JSON_THROW_ON_ERROR), $now, $now]);
                $upsert->execute([MediaStorage::DISK_SETTING, json_encode(MediaStorage::S3), $now, $now]);
            }
        } catch (Throwable) {
            throw new SiteBackupException('The restored SQLite database\'s media binding could not be updated.');
        } finally {
            $query = $upsert = $database = null;
        }
    }

    /**
     * @param  array<string, mixed>  $file
     */
    private function targetPathFor(array $file): string
    {
        $role = $file['role'] ?? null;
        $path = $file['path'] ?? null;
        if (! is_string($role) || ! is_string($path)) {
            throw new SiteBackupException('Backup file inventory is invalid for restore.');
        }

        return match ($role) {
            'database' => $path === 'database/database.sqlite'
                ? 'database/database.sqlite'
                : throw new SiteBackupException('SQLite backup database artifact is invalid for restore.'),
            // Keep the v1 archive path/role stable while restoring it into the
            // protected application-controlled media root.
            'public_media' => $this->mapInventoryPath($path, 'storage/public/media/', 'storage/app/media/'),
            'private_input' => $this->mapInventoryPath($path, 'storage/private/', 'storage/app/private/'),
            'release' => $this->mapInventoryPath($path, 'release/', 'release/'),
            'secret_bundle' => $this->mapInventoryPath($path, 'secrets/', 'secrets/'),
            default => throw new SiteBackupException('Backup file role is invalid for restore.'),
        };
    }

    /**
     * Where an extension file also goes when the restoring release does not
     * bundle that extension: the installed-extensions root, so the site loads
     * it from storage as it did before. Bundled extensions come back with the
     * release, so their files stay only in the release/ reference copy.
     *
     * @param  array<string, mixed>  $file
     */
    private function installedTargetFor(array $file): ?string
    {
        $path = $file['path'] ?? null;

        if (($file['role'] ?? null) !== 'release' || ! is_string($path)
            || preg_match('#\Arelease/extensions/(plugins|themes)/([a-z0-9][a-z0-9-]*)/(.+)\z#D', $path, $match) !== 1) {
            return null;
        }

        $this->bundled ??= [
            'plugins' => app(PluginManager::class)->bundledSlugs(),
            'themes' => app(ThemeManager::class)->bundledSlugs(),
        ];

        return in_array($match[2], $this->bundled[$match[1]], true)
            ? null
            : "storage/app/extensions/{$match[1]}/{$match[2]}/{$match[3]}";
    }

    private function mapInventoryPath(string $path, string $sourcePrefix, string $targetPrefix): string
    {
        if (! str_starts_with($path, $sourcePrefix) || strlen($path) === strlen($sourcePrefix)) {
            throw new SiteBackupException('Backup file path is invalid for restore.');
        }

        return $targetPrefix.substr($path, strlen($sourcePrefix));
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function copyVerifiedFile(string $source, string $destination, array $expected): void
    {
        $bytesExpected = $expected['bytes'] ?? null;
        $hashExpected = $expected['sha256'] ?? null;
        if (! is_int($bytesExpected) || ! is_string($hashExpected)
            || ! is_file($source) || is_link($source)) {
            throw new SiteBackupException('Verified backup artifact is missing or unsafe during restore.');
        }
        $this->assertNoSymlinks($source, 'Backup artifact path');
        $this->ensureDirectory(dirname($destination));

        $input = fopen($source, 'rb');
        $output = fopen($destination, 'xb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            throw new SiteBackupException('Verified backup artifact could not be copied safely.');
        }

        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (! feof($input)) {
                $chunk = fread($input, 1024 * 1024);
                if ($chunk === false) {
                    throw new SiteBackupException('Verified backup artifact could not be read during restore.');
                }
                if ($chunk === '') {
                    continue;
                }
                $this->writeAll($output, $chunk);
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
            }
        } finally {
            fclose($input);
            fclose($output);
        }

        if ($bytes !== $bytesExpected || ! hash_equals($hashExpected, hash_final($hash))) {
            throw new SiteBackupException('Backup artifact changed during restore staging.');
        }
    }

    private function createStorageLink(string $stage): void
    {
        $this->ensureDirectory($stage.'/public');
        $link = $stage.'/public/storage';
        if (! symlink('../storage/app/public', $link)
            || ! is_link($link)
            || readlink($link) !== '../storage/app/public'
            || realpath($link) !== realpath($stage.'/storage/app/public')) {
            throw new SiteBackupException('Restore staging storage link could not be created safely.');
        }
    }

    private function ensureDirectory(string $path): void
    {
        if (is_link($path) || (file_exists($path) && ! is_dir($path))) {
            throw new SiteBackupException('Restore staging path is unsafe.');
        }
        if (! is_dir($path) && ! mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new SiteBackupException('Restore staging directory could not be created.');
        }
    }

    private function stagePath(string $target): string
    {
        try {
            $suffix = bin2hex(random_bytes(10));
        } catch (Throwable) {
            throw new SiteBackupException('Secure restore staging name could not be generated.');
        }

        return dirname($target).DIRECTORY_SEPARATOR.'.'.basename($target).'.restore-staging-'.$suffix;
    }

    private function canonicalPath(string $path): ?string
    {
        if (! str_starts_with($path, DIRECTORY_SEPARATOR) || str_contains($path, "\0")) {
            return null;
        }
        if (file_exists($path) || is_link($path)) {
            $resolved = realpath($path);

            return $resolved === false ? null : $resolved;
        }

        return rtrim($path, DIRECTORY_SEPARATOR);
    }

    private function overlaps(string $left, string $right): bool
    {
        return $this->inside($left, $right) || $this->inside($right, $left);
    }

    private function inside(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }

    private function assertNoSymlinks(string $path, string $label): void
    {
        $segments = explode(DIRECTORY_SEPARATOR, trim($path, DIRECTORY_SEPARATOR));
        $cursor = DIRECTORY_SEPARATOR;
        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }
            $cursor .= ($cursor === DIRECTORY_SEPARATOR ? '' : DIRECTORY_SEPARATOR).$segment;
            if (is_link($cursor)) {
                throw new SiteBackupException("{$label} contains a symbolic link.");
            }
        }
    }

    /**
     * @param  resource  $stream
     */
    private function writeAll($stream, string $chunk): void
    {
        $length = strlen($chunk);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($stream, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new SiteBackupException('Verified backup artifact could not be written completely.');
            }
            $offset += $written;
        }
    }

    private function deleteDirectory(string $directory): void
    {
        if (is_link($directory)) {
            unlink($directory);

            return;
        }
        if (! is_dir($directory)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            if ($entry->isLink() || $entry->isFile()) {
                unlink($path);
            } else {
                rmdir($path);
            }
        }
        rmdir($directory);
    }
}
