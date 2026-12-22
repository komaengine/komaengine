<?php

use App\Engine\Health\Heartbeats;
use App\Engine\Settings\Settings;
use App\Engine\Updates\CliFacts;
use App\Engine\Updates\CoreUpdateEligibility;
use App\Engine\Updates\CoreUpdateFeed;
use App\Engine\Updates\CoreUpdater;
use App\Engine\Updates\UpdateCheck;
use App\Engine\Updates\UpdateProgress;
use App\Engine\Updates\UpdateState;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\Updates;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Support\Buckets;
use Tests\Support\CoreUpdateSite;
use Tests\Support\SignedDirectory;

/*
 * C6 and C8: the Updates page on an eligible flat-file site with a verified
 * 1.3.1 manifest: its status, the update button and confirmation, problems
 * surfaced, the progress panel, a finished update's notice, the history,
 * and the wording. The website's facts are the fixture's, not this test
 * process's.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create(['name' => 'Ada']);
    $this->admin->assignRole('Administrator');

    $this->base = sys_get_temp_dir().'/koma-updates-page-'.bin2hex(random_bytes(6));
    $this->priorStorage = storage_path();
    app()->useStoragePath($this->base.'/storage');
    File::ensureDirectoryExists(storage_path('app'));
    CoreUpdateSite::install($this->base.'/site');

    config(['koma.version' => '1.3.0', 'koma.runtime' => 'standard', 'koma.updates.self_update_allowed' => true,
        'koma.updates.allowed' => true, 'koma.release.metadata_path' => $this->base.'/site/KOMA-BUILD-METADATA.txt']);
    app(Heartbeats::class)->recordSchedulerRun();
    [$web, $cli] = CoreUpdateSite::facts();
    Cache::forever(CoreUpdateEligibility::WEB_FACTS_KEY, $web);
    Cache::forever(CliFacts::CACHE_KEY, $cli);

    // The page records the website's facts; keep the fixture's instead.
    app()->bind(CoreUpdateEligibility::class, fn ($app) => new class($app->make(CliFacts::class), $app->make(CoreUpdateFeed::class), $app->make(Heartbeats::class), $app->make(Repository::class)) extends CoreUpdateEligibility
    {
        public function recordWebFacts(): array
        {
            return $this->storedWebFacts();
        }
    });

    $this->directory = new SignedDirectory($this->base.'/signed');
    CoreUpdateSite::publish($this->directory, $this->base);
    app(CoreUpdateFeed::class)->refresh();
});

afterEach(function () {
    app()->useStoragePath($this->priorStorage);
    File::deleteDirectory($this->base);
});

/** Save an update's state as the updater would. */
function pageState(string $phase, array $steps, array $more = []): array
{
    $state = array_replace([
        'id' => '20261130-090000-1.3.1', 'from' => '1.3.0', 'to' => '1.3.1', 'phase' => $phase, 'requested_by' => 'Ada (user 1)',
        'requested_at' => '2026-11-30T09:00:00Z', 'error' => null, 'previous' => '/srv/site.previous-1.3.0',
        'journal' => array_map(fn (string $step) => ['step' => $step, 'at' => '2026-11-30T09:01:00Z'], $steps),
    ], $more);
    app(UpdateState::class)->write($state);

    return $state;
}

