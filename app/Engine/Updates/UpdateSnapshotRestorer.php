<?php

namespace App\Engine\Updates;

use App\Recovery\MySqlSiteBackupRestorer;
use App\Recovery\SiteBackupException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * Puts the active database back to an update's snapshot during a rollback.
 *
 * This is the one place KomaEngine writes a copy over the database it is
 * running on; koma:site-backup:restore refuses to, by design. So it checks
 * the snapshot's hashes first, runs only while the state file says that
 * update is in progress, and afterwards compares every table's row count
 * and checksum with the snapshot record. A mismatch throws, and the updater
 * keeps the site in maintenance and reports it.
 */
class UpdateSnapshotRestorer
{
    public function __construct(
        private UpdateState $state,
        private MySqlSiteBackupRestorer $clientLoader,
    ) {}

    /** @return array{driver: string, method: string, tables: int, rows: int} */
    public function restore(string $id): array
    {
        if (! $this->state->inProgress($id)) {
            throw new UpdateSnapshotException('A database snapshot is restored only during an update, and update '.$id.' is not in progress.');
        }

        $directory = $this->state->directory($id);
        $manifest = $this->manifest($directory, $id);
        $file = $directory.'/'.$manifest['files'][0]['name'];
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if ($driver !== $manifest['driver']) {
            throw new UpdateSnapshotException("The snapshot is of a {$manifest['driver']} database, but this site now uses {$driver}.");
        }

        try {
            $restored = match ($driver) {
                'sqlite' => $this->sqlite($connection, $file, $manifest),
                default => $this->mysql($connection, $file, $manifest, $directory),
            };
        } finally {
            DB::purge($connection->getName());
        }

        $this->compare($manifest, $restored);

        return [
            'driver' => $driver,
            'method' => $manifest['method'],
            'tables' => count($manifest['tables']),
            'rows' => array_sum(array_column($manifest['tables'], 'rows')),
        ];
    }

    /** @return array<string, mixed> */
    private function manifest(string $directory, string $id): array
    {
        $path = $directory.'/'.UpdateSnapshot::MANIFEST;

        if (is_link($directory) || ! is_file($path) || is_link($path)) {
            throw new UpdateSnapshotException('Update '.$id.' has no database snapshot.');
        }

        $manifest = json_decode((string) file_get_contents($path), true);
        $files = $manifest['files'] ?? null;

        if (! is_array($manifest) || ($manifest['format'] ?? null) !== UpdateSnapshot::FORMAT || ($manifest['id'] ?? null) !== $id
            || ($manifest['checksum'] ?? null) !== TableChecksum::ALGORITHM
            || ! in_array($manifest['driver'] ?? null, ['sqlite', 'mysql', 'mariadb'], true)
            || ! in_array($manifest['method'] ?? null, ['sqlite-vacuum-into', 'mysqldump', 'pdo'], true)
            || ! is_array($manifest['tables'] ?? null) || ! is_array($manifest['views'] ?? null) || ! is_array($manifest['triggers'] ?? null)
            || ! is_array($files) || count($files) !== 1
            || ! in_array($files[0]['name'] ?? null, [UpdateSnapshot::SQLITE_FILE, UpdateSnapshot::DUMP_FILE], true)
            || ! is_string($files[0]['sha256'] ?? null)) {
            throw new UpdateSnapshotException('The snapshot record for update '.$id.' is not valid.');
        }

        $file = $directory.'/'.$files[0]['name'];

        if (! is_file($file) || is_link($file) || ! hash_equals($files[0]['sha256'], (string) hash_file('sha256', $file))) {
            throw new UpdateSnapshotException('The database snapshot for update '.$id.' is damaged: its SHA-256 does not match the record.');
        }

        return $manifest;
    }

