<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/*
 * An enabled plugin whose folder is gone is disabled while KomaEngine starts.
 * Disabling tells queue workers to restart and drops a cached routes file,
 * without calling Artisan: an Artisan call while the application is still
 * starting built the command list before KomaEngine's own commands were
 * loaded, so that one run had none (found by the Premium Chapters smoke,
 * moving a site off an old plugins/ copy).
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->plugins = sys_get_temp_dir().'/koma-missing-plugin-'.bin2hex(random_bytes(6));
    File::copyDirectory(base_path('tests/Fixtures/plugins/margin-note'), $this->plugins.'/margin-note');
    $this->priorPlugins = config('koma.paths.plugins');
    config(['koma.paths.plugins' => $this->plugins]);
    app()->forgetInstance(PluginManager::class);
    $this->routes = app()->getCachedRoutesPath();
});

afterEach(function () {
    config(['koma.paths.plugins' => $this->priorPlugins]);
    app()->forgetInstance(PluginManager::class);
    File::deleteDirectory($this->plugins);
    File::delete($this->routes);
    app()->forgetInstance('routes.cached');
});

test('a plugin whose folder is gone is disabled at startup without calling Artisan', function () {
    expect(app(PluginManager::class)->enable('margin-note'))->toBeTrue();
    Cache::forget('illuminate:queue:restart');
    File::put($this->routes, "<?php\n");
    // Laravel answers routesAreCached() once per process.
    app()->instance('routes.cached', true);
    File::deleteDirectory($this->plugins.'/margin-note');

    Artisan::spy();
    app()->forgetInstance(PluginManager::class);
    $plugins = app(PluginManager::class);
    $plugins->boot();

    Artisan::shouldNotHaveReceived('call');
    expect($plugins->isEnabled('margin-note'))->toBeFalse()
        ->and(app(Settings::class)->get('enabled_plugins'))->not->toContain('margin-note')
        ->and($plugins->failures()['margin-note']['message'] ?? null)->toBe('The plugin manifest could not be found.')
        ->and(Cache::get('illuminate:queue:restart'))->toBeInt()
        ->and(File::exists($this->routes))->toBeFalse();
});