test('an administrator confirms the update, which requests it and lets them through maintenance', function () {
    $page = Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="current-version">1.3.0<')
        ->assertSeeHtml('data-testid="update-status" data-status="available"')
        ->assertSee('KomaEngine 1.3.1 is available.')
        ->assertSee('If 1.3.1 fails its checks, KomaEngine rolls back to 1.3.0 and restores the database.')
        ->assertSeeHtml('data-testid="update-now"')
        ->assertDontSeeHtml('data-testid="update-problems"')
        ->assertDontSeeHtml('data-testid="update-confirm"')
        ->call('confirmUpdate')
        ->assertSeeHtml('data-testid="update-confirm"')
        ->assertSee('Update to 1.3.1?')
        ->assertSee('This site goes from 1.3.0 to 1.3.1.')
        ->assertSee('For a few minutes the site is in maintenance')
        ->assertSee('That copy is not a backup.')
        ->assertSee('php artisan koma:site-backup:create')
        ->assertSeeHtml('/install/shared-hosting.md#update-and-rollback')
        ->call('updateNow')
        ->assertSee('The update to 1.3.1 is requested. This page follows it.')
        ->assertDontSeeHtml('data-testid="update-confirm"')
        ->assertDontSeeHtml('data-testid="update-status"')
        ->assertSeeHtml('data-testid="update-progress" data-phase="requested"')
        ->assertSeeHtml('wire:poll.3s')
        ->assertSee('Update to 1.3.1 requested')
        ->assertSee('Cancel the update')
        ->assertDontSeeHtml('data-testid="update-now"');

    $state = app(UpdateState::class)->current();
    expect($state)->toMatchArray(['phase' => 'requested', 'from' => '1.3.0', 'to' => '1.3.1', 'requested_by' => 'Ada (user '.$this->admin->id.')'])
        ->and($state['bypass_secret'])->toMatch('/\A[0-9a-f]{32}\z/')
        ->and(Cookie::hasQueued('laravel_maintenance'))->toBeTrue()
        ->and(MaintenanceModeBypassCookie::isValid(Cookie::queued('laravel_maintenance')->getValue(), $state['bypass_secret']))->toBeTrue()
        ->and(app(EncryptCookies::class)->isDisabled('laravel_maintenance'))->toBeTrue();

    // Cancelling is the administrator's own doing: the screen says so, the
    // history keeps it, and no notice stays at the top.
    $page->call('cancelUpdate')
        ->assertSee('The update to 1.3.1 is cancelled; what it downloaded and unpacked is deleted.')
        ->assertDontSeeHtml('data-testid="update-progress"')
        ->assertDontSeeHtml('data-testid="update-outcome"')
        ->assertDontSeeHtml('wire:poll.3s')
        ->assertSeeHtml('data-testid="update-history-entry" data-phase="cancelled"')
        ->assertSeeHtml('data-testid="update-now"');

    expect(app(UpdateState::class)->current())->toBeNull()
        ->and(app(UpdateState::class)->read())->toMatchArray(['phase' => 'cancelled', 'bypass_secret' => null]);
});

test('on a bucket site the confirmation says the backup downloads the bucket media and the update leaves it alone', function () {
    $bucketWording = "This site's media is in a bucket, which the update does not touch.";
    Livewire::actingAs($this->admin)->test(Updates::class)
        ->call('confirmUpdate')
        ->assertSee('That copy is not a backup.')
        ->assertDontSee($bucketWording, false);

    Buckets::useMedia([
        'MEDIA_DISK_DRIVER' => 's3', 'MEDIA_S3_BUCKET' => 'koma-media', 'MEDIA_S3_REGION' => 'auto',
        'MEDIA_S3_ENDPOINT' => 'https://storage.example.test', 'MEDIA_S3_ACCESS_KEY_ID' => 'koma-test-access-key',
        'MEDIA_S3_SECRET_ACCESS_KEY' => 'koma-test-secret-value', 'MEDIA_S3_PATH_STYLE' => true, 'MEDIA_S3_PREFIX' => 'sites/koma',
    ]);

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->call('confirmUpdate')
        ->assertSee('That copy is not a backup.')
        ->assertSee('php artisan koma:site-backup:create')
        ->assertSee($bucketWording, false)
        ->assertSee('The full-site backup downloads all of it to this server,')
        ->assertSee('a provider that charges for downloads bills for it.')
        ->assertDontSee('koma-test-secret-value')
        ->assertDontSee('storage.example.test');
});

