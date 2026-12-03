<?php

use App\Engine\Plugins\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use KomaEngine\PremiumChapters\StripeConnection;
use Stripe\Stripe;

/*
 * Premium Chapters as Community ships it from 1.3: a directory package,
 * found where a directory install puts it, never bundled.
 */

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

test('it is found where a directory install puts it, as an installed plugin', function () {
    $plugins = app(PluginManager::class);
    $module = $plugins->discover()['premium-chapters'] ?? null;

    expect($module)->not->toBeNull()
        ->and($module['source'])->toBe('installed')
        ->and(realpath($module['path']))->toBe(realpath($plugins->installedPath('premium-chapters')))
        // Never bundled: the release ships no copy among its own plugins.
        ->and(File::isDirectory($plugins->path('premium-chapters')))->toBeFalse();
});

test('its manifest meets the directory\'s rules and names this release', function () {
    $root = app(PluginManager::class)->installedPath('premium-chapters');
    $manifest = json_decode(File::get($root.'/plugin.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['slug'])->toBe(basename($root))
        ->and($manifest['version'])->toBe('1.0.0')
        ->and($manifest['requires'])->toBe(['koma' => '1.3.0', 'php' => '8.3.0'])
        ->and($manifest['name'])->toBeString()->not->toBe('')
        ->and($manifest['description'])->toBeString()
        ->and($manifest['author'])->toBe('KomaEngine')
        ->and($manifest['guards_access'])->toBeTrue()
        ->and(File::isFile($root.'/'.$manifest['entry']))->toBeTrue()
        ->and(json_decode(File::get($root.'/composer.json'), true)['license'])->toBe('MIT');
});

test('an old bundled copy shadows the installed one, so it must be removed before a directory install', function () {
    $bundled = sys_get_temp_dir().'/premium-chapters-bundled-'.bin2hex(random_bytes(6));
    File::copyDirectory(app(PluginManager::class)->installedPath('premium-chapters'), $bundled.'/premium-chapters');
    $prior = config('koma.paths.plugins');
    config(['koma.paths.plugins' => $bundled]);
    app()->forgetInstance(PluginManager::class);

    try {
        $plugins = app(PluginManager::class);
        $shadowed = collect($plugins->rejected())->firstWhere('source', 'installed');

        expect($plugins->discover()['premium-chapters']['source'])->toBe('bundled')
            ->and($shadowed['slug'] ?? null)->toBe('premium-chapters')
            ->and($shadowed['reason'] ?? null)->toStartWith('Shadowed by the bundled copy');
    } finally {
        config(['koma.paths.plugins' => $prior]);
        File::deleteDirectory($bundled);
    }
});

test('building a Stripe client turns the Stripe SDK\'s telemetry off', function () {
    Stripe::setEnableTelemetry(true);

    try {
        StripeConnection::client(PREMIUM_TEST_SECRET_KEY);

        expect(Stripe::getEnableTelemetry())->toBeFalse();
    } finally {
        Stripe::setEnableTelemetry(true);
    }
});
