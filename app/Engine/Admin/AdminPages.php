<?php

namespace App\Engine\Admin;

use App\Http\Middleware\EnsurePluginEnabled;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Livewire\Component;

/**
 * Admin pages that plugins register through {@see \App\Engine\Plugins\PluginContext::adminPage()}.
 *
 * Plugins register while they boot, before the route files load; the admin
 * route group then adds one route per page at
 * `/admin/plugins/<slug>/<path>`, named `admin.plugin.<slug>.<name>`, behind
 * the page's capability and a check that the plugin is still enabled. Livewire
 * re-applies both on every update request from the page.
 */
final class AdminPages
{
    /** Lowercase words joined by hyphens, as in plugin slugs. */
    private const NAME = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /** Path segments: names as above, or `{parameter}` placeholders. */
    private const SEGMENT = '(?:[a-z0-9]+(?:-[a-z0-9]+)*|\{[a-z][a-z0-9_]*\})';

    /** @var array<string, array{slug: string, name: string, path: string, route: string, component: class-string<Component>, capability: string, title: string}> */
    private array $pages = [];

    /**
     * @param  class-string<Component>  $component
     */
    public function add(string $slug, string $name, string $path, string $component, string $capability, string $title): string
    {
        if (preg_match('/^'.self::NAME.'$/', $slug) !== 1 || preg_match('/^'.self::NAME.'$/', $name) !== 1) {
            throw new InvalidArgumentException("Admin page names must be lowercase words joined by hyphens: [{$slug}.{$name}].");
        }

        $path = trim($path, '/');
        if (preg_match('/^'.self::SEGMENT.'(?:\/'.self::SEGMENT.')*$/', $path) !== 1) {
            throw new InvalidArgumentException("Admin page [{$slug}.{$name}] has an invalid path [{$path}].");
        }

        if (! is_subclass_of($component, Component::class)) {
            throw new InvalidArgumentException("Admin page [{$slug}.{$name}] must be a Livewire component.");
        }

        if (trim($capability) === '' || trim($title) === '') {
            throw new InvalidArgumentException("Admin page [{$slug}.{$name}] needs a capability and a title.");
        }

        $route = "admin.plugin.{$slug}.{$name}";
        if (isset($this->pages[$route])) {
            throw new InvalidArgumentException("Admin page [{$slug}.{$name}] is already registered.");
        }

        $this->pages[$route] = [
            'slug' => $slug,
            'name' => $name,
            'path' => $path,
            'route' => $route,
            'component' => $component,
            'capability' => trim($capability),
            'title' => trim($title),
        ];

        return $route;
    }

    /** @return list<array{slug: string, name: string, path: string, route: string, component: class-string<Component>, capability: string, title: string}> */
    public function all(): array
    {
        return array_values($this->pages);
    }

    /** The registered title of a plugin admin page route, or null for any other route. */
    public function title(?string $route): ?string
    {
        return $route === null ? null : ($this->pages[$route]['title'] ?? null);
    }

    /**
     * Add every registered page to the router. Called inside the admin route
     * group, so pages inherit its authentication and admin-access checks.
     */
    public function registerRoutes(): void
    {
        foreach ($this->pages as $page) {
            Route::get('/plugins/'.$page['slug'].'/'.$page['path'], $page['component'])
                ->middleware([EnsurePluginEnabled::class.':'.$page['slug'], 'can:'.$page['capability']])
                ->name($page['route']);
        }
    }
}
