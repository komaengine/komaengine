<?php

use App\Engine\Settings\Settings;
use App\Engine\Updates\CoreUpdateException;
use App\Engine\Updates\TableChecksum;
use App\Engine\Updates\UpdateState;
use App\Models\SeriesArchiveImport;
use App\Models\User;
use App\Notifications\AdminNotice;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\CoreUpdateSite;
use Tests\Support\CoreUpdateSwitchFixture;

/*
 * The switch, finish, and rollback on a temporary app-shaped tree, with
 * real renames, a real in-tree SQLite database (migrated like a site), and
 * real file-based maintenance (Tests\Support\CoreUpdateSwitchFixture).
 */

/** A state file that throws instead of journaling one chosen step. */
class FailingUpdateState extends UpdateState
{
    public function __construct(private ?string $failAt = null) {}

    public function record(array $state, string $step, ?string $phase = null, array $changes = [], ?string $note = null): array
    {
        if ($step === $this->failAt) {
            $this->failAt = null;

            throw new CoreUpdateException("Injected failure before {$step}.");
        }

        return parent::record($state, $step, $phase, $changes, $note);
    }
}

beforeEach(fn () => CoreUpdateSwitchFixture::setUp($this));

afterEach(fn () => CoreUpdateSwitchFixture::tearDown($this));

function switchState(): array
{
    return app(UpdateState::class)->read();
}

function switchSteps(): array
{
    return array_column(switchState()['journal'], 'step');
}

function maintenanceOn(): bool
{
    return app(MaintenanceMode::class)->active();
}

test('the switch moves the site onto the staged tree and the next run finishes it', function () {
    Notification::fake();
    app(Settings::class)->set('notify_core_update', true);
    app(Settings::class)->set('admin_email', 'owner@example.test');
    $this->liveData = TableChecksum::sqlite(DB::connection()->getPdo());

    expect(($this->updater)()->run())->toBe('Switched to 1.3.1; the next run finishes the update.')
        ->and($this->ended)->toBe(1);

    $state = switchState();
    expect($state['phase'])->toBe('switching')
        ->and(array_slice(switchSteps(), 9))->toBe(['switching', 'checked_again', 'queue_restart', 'maintenance_on', 'snapshot',
            'snapshot_taken', 'carrying', 'carried', 'moving_storage', 'storage_moved', 'moving_database', 'database_moved',
            'renaming_site', 'renaming_new', 'switched'])
        ->and($this->commands)->toBe(['queue:restart'])
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.1')
        ->and(trim(File::get($this->previous.'/VERSION')))->toBe('1.3.0')
        ->and(file_exists($this->next))->toBeFalse()
        ->and(file_exists($this->previous.'/storage'))->toBeFalse()
        ->and(file_exists($this->previous.'/database/database.sqlite'))->toBeFalse()
        ->and(File::get($this->site.'/storage/app/private/marker.txt'))->toBe('uploaded media and private files')
        ->and(File::get($this->site.'/.env'))->toBe("APP_KEY=base64:fixture\n")
        ->and(fileperms($this->site.'/.env') & 0777)->toBe(0600)
        ->and(File::get($this->site.'/public/robots.txt'))->toBe("User-agent: *\n")
        ->and(File::get($this->site.'/.user.ini'))->toBe("memory_limit=512M\n")
        ->and(is_file($this->site.'/plugins/my-plugin/src/Plugin.php'))->toBeTrue()
        ->and(readlink($this->site.'/public/my-plugin-assets'))->toBe('../plugins/my-plugin')
        ->and(File::get($this->site.'/public/.htaccess'))->toBe("RewriteEngine On\nOptions -Indexes\n\n".CoreUpdateSite::cpanelBlock())
        ->and(maintenanceOn())->toBeTrue()
        ->and(json_decode(File::get(storage_path('framework/down')), true)['secret'])->toBe($state['bypass_secret'])
        ->and(is_file(storage_path("app/updates/{$state['id']}/snapshot.json")))->toBeTrue()
        ->and(TableChecksum::sqlite(DB::connection()->getPdo()))->toBe($this->liveData);

    expect(($this->updater)()->run())->toBe('Updated to 1.3.1.');

    expect(switchState())->toMatchArray(['phase' => 'done', 'bypass_secret' => null, 'error' => null])
        ->and(array_slice(switchSteps(), -7))->toBe(['finishing', 'clearing_caches', 'linking_storage', 'migrating', 'protecting_media', 'checking', 'done'])
        ->and($this->commands)->toBe(['queue:restart', 'optimize:clear', 'storage:link', 'migrate', 'koma:media:protect', 'koma:doctor'])
        ->and(maintenanceOn())->toBeFalse()
        ->and(Schema::hasTable('from_new_version'))->toBeTrue()
        ->and(file_exists(app(UpdateState::class)->path()))->toBeFalse()
        ->and(is_file(app(UpdateState::class)->lastPath()))->toBeTrue()
        ->and(($this->updater)()->run())->toBeNull();
    Notification::assertSentOnDemand(AdminNotice::class, fn (AdminNotice $notice) => $notice->subject === 'Updated to 1.3.1');
});

