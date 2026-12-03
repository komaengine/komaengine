<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use KomaEngine\PremiumChapters\PremiumChaptersPlugin;
use Stripe\StripeClient;

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    app(Settings::class)->set('installed_at', now()->toIso8601String());
});

test('a fresh install discovers the module as compatible and disabled', function () {
    $module = app(PluginManager::class)->all()['premium-chapters'] ?? null;

    expect($module)->not->toBeNull()
        ->and($module['compatible'])->toBeTrue()
        ->and($module['enabled'])->toBeFalse()
        ->and($module['issues'])->toBe([]);
});

test('the manifest declares that the module guards chapter access', function () {
    $plugins = app(PluginManager::class);

    expect($plugins->discover()['premium-chapters']['guards_access'])->toBeTrue()
        ->and($plugins->all()['premium-chapters']['guards_access'])->toBeTrue();
});

test('the module enables and boots with no failures', function () {
    expect(app(PluginManager::class)->enable('premium-chapters'))->toBeTrue();

    app()->forgetInstance(PluginManager::class);
    $plugins = app(PluginManager::class);
    $plugins->boot();

    expect($plugins->isEnabled('premium-chapters'))->toBeTrue()
        ->and($plugins->failures())->toBe([])
        ->and(class_exists(PremiumChaptersPlugin::class))->toBeTrue();
});

test('the bundled Stripe SDK loads from the module', function () {
    app(Settings::class)->set('enabled_plugins', ['premium-chapters']);
    app()->forgetInstance(PluginManager::class);
    app(PluginManager::class)->boot();

    $file = (new ReflectionClass(StripeClient::class))->getFileName();

    expect(realpath($file))->toStartWith(realpath(app(PluginManager::class)->installedPath('premium-chapters/vendor')));
});
