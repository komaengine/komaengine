<?php

use App\Engine\Health\Heartbeats;
use App\Engine\Settings\Settings;
use App\Engine\Updates\AutoPatchUpdates;
use App\Engine\Updates\CliFacts;
use App\Engine\Updates\CoreUpdateEligibility;
use App\Engine\Updates\CoreUpdateFeed;
use App\Engine\Updates\UpdateCheck;
use App\Engine\Updates\UpdateState;
use App\Livewire\Admin\Updates;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\CoreUpdateSite;
use Tests\Support\SignedDirectory;

/*
 * C7: automatic patch updates on an eligible flat-file site with a verified
 * manifest, as the daily update check would leave it. The website's facts
 * are the fixture's, not this test process's.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create(['name' => 'Ada']);
    $this->admin->assignRole('Administrator');

    $this->base = sys_get_temp_dir().'/koma-auto-patch-'.bin2hex(random_bytes(6));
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
    app(Settings::class)->set(UpdateCheck::SETTING, true);
});

afterEach(function () {
    app()->useStoragePath($this->priorStorage);
    File::deleteDirectory($this->base);
});

/** An earlier update's record, as each update's folder keeps it. */
function pastUpdate(string $id, string $to, string $by, string $phase): void
{
    $state = app(UpdateState::class);
    File::ensureDirectoryExists($state->directory($id));
    File::put($state->directory($id).'/state.json', json_encode(['id' => $id, 'from' => '1.3.0', 'to' => $to, 'phase' => $phase,
        'requested_by' => $by, 'requested_at' => '2026-11-20T03:00:00Z', 'journal' => []]));
}

test('the scheduler runs it every day at 03:00 in the site\'s time zone', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'koma:auto-patch-update');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 3 * * *')
        ->and($event->timezone)->toBe(config('app.timezone'))
        ->and($event->evenInMaintenanceMode)->toBeFalse();
});

test('it is off by default and then does nothing', function () {
    expect(app(AutoPatchUpdates::class)->on())->toBeFalse()
        ->and(app(AutoPatchUpdates::class)->run())->toBeNull()
        ->and(app(UpdateState::class)->read())->toBeNull();
});

test('turned on, it requests the newer patch release as an automatic update, without fetching anything', function () {
    Http::preventStrayRequests();
    Http::fake();
    app(AutoPatchUpdates::class)->turnOn();

    expect(app(AutoPatchUpdates::class)->run())->toBe('Requested the automatic update to 1.3.1.')
        ->and(app(UpdateState::class)->current())->toMatchArray(['phase' => 'requested', 'from' => '1.3.0', 'to' => '1.3.1', 'requested_by' => 'automatic']);
    Http::assertNothingSent();

    expect(app(AutoPatchUpdates::class)->run())->toBe('1.3.1 was already tried automatically.');
});

test('a minor or major release is never requested automatically', function (string $version) {
    $this->directory->publishUpdate(['version' => $version, 'min_from' => '1.3.0']);
    app(CoreUpdateFeed::class)->refresh();
    app(AutoPatchUpdates::class)->turnOn();

    expect(app(CoreUpdateFeed::class)->manifest()['version'])->toBe($version)
        ->and(app(AutoPatchUpdates::class)->run())->toBe('No newer patch release is on offer.')
        ->and(app(UpdateState::class)->read())->toBeNull();
})->with(['1.4.0', '2.0.0']);

test('a patch release is one of the installed major.minor', function (string $candidate, string $installed, bool $patch) {
    expect(AutoPatchUpdates::isPatchOf($candidate, $installed))->toBe($patch);
})->with([
    ['1.3.1', '1.3.0', true], ['1.3.12', '1.3.9', true], ['1.3.0', '1.3.0', false], ['1.3.0', '1.3.1', false],
    ['1.4.0', '1.3.9', false], ['2.3.1', '1.3.0', false], ['1.3.1-rc.1', '1.3.0', false], ['1.3', '1.3.0', false],
]);

test('an ineligible site is skipped, not counted as an attempt, and updated once it is eligible', function () {
    app(AutoPatchUpdates::class)->turnOn();
    $this->travel(10)->minutes();

    expect(app(AutoPatchUpdates::class)->run())->toBe('This site cannot update itself now; see the checklist on Updates.')
        ->and(app(UpdateState::class)->read())->toBeNull();

    app(Heartbeats::class)->recordSchedulerRun();
    expect(app(AutoPatchUpdates::class)->run())->toBe('Requested the automatic update to 1.3.1.');
});

