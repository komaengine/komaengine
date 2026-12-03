<?php

namespace App\Engine\Plugins;

use App\Engine\Account\AccountSections;
use App\Engine\Admin\AdminPages;
use App\Engine\Settings\Settings;
use Closure;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use Livewire\Livewire;

/**
 * One plugin's handle on Koma beyond hooks. Get it in `register()` with
 * `Koma::plugins()->context('your-slug')`.
 *
 * Views in the plugin's `resources/views` folder are already available as
 * `your-slug::name`. Everything registered here is prefixed with the slug, so
 * names never collide with core or another plugin.
 */
final class PluginContext
{
    private ?PluginSettings $settings = null;

    public function __construct(
        private readonly string $slug,
        private readonly string $path,
        private readonly AdminPages $adminPages,
        private readonly PluginCapabilities $capabilities,
        private readonly PluginRoutes $routes,
        private readonly PluginConsole $console,
        private readonly AccountSections $accountSections,
        private readonly Settings $coreSettings,
    ) {}

    public function slug(): string
    {
        return $this->slug;
    }

    /** An absolute path inside the plugin's folder. */
    public function path(string $append = ''): string
    {
        return $this->path.($append !== '' ? DIRECTORY_SEPARATOR.ltrim($append, '/\\') : '');
    }

    /** This plugin's settings, stored as `plugin.<slug>.<key>`; see {@see PluginSettings}. */
    public function settings(): PluginSettings
    {
        return $this->settings ??= new PluginSettings($this->slug, $this->coreSettings);
    }

    /**
     * Declare a capability named `<slug>.<name>`, labelled for the Users
     * screen. The first time the plugin boots with it, the named roles are
     * granted it; after that only an operator changes who holds it.
     * Administrators always pass. Returns the capability name, for routes,
     * menu items, and `Gate::authorize()`.
     *
     * @param  list<string>  $defaultRoles
     */
    public function capability(string $name, string $label, array $defaultRoles = ['Administrator']): string
    {
        return $this->capabilities->declare($this->slug, $name, $label, $defaultRoles);
    }

    /**
     * Public routes at `/plugins/<slug>/…`, in the web group: sessions, CSRF
     * checks on POST and other unsafe methods, and the installed-site check,
     * as core's pages have. `$routes` receives the router once the route
     * files load; give each route a name, which becomes
     * `plugin.<slug>.<name>`. Never call `Route::` from `register()` or
     * `boot()` yourself.
     *
     * @param  Closure(Router): void  $routes
     */
    public function routes(Closure $routes): void
    {
        $this->routes->addPublic($this->slug, $routes);
    }

    /**
     * Webhook routes at `/webhooks/<slug>/…` for another service to call:
     * no session, no CSRF check, and by default at most 120 requests a minute
     * from one address. Names become `webhook.<slug>.<name>`. Anyone can reach these
     * URLs, so verify each request's signature before acting on it.
     *
     * @param  Closure(Router): void  $routes
     */
    public function webhooks(Closure $routes): void
    {
        $this->routes->addWebhooks($this->slug, $routes);
    }

    /**
     * Artisan commands, available while the plugin is enabled. Each class
     * extends `Illuminate\Console\Command` and is named `<slug>:<name>`,
     * with no aliases.
     *
     * @param  list<class-string<\Illuminate\Console\Command>>  $commands
     */
    public function commands(array $commands): void
    {
        $this->console->addCommands($this->slug, $commands);
    }

    /**
     * Run one of this plugin's commands from Koma's scheduler, as often as
     * `$frequency` says: `everyMinute`, `everyFiveMinutes`, `everyTenMinutes`,
     * `everyFifteenMinutes`, `everyThirtyMinutes`, `hourly`, `daily`, or
     * `weekly`. Declare the command with {@see commands()} first; `$command`
     * may leave out the slug. The task runs in the background and never
     * overlaps itself.
     */
    public function schedule(string $command, string $frequency): void
    {
        $this->console->addSchedule($this->slug, $command, $frequency);
    }

    /**
     * A section on the signed-in reader's account page, below core's own,
     * titled `$title`. `$render` receives only the signed-in `User` and
     * returns a `View`, an `Htmlable`, a plain string (escaped), or null to
     * leave the section out for that reader; query only that reader's rows.
     * `$route` names one of this plugin's public routes without parameters
     * (`plugin.<slug>.` may be left out), shown as "View all" while it exists.
     * A section that throws is reported, shown on the Plugins screen, and
     * left out; the rest of the page still renders.
     *
     * @param  Closure(\App\Models\User): mixed  $render
     */
    public function accountSection(string $name, string $title, Closure $render, ?string $route = null): void
    {
        $this->accountSections->add($this->slug, $name, $title, $render, $route);
    }

    /**
     * Register a Livewire component as `<slug>.<name>` and return that name.
     *
     * @param  class-string<\Livewire\Component>  $class
     */
    public function livewire(string $name, string $class): string
    {
        if (preg_match('/^[a-z0-9]+(?:[.-][a-z0-9]+)*$/', $name) !== 1) {
            throw new InvalidArgumentException("Livewire component names must be lowercase words joined by hyphens or dots: [{$name}].");
        }

        $fullName = $this->slug.'.'.$name;
        Livewire::component($fullName, $class);

        return $fullName;
    }

    /**
     * An admin page at `/admin/plugins/<slug>/<path>` for a full-page Livewire
     * component, open only to users with `$capability` and titled `$title` in
     * the admin header. The component is registered as `<slug>.<name>`; give
     * it `#[Layout('components.layouts.admin')]` as core admin pages have.
     * Returns the route name, `admin.plugin.<slug>.<name>`.
     *
     * @param  class-string<\Livewire\Component>  $component
     */
    public function adminPage(string $name, string $path, string $component, string $capability, string $title): string
    {
        $route = $this->adminPages->add($this->slug, $name, $path, $component, $capability, $title);
        $this->livewire($name, $component);

        return $route;
    }
}