test('only an administrator can start, cancel, or dismiss an update', function () {
    $editor = User::factory()->create();
    $editor->assignRole('Editor');

    foreach (['confirmUpdate', 'updateNow', 'cancelUpdate', 'dismissOutcome'] as $action) {
        Livewire::actingAs($editor)->test(Updates::class)->call($action)->assertForbidden();
    }

    // manage_settings alone is not enough (D12).
    Role::findOrCreate('Settings keeper', 'web')->givePermissionTo('manage_settings');
    $keeper = User::factory()->create();
    $keeper->assignRole('Settings keeper');

    Livewire::actingAs($keeper)->test(Updates::class)
        ->assertSeeHtml('data-testid="update-status" data-status="admin-only"')
        ->assertDontSeeHtml('data-testid="update-now"')
        ->assertSee('Only an administrator can start an update.')
        ->call('updateNow')->assertForbidden();

    expect(app(UpdateState::class)->read())->toBeNull();
});

test('a failing check is surfaced with its fix, hides the update button, and a request is refused anyway', function () {
    $this->travel(10)->minutes();

    $page = Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="update-status" data-status="blocked"')
        ->assertSee('KomaEngine 1.3.1 is available.')
        ->assertSee('This site cannot install it until this is fixed:')
        ->assertSeeHtml('data-testid="check-scheduler" data-ok="false"')
        ->assertSee('Fix:')
        ->assertSee('Or update by hand')
        ->assertDontSeeHtml('data-testid="update-now"');

    // The box lists only what fails; the rest wait behind "Show".
    $html = $page->html();
    $problems = substr($html, strpos($html, 'data-testid="update-problems"'), strpos($html, 'data-testid="all-checks"') - strpos($html, 'data-testid="update-problems"'));
    expect($problems)->toContain('data-ok="false"')->not->toContain('data-ok="true"')
        ->and(substr($html, strpos($html, 'data-testid="all-checks"')))->toContain('data-testid="check-cron" data-ok="true"');

    $page->call('updateNow')
        ->assertSee('This site cannot update itself now: The scheduler has not run since 10 minutes ago.');

    expect(app(UpdateState::class)->read())->toBeNull();
});

test('a failing check is surfaced even when the site is up to date', function () {
    $this->directory->publishUpdate(['version' => '1.3.0']);
    app(CoreUpdateFeed::class)->refresh();
    $this->travel(10)->minutes();

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="update-status" data-status="latest"')
        ->assertSee('You have the latest version of KomaEngine.')
        ->assertSeeHtml('data-testid="update-problems"')
        ->assertSee('This site cannot update itself until this is fixed:')
        ->assertSeeHtml('data-testid="check-scheduler" data-ok="false"');
});

test('KOMA_SELF_UPDATE=false hides the update button and refuses a request', function () {
    config(['koma.updates.self_update_allowed' => false]);

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="check-self_update" data-ok="false"')
        ->assertDontSeeHtml('data-testid="update-now"')
        ->call('updateNow')
        ->assertSee('This site cannot update itself now: One-click updates are turned off');

    expect(app(UpdateState::class)->read())->toBeNull();
});

test('without a newer verified release the page says the site has the latest version', function () {
    $this->directory->publishUpdate(['version' => '1.3.0']);
    app(CoreUpdateFeed::class)->refresh();

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="update-status" data-status="latest"')
        ->assertSee('You have the latest version of KomaEngine.')
        ->assertSee('Last checked '.now()->utc()->format('F j, Y'))
        ->assertSee('Check again')
        ->assertDontSeeHtml('data-testid="update-now"')
        ->assertDontSeeHtml('data-testid="update-problems"')
        ->assertSee('one-click update checks pass')
        ->assertDontSeeHtml('data-testid="extension-updates"');
});

test('Docker installs see the pull and rebuild commands and no update button', function () {
    config(['koma.runtime' => 'docker-compose']);

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="update-status" data-status="docker"')
        ->assertDontSeeHtml('data-testid="update-now"')
        ->assertDontSeeHtml('data-testid="update-problems"')
        ->assertSee('Docker installs update by pulling the new image or rebuilding it:')
        ->assertSee('KOMA_APP_IMAGE=ghcr.io/komaengine/komaengine:1.3.1')
        ->assertSee('docker compose --env-file ../koma.docker.env pull')
        ->assertSee('docker compose --env-file ../koma.docker.env up -d --no-build --wait')
        ->assertSee('Or, building from source: check out v1.3.1, then')
        ->assertSee('docker compose --env-file ../koma.docker.env up -d --build --wait');
});

