<?php

use App\Engine\Settings\Settings;
use App\Engine\Updates\CoreUpdateFeed;
use App\Engine\Updates\TestUpdateFeed;
use App\Livewire\Admin\SystemHealth;
use App\Livewire\Admin\Updates;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\SignedDirectory;

/*
 * T1: KOMA_TEST_UPDATE_FEED, for rehearsing a one-click update on a real
 * host from a feed other than komaengine.com. Honored only outside
 * production, like KOMA_TRUST_TEST_KEYS, and said on Updates and Health.
 */

uses(RefreshDatabase::class);

const TEST_FEED = 'https://feed.example.test/koma';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    $this->priorEnvironment = app()->environment();
});

afterEach(fn () => app()->instance('env', $this->priorEnvironment));

test('outside production it stands in for komaengine.com for the feed, the manifest, and downloads', function () {
    app()->instance('env', 'staging');
    config(['koma.updates.test_feed' => TEST_FEED.'/']);
    TestUpdateFeed::apply();

    expect(TestUpdateFeed::url())->toBe(TEST_FEED.'/')
        ->and(config('koma.updates.feed_url'))->toBe(TEST_FEED.'/releases/latest.json')
        ->and(config('koma.updates.manifest_url'))->toBe(TEST_FEED.'/releases/update.json')
        ->and(config('koma.trust.hosts'))->toBe(['https://komaengine.com/', TEST_FEED.'/']);
});

test('it is ignored in production and when it is not an https address', function (string $environment, string $feed) {
    app()->instance('env', $environment);
    config(['koma.updates.test_feed' => $feed]);
    $before = [config('koma.updates.feed_url'), config('koma.updates.manifest_url'), config('koma.trust.hosts')];
    TestUpdateFeed::apply();

    expect(TestUpdateFeed::url())->toBeNull()
        ->and([config('koma.updates.feed_url'), config('koma.updates.manifest_url'), config('koma.trust.hosts')])->toBe($before);
})->with([
    'production' => ['production', TEST_FEED],
    'plain http' => ['staging', 'http://feed.example.test/'],
    'with a query' => ['staging', TEST_FEED.'?x=1'],
]);

test('a manifest from the test feed naming a ZIP under it is accepted, and the pages say so', function () {
    $directory = new SignedDirectory(sys_get_temp_dir().'/koma-test-feed-'.bin2hex(random_bytes(6)));
    $directory->publishUpdate(['version' => '1.3.1', 'min_from' => '1.0.0',
        'zip_url' => TEST_FEED.'/downloads/komaengine-20261130-120000.zip']);
    $directory->served[TEST_FEED.'/releases/update.json'] = $directory->served[SignedDirectory::UPDATE];
    $directory->served[TEST_FEED.'/releases/update.json.sig'] = $directory->served[SignedDirectory::UPDATE.'.sig'];
    unset($directory->served[SignedDirectory::UPDATE], $directory->served[SignedDirectory::UPDATE.'.sig']);

    app()->instance('env', 'staging');
    config(['koma.version' => '1.3.0', 'koma.updates.test_feed' => TEST_FEED]);
    TestUpdateFeed::apply();

    $state = app(CoreUpdateFeed::class)->refresh();
    expect($state['error'])->toBeNull()
        ->and($state['manifest']['version'])->toBe('1.3.1')
        ->and($state['manifest']['zip_url'])->toBe(TEST_FEED.'/downloads/komaengine-20261130-120000.zip');

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="updates-test-feed"')
        ->assertSee('Test mode:')
        ->assertSee('updates come from a test feed,')
        ->assertSee(TEST_FEED.'/');
    Livewire::actingAs($this->admin)->test(SystemHealth::class)
        ->assertSeeHtml('data-testid="health-test-feed"')
        ->assertSee('A test feed: '.TEST_FEED.'/');
});
