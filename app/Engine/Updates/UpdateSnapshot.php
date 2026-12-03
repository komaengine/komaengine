<?php

namespace App\Engine\Updates;

use App\Recovery\MySqlSiteBackupDumper;
use App\Recovery\MySqlSiteBackupRestorer;
use App\Recovery\SiteBackupException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * The pre-update database snapshot (D7, D8): a copy of the whole database
 * in storage/app/updates/<id>/ that the updater restores if an update fails
 * after migrations start. It is not a backup; koma:site-backup:create is.
 *
 * SQLite is copied with VACUUM INTO. MySQL and MariaDB use mysqldump when
 * cron PHP can run it and the matching client to load it back, and the
 * built-in PdoLogicalDumper otherwise (O6). snapshot.json records the
 * method, the SHA-256 of each file, and each table's row count and checksum,
 * which the restore compares after loading.
 *
 * Only the updater calls this, and only while the state file says that
 * update is in progress.
 */
class UpdateSnapshot
{
    public const FORMAT = 'koma-update-snapshot-v1';

    public const MANIFEST = 'snapshot.json';

    public const SQLITE_FILE = 'database.sqlite';

    public const DUMP_FILE = 'database.sql';

    public const CREDENTIALS_FILE = '.database-client.cnf';

    public function __construct(
        private UpdateState $state,
        private PdoLogicalDumper $pdoDumper,
        private MySqlSiteBackupDumper $clientDumper,
        private MySqlSiteBackupRestorer $clientLoader,
    ) {}

    /** @return array<string, mixed> The snapshot.json it wrote. */
    public function create(string $id): array
    {
        if (! $this->state->inProgress($id)) {
            throw new UpdateSnapshotException('A database snapshot is taken only during an update, and update '.$id.' is not in progress.');
        }

        $directory = $this->state->directory($id);

        if (file_exists($directory.'/'.self::MANIFEST)) {
            throw new UpdateSnapshotException('Update '.$id.' already has a database snapshot.');
        }

        self::prepareDirectory($directory);

        foreach ([self::SQLITE_FILE, self::DUMP_FILE, self::SQLITE_FILE.'.partial', self::DUMP_FILE.'.partial', self::CREDENTIALS_FILE] as $leftover) {
            if (is_file($directory.'/'.$leftover) || is_link($directory.'/'.$leftover)) {
                unlink($directory.'/'.$leftover);
            }
        }

        $connection = DB::connection();
        $driver = $connection->getDriverName();

        try {
            $snapshot = match ($driver) {
                'sqlite' => $this->sqlite($connection, $directory),
                'mysql', 'mariadb' => $this->mysql($connection, $directory),
                default => throw new UpdateSnapshotException("Update snapshots support SQLite, MySQL and MariaDB, not {$driver}."),
            };
        } finally {
            DB::purge($connection->getName());
        }

        $file = $directory.'/'.$snapshot['file'];
        $manifest = [
            'format' => self::FORMAT,
            'id' => $id,
            'created_at' => now()->utc()->toIso8601ZuluString(),
            'driver' => $driver,
            'database' => $snapshot['database'],
            'method' => $snapshot['method'],
            'method_note' => $snapshot['note'] ?? null,
            'files' => [[
                'name' => $snapshot['file'],
                'bytes' => (int) filesize($file),
                'sha256' => (string) hash_file('sha256', $file),
            ]],
            'checksum' => TableChecksum::ALGORITHM,
            'tables' => $snapshot['tables'],
            'views' => $snapshot['views'],
            'triggers' => $snapshot['triggers'],
        ];

        self::writeJson($directory.'/'.self::MANIFEST, $manifest);

        return $manifest;
    }

    /**
     * The [client] option file the mysql tools read for the active
     * connection, mode 0600, in the shape koma:site-backup:create writes.
     */
    public static function writeClientCredentials(Connection $connection, string $path): void
    {
        $lines = ['[client]'];

        foreach (['user' => 'username', 'password' => 'password', 'host' => 'host', 'port' => 'port', 'socket' => 'unix_socket'] as $option => $key) {
            $value = $connection->getConfig($key);

            if ($value === null || $value === '') {
                continue;
            }

            if (! is_scalar($value) || preg_match('/[\0\r\n]/', (string) $value) === 1) {
                throw new UpdateSnapshotException('The database credentials contain a character the mysql tools cannot read.');
            }

            $lines[] = $option.'="'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $value).'"';
        }

        $previous = umask(0077);

