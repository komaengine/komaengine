<?php

use App\Engine\Settings\Settings;
use App\Engine\Trust\SignedDocument;
use App\Engine\Trust\TrustedKeys;
use App\Livewire\Admin\SystemHealth;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const SODIUM_WARNING = 'One-click updates and the directory need the PHP sodium extension.';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');

    $this->trustRoot = storage_path('framework/testing/trust-health-'.str()->uuid());
    File::ensureDirectoryExists($this->trustRoot.'/target');
    symlink($this->trustRoot.'/target', $this->trustRoot.'/public-storage');
    config([
        'installer.public_storage_link' => $this->trustRoot.'/public-storage',
        'installer.public_storage_target' => $this->trustRoot.'/target',
        'installer.legacy_public_media_path' => $this->trustRoot.'/legacy-media',
        'koma.trust.test_keys' => null,
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->trustRoot);
});

function fakeSodiumMissing(): void
{
    test()->partialMock(SignedDocument::class, fn ($mock) => $mock->shouldReceive('available')->andReturn(false));
}

test('with sodium loaded there is no sodium warning', function () {
    Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]);
    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect(app(SignedDocument::class)->available())->toBeTrue()
        ->and($payload['warnings'] ?? [])->not->toContain(SODIUM_WARNING);

    Livewire::actingAs($this->admin)->test(SystemHealth::class)
        ->assertDontSee(SODIUM_WARNING)
        ->assertDontSeeHtml('data-testid="health-warning"');
});

test('Health warns, without failing, when the sodium extension is missing', function () {
    $before = Livewire::actingAs($this->admin)->test(SystemHealth::class)->viewData('problems');
    fakeSodiumMissing();

    $health = Livewire::actingAs($this->admin)->test(SystemHealth::class)
        ->assertSeeHtml('data-testid="health-warning"')
        ->assertSee(SODIUM_WARNING);

    expect($health->viewData('problems'))->toBe($before + 1)
        ->and(collect($health->viewData('checks'))->pluck('ok'))->not->toContain(false);
});

test('the operational doctor warns, and stays ready, when the sodium extension is missing', function () {
    fakeSodiumMissing();

    $status = Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]);
    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($status)->toBe(0)
        ->and($payload['ready'])->toBeTrue()
        ->and($payload['warnings'])->toContain(SODIUM_WARNING);

    Artisan::call('koma:doctor', ['--mode' => 'operational']);
    expect(Artisan::output())->toContain('Warning: '.SODIUM_WARNING);
});

test('the bootstrap doctor does not raise the sodium warning', function () {
    fakeSodiumMissing();

    Artisan::call('koma:doctor', ['--mode' => 'bootstrap', '--json' => true]);
    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($payload['warnings'] ?? [])->not->toContain(SODIUM_WARNING);
});

test('the Release box says when test signing keys are trusted', function () {
    $public = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
    config(['koma.trust.test_keys' => TrustedKeys::idFor($public).':'.base64_encode($public)]);

    Livewire::actingAs($this->admin)->test(SystemHealth::class)
        ->assertSeeHtml('data-testid="health-test-keys"')
        ->assertSee('Test signing keys are trusted');
});

test('the Release box has no test-key notice without test keys or in production', function () {
    Livewire::actingAs($this->admin)->test(SystemHealth::class)
        ->assertDontSee('Test signing keys are trusted');

    $public = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
    config(['koma.trust.test_keys' => TrustedKeys::idFor($public).':'.base64_encode($public)]);
    $this->app['env'] = 'production';

    Livewire::actingAs($this->admin)->test(SystemHealth::class)
        ->assertDontSee('Test signing keys are trusted');
});
