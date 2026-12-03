<?php

use App\Engine\Settings\Settings;
use App\Engine\Updates\AutoPatchUpdates;
use App\Engine\Updates\UpdateState;
use App\Livewire\Admin\Dashboard;
use App\Models\SeriesArchiveImport;
use App\Models\User;
use App\Notifications\AdminNotice;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\CoreUpdateSwitchFixture;

/*
 * C7: how an automatic patch update tells the administrators how it ended,
 * on the switch fixture's site with the staged update marked automatic. The
 * opt-in Mail setting for updates stays off: an automatic update mails the
 * administration email anyway, and the dashboard always says so.
 */

beforeEach(function () {
    CoreUpdateSwitchFixture::setUp($this);
    Notification::fake();
    app(Settings::class)->set('admin_email', 'owner@example.test');

    $state = app(UpdateState::class);
    $state->write(['requested_by' => AutoPatchUpdates::REQUESTED_BY] + $state->read());
});

afterEach(fn () => CoreUpdateSwitchFixture::tearDown($this));

test('an automatic update that finishes mails the administrators and says so on the dashboard', function () {
    ($this->updater)()->run();
    expect(($this->updater)()->run())->toBe('Updated to 1.3.1.');

    Notification::assertSentOnDemand(AdminNotice::class, fn (AdminNotice $notice) => $notice->subject === 'Updated to 1.3.1 automatically'
        && str_contains($notice->lines[0], 'installed the patch release 1.3.1 on its own'));

    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');
    $id = app(UpdateState::class)->read()['id'];

    Livewire::actingAs($admin)->test(Dashboard::class)
        ->assertSeeHtml('data-testid="automatic-update-notice" data-phase="done"')
        ->assertSee('KomaEngine installed the patch release 1.3.1 automatically.')
        ->call('dismissAutomaticUpdate', $id)
        ->assertDontSeeHtml('data-testid="automatic-update-notice"');

    $editor = User::factory()->create();
    $editor->assignRole('Editor');
    app(Settings::class)->set(AutoPatchUpdates::SEEN_SETTING, null);
    Livewire::actingAs($editor)->test(Dashboard::class)->assertDontSeeHtml('data-testid="automatic-update-notice"');
    Livewire::actingAs($editor)->test(Dashboard::class)->call('dismissAutomaticUpdate', $id)->assertForbidden();
});

test('an automatic update that rolls back says the version is not tried again automatically', function () {
    $this->migration = function () {
        Schema::create('from_new_version', fn (Blueprint $table) => $table->id());

        throw new RuntimeException('The new migration broke.');
    };
    ($this->updater)()->run();
    ($this->updater)()->run();
    ($this->updater)()->run();

    Notification::assertSentOnDemand(AdminNotice::class, fn (AdminNotice $notice) => $notice->subject === 'The automatic update to 1.3.1 failed and was rolled back'
        && in_array('1.3.1 is not tried again automatically. Update now on the Updates page tries it once more.', $notice->lines, true));
    expect(app(AutoPatchUpdates::class)->attempted('1.3.1'))->toBeTrue();

    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');
    Livewire::actingAs($admin)->test(Dashboard::class)
        ->assertSee('The automatic update to 1.3.1 failed and was rolled back; this site runs 1.3.0.')
        ->assertSee('The new migration broke.');
});

test('an automatic update that does not go ahead mails the reason', function () {
    SeriesArchiveImport::query()->forceCreate(['id' => (string) Str::uuid(), 'user_id' => User::factory()->create()->id,
        'source_name' => 'one.koma.zip', 'status' => SeriesArchiveImport::STATUS_QUEUED]);

    expect(($this->updater)()->run())->toStartWith('The update to 1.3.1 failed before the switch:');
    Notification::assertSentOnDemand(AdminNotice::class, fn (AdminNotice $notice) => $notice->subject === 'The automatic update to 1.3.1 did not go ahead'
        && str_contains($notice->lines[0], '1 archive import is running or waiting.'));
});

test('an update an administrator asked for still mails only with the Mail setting on', function () {
    $state = app(UpdateState::class);
    $state->write(['requested_by' => 'Ada (user 1)'] + $state->read());
    ($this->updater)()->run();
    ($this->updater)()->run();

    Notification::assertNothingSent();
});