test('the progress panel says where an update under way is, in plain words and a progress bar', function (string $phase, array $steps, array $more, array $see, int $percent) {
    pageState($phase, $steps, $more);
    $rollingBack = in_array($phase, ['rolling_back', 'rolled_back'], true);
    $page = Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="update-progress" data-phase="'.$phase.'"')
        ->assertSeeHtml('wire:poll.3s')
        ->assertSeeHtml('data-testid="update-progress-bar" data-rolling-back="'.($rollingBack ? 'true' : 'false').'"')
        ->assertSeeHtml('role="progressbar"')
        ->assertSeeHtml('aria-valuenow="'.$percent.'"')
        ->assertSeeHtml('style="width: '.max(6, $percent).'%"')
        ->assertDontSee('Show steps')
        ->assertDontSeeHtml('data-testid="update-progress-steps"')
        ->assertDontSeeHtml('data-testid="update-status"')
        ->assertDontSeeHtml('data-testid="update-outcome"');

    foreach ($see as $text) {
        $page->assertSee($text);
    }

    in_array($phase, ['requested', 'staged'], true) ? $page->assertSee('Cancel the update') : $page->assertDontSee('Cancel the update');
    // The bar's stripes move while the updater works, and stop once rolling back has stopped.
    end($steps) === 'rollback_stopped' ? $page->assertDontSeeHtml('koma-progress-working') : $page->assertSeeHtml('koma-progress-working');
})->with([
    'requested' => ['requested', ['requested'], [], ['Update to 1.3.1 requested', 'The scheduler starts it within a minute.', 'Current step:', 'Update requested'], 0],
    'staging' => ['staging', ['requested', 'staging', 'checked', 'downloaded'], [], ['Getting 1.3.1 ready', 'The site keeps running.', 'Downloaded the release and checked its signed fingerprint'], 10],
    'staged' => ['staged', ['requested', 'staging', 'verified', 'planned', 'staged'], [], ['1.3.1 is ready', 'You can still cancel.', 'Ready to switch'], 27],
    'switching' => ['switching', ['staged', 'switching', 'checked_again', 'queue_restart', 'maintenance_on', 'snapshot'], [], ['Switching to 1.3.1', 'The site is in maintenance; you can still see it.', 'Copying the database'], 43],
    'switched' => ['switching', ['switching', 'renaming_site', 'renaming_new', 'switched'], [], ['Finishing the update to 1.3.1', 'The new version is in place'], 77],
    'finishing' => ['finishing', ['switched', 'finishing', 'clearing_caches', 'linking_storage', 'migrating'], [], ['Finishing the update to 1.3.1', 'Maintenance ends when it passes.', 'Updating the database'], 90],
    'resumed' => ['finishing', ['finishing', 'migrating', 'resumed', 'migrating'], [], ['Finishing the update to 1.3.1', 'Updating the database'], 90],
    'rolling back' => ['rolling_back', ['migrating', 'rolling_back', 'restoring_database'], ['error' => 'The new migration broke.'], ['Rolling back to 1.3.0', '1.3.1 did not pass its checks', 'The new migration broke.', 'Putting the database copy back'], 13],
    'rollback stopped' => ['rolling_back', ['rolling_back', 'returning_storage', 'rollback_stopped'], ['error' => 'Rolling back then stopped.'], ['Rolling back stopped', 'Finish or undo an update by hand', 'Rolling back stopped; the site stays in maintenance'], 38],
    'rolled back, not reported' => ['rolled_back', ['renaming_previous', 'rolled_back'], ['reported' => false, 'error' => 'The new migration broke.'], ['Back on 1.3.0', 'it checks the site and ends maintenance', 'The previous version is back'], 88],
]);