test('a migration that fails rolls back to the snapshot, and the old code reports it', function () {
    Notification::fake();
    app(Settings::class)->set('notify_core_update', true);
    app(Settings::class)->set('admin_email', 'owner@example.test');
    $this->liveData = TableChecksum::sqlite(DB::connection()->getPdo());
    $this->migration = function () {
        Schema::create('from_new_version', fn (Blueprint $table) => $table->id());
        app(Settings::class)->set('site_title', 'Half migrated');

        throw new RuntimeException('SQLSTATE[HY000]: the new migration broke');
    };
    ($this->updater)()->run();

    expect(($this->updater)()->run())->toBe('The update to 1.3.1 failed and was rolled back: SQLSTATE[HY000]: the new migration broke')
        ->and($this->ended)->toBe(2);

    expect(switchState())->toMatchArray(['phase' => 'rolled_back', 'reported' => false, 'error' => 'SQLSTATE[HY000]: the new migration broke'])
        ->and(array_slice(switchSteps(), -12))->toBe(['finishing', 'clearing_caches', 'linking_storage', 'migrating', 'rolling_back',
            'restoring_database', 'database_restored', 'returning_storage', 'returning_database', 'renaming_failed', 'renaming_previous',
            'rolled_back'])
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.0')
        ->and(trim(File::get($this->failed.'/VERSION')))->toBe('1.3.1')
        ->and(file_exists($this->previous))->toBeFalse()
        ->and(file_exists($this->failed.'/storage'))->toBeFalse()
        ->and(CoreUpdateSite::hashes($this->site, ['storage', 'database']))->toBe($this->liveTree)
        ->and(File::get($this->site.'/storage/app/private/marker.txt'))->toBe('uploaded media and private files')
        ->and(TableChecksum::sqlite(DB::connection()->getPdo()))->toBe($this->liveData)
        ->and(Schema::hasTable('from_new_version'))->toBeFalse()
        ->and(maintenanceOn())->toBeTrue();
    Notification::assertNothingSent();

    expect(($this->updater)()->run())->toBe('The update to 1.3.1 failed and was rolled back: SQLSTATE[HY000]: the new migration broke');

    expect(switchState())->toMatchArray(['phase' => 'rolled_back', 'reported' => true, 'bypass_secret' => null])
        ->and(last(switchState()['journal']))->toMatchArray(['step' => 'reported', 'note' => 'The operational doctor passes on 1.3.0; maintenance is off.'])
        ->and(maintenanceOn())->toBeFalse()
        ->and(($this->updater)()->run())->toBeNull();
    Notification::assertSentOnDemand(AdminNotice::class,
        fn (AdminNotice $notice) => $notice->subject === 'The update to 1.3.1 failed and was rolled back'
            && str_contains($notice->lines[0], 'SQLSTATE[HY000]: the new migration broke'));
});