test('a version tried automatically waits for Update now, after which it may be tried again', function () {
    app(AutoPatchUpdates::class)->turnOn();
    pastUpdate('20261120-030000-1.3.1', '1.3.1', 'automatic', 'rolled_back');

    expect(app(AutoPatchUpdates::class)->attempted('1.3.1'))->toBeTrue()
        ->and(app(AutoPatchUpdates::class)->run())->toBe('1.3.1 was already tried automatically.')
        ->and(app(UpdateState::class)->current())->toBeNull();

    // An administrator clicked Update now for it later, and that failed too.
    pastUpdate('20261121-120000-1.3.1', '1.3.1', 'Ada (user 1)', 'failed');
    expect(app(AutoPatchUpdates::class)->run())->toBe('Requested the automatic update to 1.3.1.');
});

test('an update already under way is left alone', function () {
    app(AutoPatchUpdates::class)->turnOn();
    app(UpdateState::class)->write(['id' => '20261130-090000-1.3.1', 'from' => '1.3.0', 'to' => '1.3.1', 'phase' => 'staged',
        'requested_by' => 'Ada (user 1)', 'journal' => [['step' => 'staged', 'at' => '2026-11-30T09:00:00Z']]]);

    expect(app(AutoPatchUpdates::class)->run())->toBe('An update is already under way.');
});

test('with update checks off or KOMA_SELF_UPDATE=false it does not run', function (Closure $off) {
    app(AutoPatchUpdates::class)->turnOn();
    $off();

    expect(app(AutoPatchUpdates::class)->enabled())->toBeFalse()
        ->and(app(AutoPatchUpdates::class)->run())->toBeNull()
        ->and(app(UpdateState::class)->read())->toBeNull();
})->with([
    'checks turned off' => [fn () => app(Settings::class)->set(UpdateCheck::SETTING, false)],
    'checks off on the server' => [fn () => config(['koma.updates.allowed' => false])],
    'one-click updates off' => [fn () => config(['koma.updates.self_update_allowed' => false])],
]);

test('the Updates page offers the setting only with checks on and the site eligible', function () {
    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="auto-patches"')
        ->assertSee('Patch releases of 1.3 can install automatically at 03:00 ('.config('app.timezone').'); minor and major releases always wait for you.')
        // It sits with the daily update checks at the bottom, after the update history.
        ->assertSeeHtmlInOrder(['data-testid="update-status"', 'data-testid="update-checks"', 'Daily update checks are on.', 'data-testid="auto-patches"', 'data-testid="outbound-requests"'])
        ->assertSee('Turn on automatic patch updates')
        ->call('enableAutoPatches')
        ->assertSee('Automatic patch updates are on.')
        ->assertSee('Patch releases of 1.3 install automatically at 03:00 ('.config('app.timezone').'); minor and major releases wait for you.')
        ->assertSee('Turn off automatic patch updates');

    expect(app(AutoPatchUpdates::class)->on())->toBeTrue();

    // Turning update checks off hides it and turns it off.
    Livewire::actingAs($this->admin)->test(Updates::class)
        ->call('disableChecks')
        ->assertDontSeeHtml('data-testid="auto-patches"');
    expect(app(AutoPatchUpdates::class)->on())->toBeFalse();

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->call('enableAutoPatches')
        ->assertSee('Automatic patch updates need update checks on and every condition on the checklist to pass.');
    expect(app(AutoPatchUpdates::class)->on())->toBeFalse();
});

test('an ineligible site hides the setting, or shows it paused when it is on', function () {
    $this->travel(10)->minutes();

    Livewire::actingAs($this->admin)->test(Updates::class)->assertDontSeeHtml('data-testid="auto-patches"');

    app(AutoPatchUpdates::class)->turnOn();
    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="auto-patches-paused"')
        ->assertSee('Automatic patch updates are on, but paused: they run only while update checks are on and every check passes.')
        ->call('disableAutoPatches')
        ->assertSee('Automatic patch updates are off.');

    expect(app(AutoPatchUpdates::class)->on())->toBeFalse();
});

test('only an administrator can turn them on or off', function () {
    $editor = User::factory()->create();
    $editor->assignRole('Editor');

    Livewire::actingAs($editor)->test(Updates::class)->call('enableAutoPatches')->assertForbidden();
    Livewire::actingAs($editor)->test(Updates::class)->call('disableAutoPatches')->assertForbidden();
    expect(app(AutoPatchUpdates::class)->on())->toBeFalse();
});

test('the history names an automatic update as such', function () {
    pastUpdate('20261120-030000-1.3.1', '1.3.1', 'automatic', 'done');

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeInOrder(['1.3.0 → 1.3.1', 'Updated', '2026-11-20 03:00 UTC · Automatic']);
});
