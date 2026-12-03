<?php

namespace App\Engine\Updates;

use PDO;
use Throwable;

/**
 * Dumps a MySQL or MariaDB database through PDO alone, for hosts where cron
 * PHP cannot run mysqldump (O6). Within one consistent snapshot it writes,
 * per table, SHOW CREATE TABLE and the rows in primary-key order as batched
 * INSERTs, then the views and the triggers, and it checksums every row it
 * writes (TableChecksum).
 *
 * Every statement ends with a delimiter made fresh for each dump, declared
 * on the DELIMITER line, so the file loads with the mariadb or mysql client
 * and UpdateSnapshotRestorer can split it without parsing SQL. Binary
 * columns are written as hex literals, BIT columns as the integers PHP's
 * mysqlnd driver returns for them, and everything else through PDO::quote().
 */
class PdoLogicalDumper
{
    /** Upper bound for one INSERT statement. */
    public const BATCH_BYTES = 1_000_000;

    private const BINARY_TYPES = [
        'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob',
        'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring',
        'multipolygon', 'geometrycollection',
    ];

    /**
     * Put a connection into the state every snapshot read and write uses:
     * values as the server's text, timestamps in UTC, no strict-mode
     * rewriting of loaded rows, and unbuffered reads so a large table streams.
     * Callers purge the connection afterwards.
     */
    public static function prepareSession(PDO $pdo): void
    {
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
        $pdo->setAttribute(PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $pdo->exec('SET NAMES utf8mb4');
        $pdo->exec("SET SESSION time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
    }

    /**
     * Run $read inside one consistent snapshot of the database.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public static function inSnapshot(PDO $pdo, callable $read): mixed
    {
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        try {
            return $read();
        } finally {
            // Only reads happened. After a failure the connection may still
            // be streaming, and the caller purges it either way.
            try {
                $pdo->exec('COMMIT');
            } catch (Throwable) {
            }
        }
    }

    /**
     * The current database's schema objects by kind. Anything that is not a
     * base table or a view (MariaDB sequences, system-versioned tables) is
     * listed under `other`.
     *
     * @return array{tables: array<int, string>, views: array<int, string>, triggers: array<int, string>, other: array<int, string>}
     */
    public static function objects(PDO $pdo): array
    {
        $objects = ['tables' => [], 'views' => [], 'triggers' => [], 'other' => []];

        foreach (self::rows($pdo, 'SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME') as [$name, $type]) {
            $objects[match ($type) {
                'BASE TABLE' => 'tables',
                'VIEW' => 'views',
                default => 'other',
            }][] = (string) $name;
        }

        foreach (self::rows($pdo, 'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY EVENT_OBJECT_TABLE, ACTION_ORDER, TRIGGER_NAME') as [$name]) {
            $objects['triggers'][] = (string) $name;
        }

        return $objects;
    }

    /**
     * A table's columns in order, whether each holds binary data or bits, and
     * whether it is generated (and so left out of INSERTs).
     *
     * @return array<int, array{name: string, binary: bool, bit: bool, generated: bool}>
     */
    public static function columns(PDO $pdo, string $table): array
    {
        $columns = [];

        foreach (self::rows($pdo, 'SELECT COLUMN_NAME, DATA_TYPE, EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]) as [$name, $type, $extra, $generation]) {
            $columns[] = [
                'name' => (string) $name,
                'binary' => in_array(strtolower((string) $type), self::BINARY_TYPES, true),
                'bit' => strtolower((string) $type) === 'bit',
                'generated' => (string) $generation !== ''
                    || preg_match('/\b(?:VIRTUAL|STORED) GENERATED\b|\bPERSISTENT\b/i', (string) $extra) === 1,
            ];
        }

        return $columns;
    }

    public static function identifier(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    /**
     * Write the dump to $destination, which must not exist yet.
     *
     * @return array{tables: array<string, array{rows: int, checksum: string}>, views: array<int, string>, triggers: array<int, string>}
     */
    public function dump(PDO $pdo, string $destination): array
    {
        $handle = @fopen($destination, 'xb');

        if ($handle === false) {
            throw new UpdateSnapshotException('The database snapshot file could not be created.');
        }

        chmod($destination, 0600);

        try {
            return self::inSnapshot($pdo, fn () => $this->write($pdo, $handle));
        } catch (UpdateSnapshotException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new UpdateSnapshotException('The built-in database dump failed: '.$exception->getMessage(), previous: $exception);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @return array{tables: array<string, array{rows: int, checksum: string}>, views: array<int, string>, triggers: array<int, string>}
     */
    private function write(PDO $pdo, $handle): array
    {
        $objects = self::objects($pdo);

        if ($objects['other'] !== []) {
            throw new UpdateSnapshotException('The built-in database dump cannot copy '.implode(', ', array_map(self::identifier(...), $objects['other']))
                .' (a sequence or a system-versioned table). Make mysqldump available to cron PHP, or update by hand.');
        }

        // The mysql client keeps at most 15 characters of a delimiter.
        $delimiter = '$$'.bin2hex(random_bytes(6));
        $packet = (int) self::rows($pdo, 'SELECT @@max_allowed_packet')[0][0];
        $batchBytes = max(16_384, min(self::BATCH_BYTES, intdiv($packet, 2)));
        $statement = function (string $sql) use ($handle, $delimiter): void {
            if (fwrite($handle, $sql.$delimiter."\n") === false) {
                throw new UpdateSnapshotException('The database snapshot file could not be written.');
            }
        };

        if (fwrite($handle, implode("\n", [
            '-- KomaEngine pre-update database snapshot, written by the built-in dumper.',
            '-- Load it into an empty database with the mariadb or mysql client.',
            'DELIMITER '.$delimiter,
            '',
        ])) === false) {
            throw new UpdateSnapshotException('The database snapshot file could not be written.');
        }

        foreach (['SET NAMES utf8mb4', 'SET FOREIGN_KEY_CHECKS=0', 'SET UNIQUE_CHECKS=0', "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'", "SET time_zone='+00:00'"] as $sql) {
            $statement($sql);
        }

        $tables = [];

        foreach ($objects['tables'] as $table) {
            $statement('DROP TABLE IF EXISTS '.self::identifier($table));
            $statement((string) self::rows($pdo, 'SHOW CREATE TABLE '.self::identifier($table))[0][1]);
            $tables[$table] = $this->writeRows($pdo, $table, $statement, $batchBytes, $packet);
        }

        // Every view first as a stand-in with its column names, so a view
        // that reads another view can be created in any order, as mysqldump
        // does; then each stand-in is replaced by the real definition.
        $definitions = [];

        foreach ($objects['views'] as $view) {
            $names = array_column(self::columns($pdo, $view), 'name');

            if ($names === []) {
                throw new UpdateSnapshotException('The view '.self::identifier($view).' is broken: it reads a table or column that no longer exists, '
                    .'so it could not be created again. Fix or drop it, then update.');
            }

            $statement('CREATE VIEW '.self::identifier($view).' AS SELECT '
                .implode(', ', array_map(fn (string $name) => '1 AS '.self::identifier($name), $names)));
            $definitions[$view] = self::withoutDefiner((string) self::rows($pdo, 'SHOW CREATE VIEW '.self::identifier($view))[0][1]);
        }

        foreach ($definitions as $view => $definition) {
            $statement('DROP VIEW IF EXISTS '.self::identifier($view));
            $statement($definition);
        }

        // Triggers last, so loading the rows does not fire them. Each is
        // created under the SQL mode it was written with, as mysqldump does.
        foreach ($objects['triggers'] as $trigger) {
            $create = self::rows($pdo, 'SHOW CREATE TRIGGER '.self::identifier($trigger))[0];
            $statement('SET SESSION sql_mode = '.$pdo->quote((string) $create[1]));
            $statement(self::withoutDefiner((string) $create[2]));
        }

        $statement("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO'");

        $statement('SET FOREIGN_KEY_CHECKS=1');
        $statement('SET UNIQUE_CHECKS=1');

        if (fwrite($handle, "DELIMITER ;\n") === false || ! fflush($handle)) {
            throw new UpdateSnapshotException('The database snapshot file could not be written.');
        }

        return ['tables' => $tables, 'views' => $objects['views'], 'triggers' => $objects['triggers']];
    }

    /**
     * @param  callable(string): void  $statement
     * @return array{rows: int, checksum: string}
     */
    private function writeRows(PDO $pdo, string $table, callable $statement, int $batchBytes, int $packet): array
    {
        $columns = self::columns($pdo, $table);
        $key = array_map('strval', array_column(self::rows($pdo,
            "SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX",
            [$table]), 0));
        $insertable = array_keys(array_filter($columns, fn (array $column) => ! $column['generated']));
        $prefix = 'INSERT INTO '.self::identifier($table).' ('
            .implode(', ', array_map(fn (int $index) => self::identifier($columns[$index]['name']), $insertable)).') VALUES ';
        $sum = new TableChecksum;
        $batch = '';

        $rows = $pdo->query('SELECT '.implode(', ', array_map(fn (array $column) => self::identifier($column['name']), $columns))
            .' FROM '.self::identifier($table)
            .($key === [] ? '' : ' ORDER BY '.implode(', ', array_map(self::identifier(...), $key))));

        while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
            $sum->add($row);

            if ($insertable === []) {
                continue;
            }

            $tuple = '('.implode(',', array_map(fn (int $index) => $this->literal($pdo, $row[$index], $columns[$index]), $insertable)).')';

            if (strlen($prefix) + strlen($tuple) + 256 > $packet) {
                $rows->closeCursor();

                throw new UpdateSnapshotException('A row in '.self::identifier($table).' is larger than the server\'s max_allowed_packet ('
                    .number_format($packet).' bytes), so it could not be loaded back. Raise max_allowed_packet, or update by hand.');
            }

            if ($batch !== '' && strlen($prefix) + strlen($batch) + strlen($tuple) + 1 > $batchBytes) {
                $statement($prefix.$batch);
                $batch = '';
            }

            $batch .= ($batch === '' ? '' : ',').$tuple;
        }

        $rows->closeCursor();

        if ($batch !== '') {
            $statement($prefix.$batch);
        }

        return $sum->result();
    }

    /** @param  array{name: string, binary: bool, bit: bool, generated: bool}  $column */
    private function literal(PDO $pdo, mixed $value, array $column): string
    {
        if ($value === null) {
            return 'NULL';
        }

        $value = (string) $value;

        if ($column['bit']) {
            // mysqlnd hands BIT values over as unsigned integers; a quoted
            // string would be stored as its bytes instead.
            if (preg_match('/\A[0-9]{1,20}\z/D', $value) !== 1) {
                throw new UpdateSnapshotException('The BIT column '.self::identifier($column['name']).' returned a value the built-in dumper cannot write.');
            }

            return $value;
        }

        if ($column['binary']) {
            return $value === '' ? "''" : '0x'.bin2hex($value);
        }

        $quoted = $pdo->quote($value);

        if (! is_string($quoted)) {
            throw new UpdateSnapshotException('The database driver could not quote a value for the snapshot.');
        }

        return $quoted;
    }

    /**
     * Drop the DEFINER clause from the start of a CREATE VIEW or CREATE
     * TRIGGER, so the object is recreated as the database user restoring it.
     */
    public static function withoutDefiner(string $create): string
    {
        $account = '(?:`(?:[^`]|``)*`|\'(?:[^\'\\\\]|\\\\.)*\'|[^\s@`\']+)';

        return (string) preg_replace(
            '/\A(CREATE\s+(?:OR\s+REPLACE\s+)?(?:ALGORITHM\s*=\s*\w+\s+)?)DEFINER\s*=\s*'.$account.'@'.$account.'\s+/i',
            '$1',
            $create,
            1,
        );
    }

    /**
     * Run a small query to completion and return every row, so the
     * unbuffered connection is free for the next query.
     *
     * @param  array<int, mixed>  $bindings
     * @return array<int, array<int, mixed>>
     */
    private static function rows(PDO $pdo, string $sql, array $bindings = []): array
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($bindings);
        $rows = $statement->fetchAll(PDO::FETCH_NUM);
        $statement->closeCursor();

        return $rows;
    }
}