test('the progress bar follows every step the updater journals, in its order', function () {
    $named = array_keys((new ReflectionClassConstant(UpdateProgress::class, 'STEPS'))->getValue());
    $forward = [...(new ReflectionClassConstant(UpdateProgress::class, 'STAGE_STEPS'))->getValue(),
        ...CoreUpdater::SWITCH_STEPS, ...CoreUpdater::FINISH_STEPS, 'done'];
    $back = [...CoreUpdater::ROLLBACK_STEPS, 'reported'];
    // Not on either path: notes on a run, and the ends that leave the panel.
    $elsewhere = ['resumed', 'cancelled', 'failed', 'rolled_back_by_guard', 'rollback_stopped'];

    expect(array_values(array_diff($named, $forward, $back, $elsewhere)))->toBe([])
        ->and(array_values(array_diff([...$forward, ...$back], $named)))->toBe([]);

    $percent = fn (array $steps, string $phase = 'switching') => UpdateProgress::progress(['phase' => $phase,
        'journal' => array_map(fn (string $step) => ['step' => $step], $steps)])['percent'];

    expect($percent([]))->toBe(0)
        ->and($percent(['requested', 'staging', 'staged', 'switching']))->toBe(30)
        // A resumed run goes back over a step; the bar does not go back with it.
        ->and($percent(['switching', 'carried', 'resumed', 'carrying']))->toBe(53)
        ->and($percent([...$forward], 'finishing'))->toBe(100)
        ->and($percent(['switched', 'rolling_back', 'renaming_previous', 'rolled_back_by_guard'], 'rolled_back'))->toBe(88)
        ->and($percent([...$back], 'rolled_back'))->toBe(100);
});

test('the page rides out unanswered checks during an update and reloads once it ends on a new version', function () {
    // Under way: unanswered checks are said on the page, and it does not reload for the version yet.
    pageState('switching', ['switching', 'maintenance_on']);

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertDontSeeHtml('data-testid="page-version"')
        ->assertSeeHtml('$wire.$interceptRequest(')
        ->assertSeeHtml('response.status !== 503 && ++this.missed >= 10')
        ->assertSeeHtml('data-testid="update-progress-unanswered"')
        ->assertSee('The site did not answer the last check, which can happen while it switches versions. This page keeps checking.');

    // Ended: the marker with the version the page now runs appears, and reloads a page loaded with another.
    pageState('done', ['checking', 'done']);

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('wire:key="koma-version-1.3.0" data-testid="page-version" data-version="1.3.0"')
        ->assertSeeHtml('document.documentElement.dataset.komaVersion !== $el.dataset.version')
        ->assertSeeHtml('sessionStorage.getItem(\'koma-reloaded-for\') !== $el.dataset.version')
        ->assertDontSeeHtml('$wire.$interceptRequest(');

    // The admin layout stamps the version the page was loaded with, so a fresh page does not reload.
    $this->actingAs($this->admin)->get(route('admin.updates'))
        ->assertOk()
        ->assertSee('data-koma-version="1.3.0"', false)
        ->assertSee('data-version="1.3.0"', false);
});

