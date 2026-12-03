<?php

/*
 * Drives UpdateSnapshot and UpdateSnapshotRestorer against a real MariaDB for
 * tests/Release/update-snapshot-mariadb-smoke.sh.
 *
 *   exercise <reload-dir>   Adds awkward fixture tables to the installed
 *                           database, then for each dump path (mysqldump and
 *                           the built-in dumper): snapshot, apply a migration
 *                           and data changes, restore, and compare every
 *                           table's count and checksum with the state before
 *                           the snapshot. Leaves the built-in dump and its
 *                           record in <reload-dir>, with a client option file.
 *   compare <database> <snapshot.json>
 *                           Checksums <database> (where the smoke loaded the
 *                           built-in dump with the mariadb client) against
 *                           the record.
 */

use App\Engine\Updates\PdoLogicalDumper;
use App\Engine\Updates\TableChecksum;
use App\Engine\Updates\UpdateSnapshot;
use App\Engine\Updates\UpdateSnapshotRestorer;
use App\Engine\Updates\UpdateState;
use App\Recovery\MySqlSiteBackupDumper;
use App\Recovery\MySqlSiteBackupRestorer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$root = getenv('KOMA_APP_ROOT') ?: '/var/www/html';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// The framework's handler would print the exception and exit 0.
set_exception_handler(function (Throwable $exception): never {
    fail($exception::class.': '.$exception->getMessage());
});

function fail(string $message): never
{
    fwrite(STDERR, "update-snapshot smoke: {$message}\n");
    exit(1);
}

