<?php

use App\Engine\Updates\PdoLogicalDumper;
use App\Engine\Updates\TableChecksum;
use App\Engine\Updates\UpdateSnapshot;
use App\Engine\Updates\UpdateSnapshotException;
use App\Engine\Updates\UpdateSnapshotRestorer;
use App\Engine\Updates\UpdateState;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/koma-update-snapshot-'.bin2hex(random_bytes(8));
    File::ensureDirectoryExists($this->root.'/storage/app');
    File::ensureDirectoryExists($this->root.'/database');
    $this->priorStorage = storage_path();
    $this->priorDatabase = [
        'database.default' => config('database.default'),
        'database.connections.sqlite.database' => config('database.connections.sqlite.database'),
    ];
    app()->useStoragePath($this->root.'/storage');

    $this->live = $this->root.'/database/database.sqlite';
    touch($this->live);
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->live]);
    DB::purge('sqlite');

    $this->blob = random_bytes(4096).chr(0).'tail';
    DB::unprepared(<<<'SQL'
        PRAGMA journal_mode = WAL;
        CREATE TABLE fixtures (id INTEGER PRIMARY KEY, name TEXT NOT NULL, data BLOB, note TEXT, score REAL);
        CREATE TABLE no_key (a INTEGER, b TEXT);
        CREATE TABLE audit (fixture_id INTEGER, action TEXT);
        CREATE VIEW fixture_names AS SELECT id, name FROM fixtures;
        CREATE TRIGGER fixtures_audit AFTER UPDATE ON fixtures BEGIN INSERT INTO audit VALUES (NEW.id, 'update'); END;
        SQL);
    DB::table('fixtures')->insert([
        ['id' => 1, 'name' => 'Captured 漫画 📚', 'data' => $this->blob, 'note' => null, 'score' => 0.1 + 0.2],
        ['id' => 2, 'name' => "Line\nbreak 'quoted' \\slash", 'data' => '', 'note' => '', 'score' => null],
    ]);
    DB::table('no_key')->insert([['a' => 1, 'b' => 'same'], ['a' => 1, 'b' => 'same'], ['a' => null, 'b' => null]]);

    $this->snapshot = app(UpdateSnapshot::class);
    $this->restorer = app(UpdateSnapshotRestorer::class);
});

afterEach(function () {
    DB::disconnect('sqlite');
    app()->useStoragePath($this->priorStorage);
    config($this->priorDatabase);
    DB::purge('sqlite');
    File::deleteDirectory($this->root);
});

function startUpdate(string $id, string $phase = 'switching'): void
{
    File::ensureDirectoryExists(storage_path('app/updates'));
    File::put(storage_path('app/updates/state.json'), json_encode(['id' => $id, 'from' => '1.3.0', 'to' => '1.3.1', 'phase' => $phase]));
}

function liveChecksums(): array
{
    return [
        TableChecksum::sqlite(DB::connection()->getPdo()),
        TableChecksum::sqliteObjects(DB::connection()->getPdo(), 'view'),
        TableChecksum::sqliteObjects(DB::connection()->getPdo(), 'trigger'),
    ];
}