test('a finished update stays at the top with its reason and steps until dismissed', function (string $phase, array $steps, array $more, string $role, array $see) {
    pageState($phase, $steps, $more);
    $page = Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="update-outcome" data-phase="'.$phase.'"')
        ->assertSeeHtml('role="'.$role.'" data-testid="update-outcome"')
        ->assertSee('Show steps')
        ->assertDontSeeHtml('wire:poll.3s')
        ->assertDontSeeHtml('data-testid="update-progress"')
        ->assertSeeHtml('data-testid="update-status"');

    foreach ($see as $text) {
        $page->assertSee($text);
    }

    $page->call('dismissOutcome')
        ->assertDontSeeHtml('data-testid="update-outcome"')
        ->assertSeeHtml('data-testid="update-history-entry" data-phase="'.$phase.'"');
    Livewire::actingAs($this->admin)->test(Updates::class)->assertDontSeeHtml('data-testid="update-outcome"');

    // The next update to end is shown again.
    pageState($phase, $steps, ['id' => '20261130-100000-1.3.1'] + $more);
    Livewire::actingAs($this->admin)->test(Updates::class)->assertSeeHtml('data-testid="update-outcome" data-phase="'.$phase.'"');
})->with([
    'rolled back' => ['rolled_back', ['rolled_back', 'reported'], ['reported' => true, 'error' => 'The new migration broke.', 'failed' => '/srv/site.failed-1.3.1'], 'alert',
        ['The update to 1.3.1 was rolled back', 'This site runs 1.3.0 again.', 'The new migration broke.', 'site.failed-1.3.1', 'Maintenance is off; the previous version runs again']],
    'rolled back by the guard' => ['rolled_back', ['switched', 'rolling_back', 'renaming_previous', 'rolled_back_by_guard', 'reported'], ['reported' => true, 'error' => '1.3.1 could not start: Uncaught RuntimeException'], 'alert',
        ['The update to 1.3.1 was rolled back', '1.3.1 could not start', 'The previous version is back: the new one could not start']],
    'done' => ['done', ['checking', 'done'], [], 'status',
        ['Updated to 1.3.1', 'This site was updated from 1.3.0.', 'site.previous-1.3.0', 'until December 14, 2026, and after that until a later update succeeds.', 'Done, and maintenance is off']],
    'failed' => ['failed', ['staging', 'checked', 'failed'], ['error' => 'The download did not match its signed SHA-256.'], 'alert',
        ['The update to 1.3.1 did not go ahead', 'The download did not match its signed SHA-256.', 'Stopped, and everything was put back']],
]);

test('the history lists the ten most recent updates, newest first, each with its steps', function () {
    $state = app(UpdateState::class);

    foreach (range(1, 12) as $day) {
        $id = sprintf('202611%02d-030000-1.3.%d', $day, $day);
        File::ensureDirectoryExists($state->directory($id));
        File::put($state->directory($id).'/state.json', json_encode(['id' => $id, 'from' => '1.3.'.($day - 1), 'to' => '1.3.'.$day,
            'phase' => $day % 3 === 0 ? 'rolled_back' : 'done', 'requested_by' => 'Ada (user 1)', 'error' => $day % 3 === 0 ? "Migration {$day} broke." : null,
            'requested_at' => sprintf('2026-11-%02dT03:00:00Z', $day), 'plan' => ['files' => []], 'bypass_secret' => 'secret',
            'journal' => [['step' => 'requested', 'at' => sprintf('2026-11-%02dT03:00:00Z', $day)], ['step' => $day % 3 === 0 ? 'rolled_back' : 'done', 'at' => sprintf('2026-11-%02dT03:05:00Z', $day)]]]));
    }

    $history = $state->history();
    expect($history)->toHaveCount(10)
        ->and(array_column($history, 'to'))->toBe(['1.3.12', '1.3.11', '1.3.10', '1.3.9', '1.3.8', '1.3.7', '1.3.6', '1.3.5', '1.3.4', '1.3.3'])
        ->and($history[0])->not->toHaveKeys(['plan', 'bypass_secret']);

    $html = Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSee('Update history')
        ->assertSeeInOrder(['1.3.11 → 1.3.12', 'Rolled back', '2026-11-12 03:00 UTC', 'Migration 12 broke.', '03:05:00', '1.3.10 → 1.3.11', 'Updated'])
        ->assertDontSee('1.3.1 → 1.3.2')
        ->html();
    expect(substr_count($html, 'data-testid="update-history-entry"'))->toBe(10)
        ->and(substr_count(substr($html, strpos($html, 'data-testid="update-history"')), 'data-testid="update-steps"'))->toBe(10);
});