function state(): array
{
    $pdo = DB::connection()->getPdo();
    PdoLogicalDumper::prepareSession($pdo);

    try {
        return PdoLogicalDumper::inSnapshot($pdo, function () use ($pdo) {
            $objects = PdoLogicalDumper::objects($pdo);
            $increments = [];

            foreach ($objects['tables'] as $table) {
                $statement = $pdo->prepare('SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
                $statement->execute([$table]);
                $increments[$table] = $statement->fetchColumn();
                $statement->closeCursor();
            }

            return ['tables' => TableChecksum::mysql($pdo), 'views' => $objects['views'], 'triggers' => $objects['triggers'], 'auto_increment' => $increments];
        });
    } finally {
        DB::purge();
    }
}

function begin(string $id, string $phase): void
{
    $path = app(UpdateState::class)->path();
    @mkdir(dirname($path), 0700, true);
    file_put_contents($path, json_encode(['id' => $id, 'from' => '1.3.0', 'to' => '1.3.1', 'phase' => $phase]));
}

$mode = $argv[1] ?? '';

if ($mode === 'compare') {
    [, , $database, $record] = $argv + [null, null, null, null];
    $manifest = json_decode((string) file_get_contents((string) $record), true);
    config(['database.connections.'.config('database.default').'.database' => $database]);
    DB::purge();
    $reloaded = state();

    if ($reloaded['tables'] !== $manifest['tables'] || $reloaded['views'] !== $manifest['views'] || $reloaded['triggers'] !== $manifest['triggers']) {
        fail("the built-in dump loaded into {$database} with the mariadb client differs from its record.");
    }

    printf("update-snapshot: built-in dump reloaded into a clean database with the mariadb client: %d tables, %d rows, checksums equal.\n",
        count($manifest['tables']), array_sum(array_column($manifest['tables'], 'rows')));
    exit(0);
}

if ($mode !== 'exercise' || ! isset($argv[2])) {
    fail('usage: exercise <reload-dir> | compare <database> <snapshot.json>');
}

$reloadDirectory = $argv[2];

// Tables the built-in dumper must get right: binary and bit columns, NULLs,
// emoji and text that looks like SQL or like its delimiter, a generated
// column, a 1.5 MB row, a table with no primary key, a foreign key to a
// table created after it, a view over a view created after it, and a
// trigger that would change rows if it fired while they load.
DB::unprepared(<<<'SQL'
    CREATE TABLE snapshot_fixture (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        label VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
        body LONGTEXT NULL,
        raw VARBINARY(255) NULL,
        payload LONGBLOB NULL,
        amount DECIMAL(20,6) NULL,
        ratio DOUBLE NULL,
        flags BIT(8) NULL,
        happened_at TIMESTAMP NULL,
        doubled BIGINT AS (id * 2) VIRTUAL
    ) ENGINE=InnoDB;
    CREATE TABLE snapshot_no_key (a INT NULL, b TEXT NULL) ENGINE=InnoDB;
    CREATE TABLE snapshot_child (
        id INT PRIMARY KEY,
        fixture_id BIGINT UNSIGNED NOT NULL,
        CONSTRAINT snapshot_child_fixture FOREIGN KEY (fixture_id) REFERENCES snapshot_fixture (id)
    ) ENGINE=InnoDB;
    CREATE VIEW snapshot_view_b AS SELECT id, label FROM snapshot_fixture;
    CREATE VIEW snapshot_view_a AS SELECT id FROM snapshot_view_b;
    CREATE TRIGGER snapshot_no_key_fill BEFORE INSERT ON snapshot_no_key FOR EACH ROW SET NEW.b = COALESCE(NEW.b, 'set by trigger');
    SQL);

$bytes = implode('', array_map('chr', range(0, 254)));
DB::table('snapshot_fixture')->insert([
    'label' => '📚 漫画 «KomaEngine» \'quoted\' "double" \\ back',
    'body' => "Line one\nLine two\r\n\0 nul; DELIMITER ;\n-- not a comment\n\$\$000000000000\n/* nor this */",
    'raw' => $bytes,
    'payload' => random_bytes(1_500_000),
    'amount' => '12345678901234.123456',
    'ratio' => 0.30000000000000004,
    'flags' => DB::raw("b'10100101'"),
    'happened_at' => '2026-11-25 03:00:00',
]);
DB::table('snapshot_fixture')->insert(['label' => null, 'body' => null, 'raw' => '', 'payload' => null, 'amount' => null, 'ratio' => null, 'flags' => null, 'happened_at' => null]);

foreach (array_chunk(range(1, 3000), 500) as $chunk) {
    DB::table('snapshot_fixture')->insert(array_map(fn (int $n) => [
        'label' => "Row {$n} ✓", 'body' => str_repeat("text {$n} ", 40), 'raw' => random_bytes(16), 'payload' => random_bytes(200),
        'amount' => $n / 7, 'ratio' => $n / 3, 'flags' => DB::raw("b'1'"), 'happened_at' => '2026-01-01 00:00:00',
    ], $chunk));
}

DB::table('snapshot_no_key')->insert([['a' => 1, 'b' => 'same'], ['a' => 1, 'b' => 'same'], ['a' => null, 'b' => 'kept null a'], ['a' => 2, 'b' => '']]);
DB::table('snapshot_child')->insert([['id' => 1, 'fixture_id' => 1], ['id' => 2, 'fixture_id' => 2]]);
DB::unprepared('UPDATE snapshot_no_key SET b = NULL WHERE a = 2');

$migrations = sys_get_temp_dir().'/koma-snapshot-migration-'.bin2hex(random_bytes(4));
mkdir($migrations);
file_put_contents($migrations.'/2099_01_01_000000_after_snapshot.php', <<<'PHP'
    <?php

    use Illuminate\Database\Migrations\Migration;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Schema;

    return new class extends Migration
    {
        public function up(): void
        {
            Schema::create('snapshot_after_update', fn (Blueprint $table) => $table->id());
            Schema::table('snapshot_fixture', fn (Blueprint $table) => $table->string('added')->nullable());
            Schema::table('users', fn (Blueprint $table) => $table->string('nickname')->nullable());
            DB::table('users')->update(['name' => 'Changed by the new version']);
        }
    };
    PHP);

$restorer = app(UpdateSnapshotRestorer::class);
$paths = [
    'mysqldump' => app(UpdateSnapshot::class),
    // No dump client at the paths it looks in: the same fallback a host
    // without mysqldump gets.
    'pdo' => new UpdateSnapshot(app(UpdateState::class), app(PdoLogicalDumper::class),
        new MySqlSiteBackupDumper(['/nonexistent/mariadb-dump']), app(MySqlSiteBackupRestorer::class)),
];

foreach ($paths as $method => $snapshot) {
    $id = "smoke-{$method}";
    $before = state();
    begin($id, 'switching');
    $manifest = $snapshot->create($id);

    if ($manifest['method'] !== $method) {
        fail("expected the {$method} path, got {$manifest['method']} ({$manifest['method_note']}).");
    }

    if ($manifest['tables'] !== $before['tables'] || $manifest['views'] !== $before['views'] || $manifest['triggers'] !== $before['triggers']) {
        fail("the {$method} snapshot record does not describe the database it copied.");
    }

    printf("update-snapshot: %s snapshot of %d tables, %d rows, %d views, %d triggers, %s bytes%s\n", $method, count($manifest['tables']),
        array_sum(array_column($manifest['tables'], 'rows')), count($manifest['views']), count($manifest['triggers']),
        number_format($manifest['files'][0]['bytes']), $manifest['method_note'] === null ? '' : " ({$manifest['method_note']})");

    Artisan::call('migrate', ['--path' => $migrations, '--realpath' => true, '--force' => true]);
    DB::table('snapshot_fixture')->where('id', 1)->update(['payload' => 'replaced', 'label' => 'changed']);
    DB::table('snapshot_no_key')->delete();
    DB::table('snapshot_child')->where('id', 2)->delete();
    DB::table('snapshot_fixture')->insert(['label' => 'added after the snapshot']);
    DB::unprepared('DROP VIEW snapshot_view_a; DROP TRIGGER snapshot_no_key_fill; CREATE VIEW snapshot_extra AS SELECT 1 AS one');
    $changed = state();

    if ($changed['tables'] === $before['tables'] || ! isset($changed['tables']['snapshot_after_update'])) {
        fail('the migration after the snapshot did not change the database.');
    }

    begin($id, 'rolling_back');
    $result = $restorer->restore($id);
    $after = state();

    if ($after !== $before) {
        $differences = array_keys(array_filter($after['tables'], fn ($sum, $table) => ($before['tables'][$table] ?? null) !== $sum, ARRAY_FILTER_USE_BOTH));
        fail("after the {$method} restore the database differs from before the snapshot: ".implode(', ', $differences ?: ['views, triggers or AUTO_INCREMENT']));
    }

    DB::table('snapshot_no_key')->insert(['a' => 3]);
    $filled = DB::table('snapshot_no_key')->where('a', 3)->value('b');
    DB::table('snapshot_no_key')->where('a', 3)->delete();

    if ($filled !== 'set by trigger') {
        fail("the trigger did not come back with the {$method} restore.");
    }

    printf("update-snapshot: %s restore after a migration: %d tables, %d rows, checksums and AUTO_INCREMENT equal to before; the migration's table and column are gone; the trigger works.\n",
        $method, $result['tables'], $result['rows']);

    if ($method === 'pdo') {
        $directory = app(UpdateState::class)->directory($id);
        @mkdir($reloadDirectory, 0700, true);
        copy($directory.'/'.UpdateSnapshot::DUMP_FILE, $reloadDirectory.'/database.sql');
        copy($directory.'/'.UpdateSnapshot::MANIFEST, $reloadDirectory.'/snapshot.json');
        UpdateSnapshot::writeClientCredentials(DB::connection(), $reloadDirectory.'/client.cnf');
    }
}

array_map('unlink', glob($migrations.'/*'));
rmdir($migrations);
unlink(app(UpdateState::class)->path());