test('a doctor that fails after migrating rolls back with the database restored', function () {
    $this->doctor = 1;
    ($this->updater)()->run();

    expect(($this->updater)()->run())->toBe('The update to 1.3.1 failed and was rolled back: The operational doctor fails after the update: storage.')
        ->and(switchSteps())->toContain('checking', 'restoring_database', 'database_restored')
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.0')
        ->and(Schema::hasTable('from_new_version'))->toBeFalse()
        ->and(TableChecksum::sqlite(DB::connection()->getPdo()))->toBe($this->liveData);
});

test('a finish that fails before migrating rolls back without touching the database', function () {
    $this->updater = (function () {
        $updater = $this->updater;

        return fn (?UpdateState $state = null) => $updater($state)->useCommands(function (string $command) {
            $this->commands[] = $command;

            return $command === 'storage:link' ? [1, "symlink(): File exists\n"] : [0, ''];
        });
    })->call($this);
    ($this->updater)()->run();

    expect(($this->updater)()->run())->toBe('The update to 1.3.1 failed and was rolled back: php artisan storage:link failed (exit 1): symlink(): File exists')
        ->and(switchSteps())->not->toContain('migrating')
        ->and(switchSteps())->not->toContain('restoring_database')
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.0');
});

test('a switch that fails at any step is undone and the site is left as it was', function (string $step) {
    $updater = ($this->updater)(new FailingUpdateState($step));

    expect($updater->run())->toBe("The update to 1.3.1 failed before the switch: Injected failure before {$step}.")
        ->and($this->ended)->toBe(0);

    expect(switchState())->toMatchArray(['phase' => 'failed', 'error' => "Injected failure before {$step}.", 'bypass_secret' => null])
        ->and(last(switchSteps()))->toBe('failed')
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.0')
        ->and(CoreUpdateSite::hashes($this->site, ['storage', 'database']))->toBe($this->liveTree)
        ->and(File::get($this->site.'/storage/app/private/marker.txt'))->toBe('uploaded media and private files')
        ->and(TableChecksum::sqlite(DB::connection()->getPdo()))->toBe($this->liveData)
        ->and(file_exists($this->next))->toBeFalse()
        ->and(file_exists($this->previous))->toBeFalse()
        ->and(maintenanceOn())->toBeFalse();
})->with(['checked_again', 'queue_restart', 'maintenance_on', 'snapshot', 'snapshot_taken', 'carrying', 'carried', 'moving_storage',
    'storage_moved', 'moving_database', 'database_moved', 'renaming_site', 'renaming_new', 'switched']);

test('the switch is refused while an archive import is running or waiting', function () {
    SeriesArchiveImport::query()->forceCreate(['id' => (string) Str::uuid(), 'user_id' => User::factory()->create()->id,
        'source_name' => 'one.koma.zip', 'status' => SeriesArchiveImport::STATUS_QUEUED]);

    expect(($this->updater)()->run())->toBe('The update to 1.3.1 failed before the switch: This site cannot update itself now: 1 archive import is running or waiting.')
        ->and(switchSteps())->not->toContain('maintenance_on')
        ->and($this->commands)->toBe([])
        ->and(maintenanceOn())->toBeFalse()
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.0');
});

test('a folder already named like the previous version stops the switch before anything changes', function () {
    File::ensureDirectoryExists($this->previous);

    expect(($this->updater)()->run())->toContain("A folder named {$this->previous} already exists beside the site.")
        ->and(is_dir($this->previous))->toBeTrue()
        ->and(maintenanceOn())->toBeFalse();
});

test('a rollback that stopped is left for recovery by hand', function () {
    $state = app(UpdateState::class);
    $state->record($state->record($state->read(), 'rolling_back', 'rolling_back'), 'rollback_stopped');

    expect(($this->updater)()->run())->toBe('The update to 1.3.1 stopped while rolling back. See "Finish or undo an update by hand" in the recovery guide.')
        ->and(last(switchSteps()))->toBe('rollback_stopped');
});
