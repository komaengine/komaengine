<?php

namespace App\Engine\Updates;

use PDO;

/**
 * A row count and an order-free checksum for one table: the SHA-256 of each
 * row, summed modulo 2^256. Equal tables give equal sums whatever order the
 * rows come back in, and a duplicated or missing row changes the sum, so the
 * same function checks a table with no primary key.
 *
 * Rows are lists of strings or nulls. MySQL and MariaDB supply them through
 * the text protocol (PdoLogicalDumper::prepareSession()); SQLite through
 * quote(), which keeps the storage class of each value.
 */
final class TableChecksum
{
    public const ALGORITHM = 'koma-row-sha256-sum-v1';

    private const NORMALIZE_EVERY = 1 << 20;

    /** @var array<int, int> Eight 32-bit limbs, most significant first, each allowed to run past 32 bits until normalized. */
    private array $limbs = [0, 0, 0, 0, 0, 0, 0, 0];

    private int $rows = 0;

    /** @param  array<int, mixed>  $values */
    public function add(array $values): void
    {
        $encoded = '';

        foreach ($values as $value) {
            if ($value === null) {
                $encoded .= 'N';
            } else {
                $value = (string) $value;
                $encoded .= 'S'.strlen($value).':'.$value;
            }
        }

        $words = unpack('N8', hash('sha256', $encoded, true));

        foreach (array_values($words) as $index => $word) {
            $this->limbs[$index] += $word;
        }

        if (++$this->rows % self::NORMALIZE_EVERY === 0) {
            $this->normalize();
        }
    }

    /** @return array{rows: int, checksum: string} */
    public function result(): array
    {
        $this->normalize();

        return [
            'rows' => $this->rows,
            'checksum' => vsprintf(str_repeat('%08x', 8), $this->limbs),
        ];
    }

    /**
     * Every table in a SQLite database, by name.
     *
     * @return array<string, array{rows: int, checksum: string}>
     */
    public static function sqlite(PDO $pdo): array
    {
        $tables = [];

        foreach (self::sqliteObjects($pdo, 'table') as $table) {
            $columns = array_map(
                fn (array $column) => 'quote('.self::sqliteIdentifier((string) $column['name']).')',
                $pdo->query('PRAGMA table_info('.self::sqliteIdentifier($table).')')->fetchAll(PDO::FETCH_ASSOC),
            );
            $sum = new self;
            $rows = $pdo->query('SELECT '.($columns === [] ? '1' : implode(', ', $columns)).' FROM '.self::sqliteIdentifier($table));

            while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                $sum->add($row);
            }

            $tables[$table] = $sum->result();
        }

        return $tables;
    }

    /**
     * Names of one kind of SQLite schema object (table, view, trigger),
     * leaving out SQLite's own tables.
     *
     * @return array<int, string>
     */
    public static function sqliteObjects(PDO $pdo, string $type): array
    {
        $statement = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = ? AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY name");
        $statement->execute([$type]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Every base table in the current MySQL or MariaDB database, by name.
     * The caller prepares the session and holds a consistent snapshot.
     *
     * @return array<string, array{rows: int, checksum: string}>
     */
    public static function mysql(PDO $pdo): array
    {
        $tables = [];

        foreach (PdoLogicalDumper::objects($pdo)['tables'] as $table) {
            $columns = array_column(PdoLogicalDumper::columns($pdo, $table), 'name');
            $sum = new self;
            $rows = $pdo->query('SELECT '.implode(', ', array_map(PdoLogicalDumper::identifier(...), $columns))
                .' FROM '.PdoLogicalDumper::identifier($table));

            while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                $sum->add($row);
            }

            $rows->closeCursor();
            $tables[$table] = $sum->result();
        }

        return $tables;
    }

    public static function sqliteIdentifier(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    private function normalize(): void
    {
        for ($index = 7; $index > 0; $index--) {
            $this->limbs[$index - 1] += $this->limbs[$index] >> 32;
            $this->limbs[$index] &= 0xFFFFFFFF;
        }

        $this->limbs[0] &= 0xFFFFFFFF;
    }
}