        try {
            if (file_put_contents($path, implode("\n", $lines)."\n", LOCK_EX) === false || ! chmod($path, 0600)) {
                throw new UpdateSnapshotException('The temporary database credentials file could not be written.');
            }
        } finally {
            umask($previous);
        }
    }

    public static function prepareDirectory(string $directory): void
    {
        if (is_link($directory) || (file_exists($directory) && ! is_dir($directory))) {
            throw new UpdateSnapshotException('The update folder is not a plain folder.');
        }

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new UpdateSnapshotException('The update folder could not be created.');
        }
    }

    /** @param  array<string, mixed>  $data */
    public static function writeJson(string $path, array $data): void
    {
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        if (file_put_contents($temporary, $json, LOCK_EX) === false || ! chmod($temporary, 0600) || ! rename($temporary, $path)) {
            @unlink($temporary);

            throw new UpdateSnapshotException('The snapshot record could not be written.');
        }
    }

    /** @return array<string, mixed> */
    private function sqlite(Connection $connection, string $directory): array
    {
        $live = $connection->getConfig('database');

        if (! is_string($live) || $live === '' || $live === ':memory:' || ! is_file($live)) {
            throw new UpdateSnapshotException('A SQLite snapshot needs the database to be a file.');
        }

        $partial = $directory.'/'.self::SQLITE_FILE.'.partial';
        $file = $directory.'/'.self::SQLITE_FILE;

        try {
            $connection->unprepared('VACUUM INTO '.$connection->getPdo()->quote($partial));
        } catch (Throwable $exception) {
            @unlink($partial);

            throw new UpdateSnapshotException('SQLite could not copy the database: '.$exception->getMessage(), previous: $exception);
        }

        if (! is_file($partial) || is_link($partial) || ! chmod($partial, 0600) || ! rename($partial, $file)) {
            throw new UpdateSnapshotException('SQLite did not produce a usable database copy.');
        }

        // Count and checksum the copy itself, so the record describes
        // exactly the file that a restore puts back.
        $copy = new PDO('sqlite:'.$file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        try {
            return [
                'file' => self::SQLITE_FILE,
                'database' => basename($live),
                'method' => 'sqlite-vacuum-into',
                'tables' => TableChecksum::sqlite($copy),
                'views' => TableChecksum::sqliteObjects($copy, 'view'),
                'triggers' => TableChecksum::sqliteObjects($copy, 'trigger'),
            ];
        } finally {
            $copy = null;
        }
    }

    /** @return array<string, mixed> */
    private function mysql(Connection $connection, string $directory): array
    {
        $pdo = $connection->getPdo();
        $database = (string) $connection->getDatabaseName();
        $partial = $directory.'/'.self::DUMP_FILE.'.partial';
        $file = $directory.'/'.self::DUMP_FILE;

        PdoLogicalDumper::prepareSession($pdo);

        $note = null;
        $result = null;

        if (function_exists('proc_open')) {
            try {
                $result = $this->clientDump($connection, $pdo, $directory, $partial) + ['method' => 'mysqldump'];
            } catch (SiteBackupException|UpdateSnapshotException $exception) {
                $note = 'mysqldump was not used: '.$exception->getMessage();
                @unlink($partial);
            }
        } else {
            $note = 'mysqldump was not used: PHP cannot start programs here (proc_open is turned off).';
        }

        $result ??= $this->pdoDumper->dump($pdo, $partial) + ['method' => 'pdo'];

        if (! is_file($partial) || is_link($partial) || ! chmod($partial, 0600) || ! rename($partial, $file)) {
            throw new UpdateSnapshotException('The database dump did not produce a usable file.');
        }

        return [
            'file' => self::DUMP_FILE,
            'database' => $database,
            'method' => $result['method'],
            'note' => $note,
            'tables' => $result['tables'],
            'views' => $result['views'],
            'triggers' => $result['triggers'],
        ];
    }

    /**
     * mysqldump in its own transaction, bracketed by two checksum passes:
     * if the database changed while it ran, the counts could not be trusted
     * to describe the dump, and the built-in dumper is used instead.
     *
     * @return array{tables: array<string, array{rows: int, checksum: string}>, views: array<int, string>, triggers: array<int, string>}
     */
    private function clientDump(Connection $connection, PDO $pdo, string $directory, string $partial): array
    {
        $read = fn () => PdoLogicalDumper::inSnapshot($pdo, function () use ($pdo) {
            $objects = PdoLogicalDumper::objects($pdo);

            return ['tables' => TableChecksum::mysql($pdo), 'views' => $objects['views'], 'triggers' => $objects['triggers']];
        });

        $before = $read();
        $credentials = $directory.'/'.self::CREDENTIALS_FILE;

        try {
            self::writeClientCredentials($connection, $credentials);
            $this->clientDumper->dump($connection->getDriverName(), ['database' => (string) $connection->getDatabaseName()], $credentials, $partial);
            // The restore loads this file with the mysql client; prove now
            // that it can, rather than finding out during a rollback.
            $this->clientLoader->target($connection->getDriverName(), (string) realpath($partial), (string) realpath($credentials), (string) $connection->getDatabaseName());
        } finally {
            if (is_file($credentials) || is_link($credentials)) {
                unlink($credentials);
            }
        }

        if ($read() !== $before) {
            throw new UpdateSnapshotException('the database changed while it ran.');
        }

        return $before;
    }
}