test('the wording names every request KomaEngine makes and leaves the update policy to the docs', function () {
    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertDontSee('never updates itself')
        ->assertDontSeeHtml('data-testid="update-notice"')
        ->assertSeeHtml('data-testid="outbound-requests"')
        ->assertSee('What checking sends')
        ->assertSee('KomaEngine contacts komaengine.com only for the requests below, and each one sends nothing about your site: no address, version, or counts.')
        ->assertSeeInOrder(['Update checks', 'Check now', 'Check again', 'and the signed directory when plugins or themes from it are installed.',
            'the manifest again, and the release ZIP it names, from komaengine.com/downloads/.', 'Add new'])
        ->assertSee('deletes its logs after 14 days.')
        // The policy is explained at komaengine.com/docs/#updates, not on this page.
        ->assertDontSeeHtml('data-testid="updating-policy"')
        ->assertDontSee('KomaEngine installs an update only when an administrator starts it')
        ->assertSee('Daily update checks are off.')
        ->assertSee('Enable update checks');
});

test('the dashboard notice offers Update now when this site can install the release', function () {
    $this->directory->served['https://komaengine.com/releases/latest.json'] = json_encode(['version' => '1.3.1', 'tag' => 'v1.3.1',
        'released' => '2026-11-26', 'release_url' => 'https://github.com/komaengine/komaengine/releases/tag/v1.3.1']);
    app(Settings::class)->set(UpdateCheck::SETTING, true);
    app(UpdateCheck::class)->runIfDue();

    Livewire::actingAs($this->admin)->test(Dashboard::class)
        ->assertSee('KomaEngine 1.3.1 is available.')
        ->assertSeeHtml('data-testid="update-notice-update-now"')
        ->assertSeeHtml(route('admin.updates').'#update-now');

    config(['koma.updates.self_update_allowed' => false]);
    Livewire::actingAs($this->admin)->test(Dashboard::class)
        ->assertSee('KomaEngine 1.3.1 is available.')
        ->assertDontSeeHtml('data-testid="update-notice-update-now"');

    config(['koma.updates.self_update_allowed' => true]);
    pageState('staged', ['requested', 'staged']);
    Livewire::actingAs($this->admin)->test(Dashboard::class)
        ->assertDontSeeHtml('data-testid="update-notice-update-now"');
});

test('Health shows the one-click update checks, with the failing ones', function () {
    $this->actingAs($this->admin)->get(route('admin.health'))
        ->assertOk()
        ->assertSeeHtml('data-testid="health-self-update" data-mode="self"')
        ->assertSee('Ready: all');

    $this->travel(10)->minutes();
    $this->actingAs($this->admin)->get(route('admin.health'))
        ->assertSeeHtml('data-testid="health-self-update" data-mode="manual"')
        ->assertSee('checks fail')
        ->assertSeeHtml('data-testid="check-scheduler" data-ok="false"')
        ->assertDontSeeHtml('data-testid="check-cron" data-ok="true"');
});

test('right after an update the page waits for cron instead of listing problems', function () {
    pageState('done', [], ['journal' => [['step' => 'checking', 'at' => now()->subMinute()->toIso8601String()], ['step' => 'done', 'at' => now()->toIso8601String()]]]);
    // The finish's optimize:clear emptied the cache that held cron's report.
    Cache::forget(CliFacts::CACHE_KEY);

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="update-outcome" data-phase="done"')
        ->assertSeeHtml('data-testid="update-waiting-cron"')
        ->assertSee('Waiting for cron:')
        ->assertSeeHtml('wire:poll.10s')
        ->assertDontSeeHtml('data-testid="update-problems"');

    // Long after an update, missing reports are a problem again.
    $this->travel(20)->minutes();
    app(Heartbeats::class)->recordSchedulerRun();
    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertDontSeeHtml('data-testid="update-waiting-cron"')
        ->assertDontSeeHtml('wire:poll.10s')
        ->assertSeeHtml('data-testid="update-problems"');
});

test('checks that wait for cron to report are counted under the cron problem, not listed', function () {
    Cache::forget(CliFacts::CACHE_KEY);

    $html = Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="update-problems"')
        ->assertSeeHtml('data-testid="check-cron" data-ok="false"')
        ->assertSeeHtml('data-testid="update-problems-waiting"')
        ->assertSee('more checks wait for cron to report.')
        ->assertDontSee('Not known yet')
        ->html();
    expect(substr_count($html, 'data-ok="false"'))->toBe(1);
});