test('a SQLite snapshot restores the database to its state before the update', function () {
    startUpdate('u-1');
    $before = liveChecksums();

    $manifest = $this->snapshot->create('u-1');
    $directory = storage_path('app/updates/u-1');

    expect($manifest)->toMatchArray([
        'format' => 'koma-update-snapshot-v1', 'id' => 'u-1', 'driver' => 'sqlite', 'database' => 'database.sqlite',
        'method' => 'sqlite-vacuum-into', 'checksum' => TableChecksum::ALGORITHM,
        'views' => ['fixture_names'], 'triggers' => ['fixtures_audit'],
    ])
        ->and($manifest['tables'])->toBe($before[0])
        ->and($manifest['tables']['no_key']['rows'])->toBe(3)
        ->and($manifest['files'][0]['sha256'])->toBe(hash_file('sha256', $directory.'/database.sqlite'))
        ->and(json_decode(File::get($directory.'/snapshot.json'), true))->toBe($manifest)
        ->and(fileperms($directory) & 0777)->toBe(0700)
        ->and(fileperms($directory.'/database.sqlite') & 0777)->toBe(0600)
        ->and(fileperms($directory.'/snapshot.json') & 0777)->toBe(0600);

    // What a failed update leaves behind: changed and deleted rows, a
    // migration that added a column and a table, a dropped view.
    DB::table('fixtures')->where('id', 1)->update(['name' => 'changed']);
    DB::table('fixtures')->where('id', 2)->delete();
    DB::table('no_key')->insert(['a' => 9, 'b' => 'new']);
    Schema::table('fixtures', fn (Blueprint $table) => $table->string('added')->nullable());
    Schema::create('from_new_version', fn (Blueprint $table) => $table->id());
    DB::unprepared('DROP VIEW fixture_names');
    expect(liveChecksums())->not->toBe($before)
        ->and(file_exists($this->live.'-wal'))->toBeTrue();

    $result = $this->restorer->restore('u-1');

    expect($result)->toBe(['driver' => 'sqlite', 'method' => 'sqlite-vacuum-into', 'tables' => 3, 'rows' => 5])
        ->and(liveChecksums())->toBe($before)
        ->and(Schema::hasTable('from_new_version'))->toBeFalse()
        ->and(Schema::hasColumn('fixtures', 'added'))->toBeFalse()
        ->and(DB::table('fixtures')->where('id', 1)->value('data'))->toBe($this->blob)
        ->and(DB::table('fixtures')->where('id', 2)->value('name'))->toBe("Line\nbreak 'quoted' \\slash")
        ->and(DB::table('fixture_names')->pluck('name')->all())->toBe(['Captured 漫画 📚', "Line\nbreak 'quoted' \\slash"])
        ->and(glob(dirname($this->live).'/.database.sqlite.restore-*'))->toBe([]);

    // The trigger came back too.
    DB::table('fixtures')->where('id', 2)->update(['note' => 'touched']);
    expect(DB::table('audit')->count())->toBe(1);
});

test('the restore runs during a rollback and keeps the file mode of the database', function () {
    chmod($this->live, 0640);
    startUpdate('u-2');
    $this->snapshot->create('u-2');
    DB::table('fixtures')->delete();
    startUpdate('u-2', 'rolling_back');

    $this->restorer->restore('u-2');

    expect(DB::table('fixtures')->count())->toBe(2)
        ->and(fileperms($this->live) & 0777)->toBe(0640);
});

test('a damaged snapshot is refused and the database is left alone', function () {
    startUpdate('u-3');
    $this->snapshot->create('u-3');
    DB::table('fixtures')->delete();
    File::append(storage_path('app/updates/u-3/database.sqlite'), 'x');

    expect(fn () => $this->restorer->restore('u-3'))
        ->toThrow(UpdateSnapshotException::class, 'The database snapshot for update u-3 is damaged: its SHA-256 does not match the record.')
        ->and(DB::table('fixtures')->count())->toBe(0);
});

test('a restore whose tables do not match the record is reported', function () {
    startUpdate('u-4');
    $this->snapshot->create('u-4');
    $path = storage_path('app/updates/u-4/snapshot.json');
    $manifest = json_decode(File::get($path), true);
    $manifest['tables']['no_key']['rows'] = 4;
    $manifest['tables']['fixtures']['checksum'] = str_repeat('0', 64);
    File::put($path, json_encode($manifest));

    expect(fn () => $this->restorer->restore('u-4'))->toThrow(UpdateSnapshotException::class,
        'The restored database does not match the snapshot: table fixtures has different contents; table no_key has 3 rows, not 4.');
});

