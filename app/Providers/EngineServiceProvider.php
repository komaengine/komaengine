<?php

namespace App\Providers;

use App\Community\AccountComments;
use App\Engine\Account\AccountSections;
use App\Engine\Admin\AdminPages;
use App\Engine\Hooks\HookManager;
use App\Engine\Plugins\PluginCapabilities;
use App\Engine\Plugins\PluginConsole;
use App\Engine\Plugins\PluginManager;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Http\Middleware\EnsurePluginEnabled;
use App\Models\User;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

/**
 * Boots the Koma "engine": the hook system, settings store, and the theme and
 * plugin managers that make the CMS extensible in the spirit of WordPress.
 */
class EngineServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(HookManager::class);
        $this->app->singleton(AdminPages::class);
        $this->app->singleton(Settings::class);
        $this->app->singleton(PluginManager::class);
        $this->app->singleton(PluginCapabilities::class);
        $this->app->singleton(PluginRoutes::class);
        $this->app->singleton(PluginConsole::class);
        $this->app->singleton(AccountSections::class, function ($app): AccountSections {
            $sections = new AccountSections($app->make(PluginManager::class));

            // Core's own section, through the same registry plugins use.
            $sections->addCore(
                'comments',
                'Your comments',
                fn (User $reader) => view('theme::partials.account-comment-list', [
                    'comments' => $app->make(AccountComments::class)->latest($reader),
                ]),
                'account.comments',
            );

            return $sections;
        });
        $this->app->singleton(ThemeManager::class);

        AliasLoader::getInstance()->alias('Hook', \App\Support\Facades\Hook::class);
    }

    public function boot(): void
    {
        // Make the active theme's views resolvable under the `theme::` namespace.
        $this->app->make(ThemeManager::class)->registerViews();

        // Load enabled plugins so they can register their hooks before requests
        // are handled. This runs in every process: web requests, queue
        // workers, the scheduler, and artisan commands, migrate included.
        $this->app->make(PluginManager::class)->boot();

        // `migrate` also runs enabled plugins' migrations. The list is read
        // when the migrator is first used, after plugins have booted, so a
        // plugin that just failed to boot is already disabled and left out.
        // One that guards access stays enabled, so its migrations still run.
        $this->callAfterResolving('migrator', function (Migrator $migrator): void {
            foreach ($this->app->make(PluginManager::class)->migrationPaths() as $path) {
                $migrator->path($path);
            }
        });

        // Plugins' own artisan commands and scheduled tasks, read when Artisan
        // starts and when the scheduler builds its list, after plugins boot.
        Artisan::starting(fn (Artisan $artisan) => $this->app->make(PluginConsole::class)->registerCommands($artisan));
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->app->make(PluginConsole::class)->registerSchedule($schedule);
        });

        // A plugin admin page's Livewire updates re-check that the plugin is
        // still enabled, as they already re-check its capability.
        Livewire::addPersistentMiddleware([EnsurePluginEnabled::class]);

        $this->registerBladeDirectives();

        $this->app->make(HookManager::class)->doAction('koma.booted');
    }

    protected function registerBladeDirectives(): void
    {
        // @themeAsset('theme.css') -> cache-busted URL to the active theme asset.
        Blade::directive('themeAsset', function (string $expression) {
            return "<?php echo e(app(\App\Engine\Themes\ThemeManager::class)->asset($expression)); ?>";
        });

        // @action('hook.name', ...$args) -> fire an action hook from a view.
        Blade::directive('action', function (string $expression) {
            return "<?php app(\App\Engine\Hooks\HookManager::class)->doAction($expression); ?>";
        });

        // @filter('hook.name', $value) -> echo a filtered value from a view.
        Blade::directive('filter', function (string $expression) {
            return "<?php echo e(app(\App\Engine\Hooks\HookManager::class)->applyFilters($expression)); ?>";
        });
    }
}
