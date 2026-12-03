<?php

namespace App\Http\Middleware;

use App\Engine\Plugins\PluginManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A plugin's admin page answers 404 once the plugin is disabled, even where
 * a cached route file still lists it.
 */
class EnsurePluginEnabled
{
    public function __construct(protected PluginManager $plugins) {}

    public function handle(Request $request, Closure $next, string $slug): Response
    {
        abort_unless($this->plugins->isEnabled($slug), 404);

        return $next($request);
    }
}