    /**
     * Copy the snapshot beside the live database, then rename it into place.
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function sqlite(Connection $connection, string $snapshot, array $manifest): array
    {
        $live = $connection->getConfig('database');

        if (! is_string($live) || $live === '' || $live === ':memory:' || ! is_dir(dirname($live)) || is_link($live)) {
            throw new UpdateSnapshotException('The SQLite database file could not be found to restore.');
        }

        $temporary = dirname($live).'/.'.basename($live).'.restore-'.bin2hex(random_bytes(6));

        try {
            $this->copy($snapshot, $temporary);

            if (! hash_equals($manifest['files'][0]['sha256'], (string) hash_file('sha256', $temporary))) {
                throw new UpdateSnapshotException('The copy of the database snapshot did not match it.');
            }

            if (is_file($live)) {
                @chmod($temporary, fileperms($live) & 0777);
            }

            DB::purge($connection->getName());

            // The journal files hold the migrated state being discarded.
            // Left beside the restored file, SQLite would replay them into it.
            foreach (['-wal', '-shm', '-journal'] as $suffix) {
                if (file_exists($live.$suffix) && ! @unlink($live.$suffix)) {
                    throw new UpdateSnapshotException('The SQLite journal file '.basename($live.$suffix).' could not be removed.');
                }
            }

            if (! @rename($temporary, $live)) {
                throw new UpdateSnapshotException('The restored database could not be moved into place.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        $pdo = DB::connection($connection->getName())->getPdo();

        return [
            'tables' => TableChecksum::sqlite($pdo),
            'views' => TableChecksum::sqliteObjects($pdo, 'view'),
            'triggers' => TableChecksum::sqliteObjects($pdo, 'trigger'),
        ];
    }

    /**
     * Drop every table, view, and trigger, then load the dump.
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function mysql(Connection $connection, string $dump, array $manifest, string $directory): array
    {
        $database = (string) $connection->getDatabaseName();

        if ($database !== $manifest['database']) {
            throw new UpdateSnapshotException("The snapshot is of the database {$manifest['database']}, but this site now uses {$database}.");
        }

        $pdo = $connection->getPdo();
        PdoLogicalDumper::prepareSession($pdo);

        $credentials = null;
        $target = null;

        if ($manifest['method'] === 'mysqldump') {
            // Check the client before anything is dropped.
            $credentials = $directory.'/'.UpdateSnapshot::CREDENTIALS_FILE;
            UpdateSnapshot::writeClientCredentials($connection, $credentials);

            try {
                $target = $this->clientLoader->target($connection->getDriverName(), (string) realpath($dump), (string) realpath($credentials), $database);
            } catch (SiteBackupException $exception) {
                @unlink($credentials);

                throw new UpdateSnapshotException('The database snapshot cannot be loaded: '.$exception->getMessage(), previous: $exception);
            }
        }

        try {
            $this->dropEverything($pdo);

            if ($target !== null) {
                $this->clientLoader->restore($target);
            } else {
                $this->replay($pdo, $dump);
            }
        } catch (SiteBackupException $exception) {
            throw new UpdateSnapshotException('Loading the database snapshot failed: '.$exception->getMessage(), previous: $exception);
        } finally {
            if ($credentials !== null && (is_file($credentials) || is_link($credentials))) {
                unlink($credentials);
            }
        }

        PdoLogicalDumper::prepareSession($pdo);

        return PdoLogicalDumper::inSnapshot($pdo, function () use ($pdo) {
            $objects = PdoLogicalDumper::objects($pdo);

            return ['tables' => TableChecksum::mysql($pdo), 'views' => $objects['views'], 'triggers' => $objects['triggers']];
        });
    }

    private function dropEverything(PDO $pdo): void
    {
        $objects = PdoLogicalDumper::objects($pdo);
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');

        foreach ($objects['triggers'] as $trigger) {
            $pdo->exec('DROP TRIGGER IF EXISTS '.PdoLogicalDumper::identifier($trigger));
        }

        foreach ($objects['views'] as $view) {
            $pdo->exec('DROP VIEW IF EXISTS '.PdoLogicalDumper::identifier($view));
        }

        foreach ([...$objects['tables'], ...$objects['other']] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS '.PdoLogicalDumper::identifier($table));
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    /** Run each statement of a PdoLogicalDumper file, split on its DELIMITER. */
    private function replay(PDO $pdo, string $dump): void
    {
        $handle = fopen($dump, 'rb');

        if ($handle === false) {
            throw new UpdateSnapshotException('The database snapshot could not be opened.');
        }

        try {
            $delimiter = null;

            while (($line = fgets($handle)) !== false) {
                if (str_starts_with($line, 'DELIMITER ')) {
                    $delimiter = rtrim(substr($line, 10), "\r\n");

                    break;
                }

                if (! str_starts_with($line, '-- ')) {
                    break;
                }
            }

            if ($delimiter === null || preg_match('/\A\$\$[0-9a-f]{12}\z/D', $delimiter) !== 1) {
                throw new UpdateSnapshotException('The database snapshot is not in the built-in dumper\'s format.');
            }

            $end = $delimiter."\n";
            $statement = '';
            $finished = false;

            while (($line = fgets($handle)) !== false) {
                if ($statement === '' && $line === "DELIMITER ;\n") {
                    $finished = true;

                    break;
                }

                $statement .= $line;

                if (str_ends_with($statement, $end)) {
                    $pdo->exec(substr($statement, 0, -strlen($end)));
                    $statement = '';
                }
            }

            if (! $finished || $statement !== '') {
                throw new UpdateSnapshotException('The database snapshot ends early.');
            }
        } catch (UpdateSnapshotException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new UpdateSnapshotException('Loading the database snapshot failed: '.$exception->getMessage(), previous: $exception);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $restored
     */
    private function compare(array $manifest, array $restored): void
    {
        $problems = [];
        $expected = $manifest['tables'];
        $actual = $restored['tables'];

        foreach ($expected as $table => $sum) {
            if (! isset($actual[$table])) {
                $problems[] = "table {$table} is missing";
            } elseif ($actual[$table]['rows'] !== $sum['rows']) {
                $problems[] = "table {$table} has {$actual[$table]['rows']} rows, not {$sum['rows']}";
            } elseif ($actual[$table]['checksum'] !== $sum['checksum']) {
                $problems[] = "table {$table} has different contents";
            }
        }

        foreach (array_diff_key($actual, $expected) as $table => $sum) {
            $problems[] = "table {$table} should not be there";
        }

        foreach (['views', 'triggers'] as $kind) {
            if ($restored[$kind] !== $manifest[$kind]) {
                $problems[] = "the {$kind} differ";
            }
        }

        if ($problems !== []) {
            throw new UpdateSnapshotException('The restored database does not match the snapshot: '.implode('; ', array_slice($problems, 0, 5))
                .(count($problems) > 5 ? '; and '.(count($problems) - 5).' more' : '').'.');
        }
    }

    private function copy(string $from, string $to): void
    {
        $in = fopen($from, 'rb');
        $out = $in === false ? false : @fopen($to, 'xb');

        try {
            if ($in === false || $out === false || stream_copy_to_stream($in, $out) === false || ! fflush($out) || ! fsync($out)) {
                throw new UpdateSnapshotException('The database snapshot could not be copied beside the database.');
            }
        } finally {
            is_resource($in) && fclose($in);
            is_resource($out) && fclose($out);
        }
    }
}
