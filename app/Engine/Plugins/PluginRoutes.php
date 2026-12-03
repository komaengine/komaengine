<?php

namespace App\Engine\Plugins;

use App\Http\Middleware\EnsurePluginEnabled;
use Closure;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Public and webhook routes that plugins declare through
 * {@see PluginContext::routes()} and {@see PluginContext::webhooks()}.
 *
 * Plugins declare while they boot, before the route files load. Public routes
 * are added at the end of `routes/web.php`, inside the web group, at
 * `/plugins/<slug>/…` and named `plugin.<slug>.…`. Webhook routes are added
 * from `routes/webhooks.php`, outside every middleware group, so they carry
 * no session and no CSRF check, at `/webhooks/<slug>/…` and named
 * `webhook.<slug>.…`, behind the `plugin-webhooks` limiter. Both answer 404
 * once the plugin is disabled, even from a cached route file.
 */
final class PluginRoutes
{
    public const WEBHOOK_LIMITER = 'plugin-webhooks';

    /** @var array<string, list<Closure(Router): void>> */
    private array $public = [];

    /** @var array<string, list<Closure(Router): void>> */
    private array $webhooks = [];

    public function __construct(private readonly PluginManager $plugins) {}

    /** @param  Closure(Router): void  $routes */
    public function addPublic(string $slug, Closure $routes): void
    {
        $this->public[$slug][] = $routes;
    }

    /** @param  Closure(Router): void  $routes */
    public function addWebhooks(string $slug, Closure $routes): void
    {
        $this->webhooks[$slug][] = $routes;
    }

    /** Called at the end of `routes/web.php`, inside the web group. */
    public function registerPublicRoutes(): void
    {
        foreach ($this->public as $slug => $callbacks) {
            Route::prefix('plugins/'.$slug)
                ->name("plugin.{$slug}.")
                ->middleware(EnsurePluginEnabled::class.':'.$slug)
                ->group(fn () => $this->declare($slug, $callbacks));
        }
    }

    /** Called from `routes/webhooks.php`, outside every middleware group. */
    public function registerWebhookRoutes(): void
    {
        foreach ($this->webhooks as $slug => $callbacks) {
            Route::prefix('webhooks/'.$slug)
                ->name("webhook.{$slug}.")
                ->middleware([EnsurePluginEnabled::class.':'.$slug, 'throttle:'.self::WEBHOOK_LIMITER])
                ->group(fn () => $this->declare($slug, $callbacks));
        }
    }

    /**
     * Run a plugin's route callbacks. One that throws disables the plugin, as
     * a failing `register()` does, rather than stopping every route loading.
     *
     * @param  list<Closure(Router): void>  $callbacks
     */
    private function declare(string $slug, array $callbacks): void
    {
        try {
            foreach ($callbacks as $callback) {
                $callback(app('router'));
            }
        } catch (Throwable $e) {
            report($e);
            $this->plugins->recordFailure($slug, 'routes', $e->getMessage());
        }
    }
}