test('neither works outside the update named in the state file', function (?array $state) {
    if ($state !== null) {
        startUpdate(...$state);
    }

    expect(fn () => $this->snapshot->create('u-5'))
        ->toThrow(UpdateSnapshotException::class, 'A database snapshot is taken only during an update, and update u-5 is not in progress.')
        ->and(fn () => $this->restorer->restore('u-5'))
        ->toThrow(UpdateSnapshotException::class, 'A database snapshot is restored only during an update, and update u-5 is not in progress.')
        ->and(is_dir(storage_path('app/updates/u-5')))->toBeFalse();
})->with([
    'no state file' => [null],
    'another update' => [['u-other']],
    'a finished update' => [['u-5', 'done']],
    'a rolled back update' => [['u-5', 'rolled_back']],
]);

test('a snapshot is taken once per update, under a safe id', function () {
    startUpdate('u-6');
    $this->snapshot->create('u-6');

    expect(fn () => $this->snapshot->create('u-6'))->toThrow(UpdateSnapshotException::class, 'Update u-6 already has a database snapshot.');

    File::put(storage_path('app/updates/state.json'), json_encode(['id' => '../u-6', 'phase' => 'switching']));
    expect(fn () => $this->snapshot->create('../u-6'))->toThrow(UpdateSnapshotException::class, 'The update id is not valid.');
});

test('an unsupported database is refused before anything is written', function () {
    startUpdate('u-7');
    config(['database.connections.koma_other' => ['driver' => 'pgsql', 'database' => 'koma', 'host' => '127.0.0.1'], 'database.default' => 'koma_other']);

    try {
        expect(fn () => $this->snapshot->create('u-7'))
            ->toThrow(UpdateSnapshotException::class, 'Update snapshots support SQLite, MySQL and MariaDB, not pgsql.')
            ->and(File::files(storage_path('app/updates/u-7')))->toBe([]);
    } finally {
        config(['database.default' => 'sqlite']);
    }
});

test('table checksums ignore row order but count every row and tell null from empty', function () {
    $sum = function (array $rows): array {
        $checksum = new TableChecksum;
        foreach ($rows as $row) {
            $checksum->add($row);
        }

        return $checksum->result();
    };

    expect($sum([['1', 'a'], ['2', 'b']]))->toBe($sum([['2', 'b'], ['1', 'a']]))
        ->and($sum([['1', 'a'], ['1', 'a']]))->not->toBe($sum([['1', 'a']]))
        ->and($sum([[null]]))->not->toBe($sum([['']]))
        ->and($sum([['ab', 'c']]))->not->toBe($sum([['a', 'bc']]))
        ->and($sum([]))->toBe(['rows' => 0, 'checksum' => str_repeat('0', 64)])
        ->and($sum([['x']])['checksum'])->toBe(hash('sha256', 'S1:x'));
});

test('views and triggers lose their definer so the restoring user can create them', function () {
    expect(PdoLogicalDumper::withoutDefiner('CREATE ALGORITHM=UNDEFINED DEFINER=`koma`@`%` SQL SECURITY DEFINER VIEW `v` AS select 1'))
        ->toBe('CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `v` AS select 1')
        ->and(PdoLogicalDumper::withoutDefiner("CREATE DEFINER=`o``dd`@`localhost` TRIGGER `t` BEFORE INSERT ON `x` FOR EACH ROW SET NEW.a = 'DEFINER=`y`@`z` '"))
        ->toBe("CREATE TRIGGER `t` BEFORE INSERT ON `x` FOR EACH ROW SET NEW.a = 'DEFINER=`y`@`z` '")
        ->and(PdoLogicalDumper::withoutDefiner('CREATE TABLE `t` (`a` int)'))->toBe('CREATE TABLE `t` (`a` int)');
});

test('the update state reads only an in-progress update with the same id', function () {
    $state = app(UpdateState::class);
    expect($state->inProgress('u-8'))->toBeFalse();

    File::ensureDirectoryExists(storage_path('app/updates'));
    File::put($state->path(), 'not json');
    expect($state->read())->toBeNull()->and($state->inProgress('u-8'))->toBeFalse();

    foreach (UpdateState::IN_PROGRESS as $phase) {
        startUpdate('u-8', $phase);
        expect($state->inProgress('u-8'))->toBeTrue();
    }
});
