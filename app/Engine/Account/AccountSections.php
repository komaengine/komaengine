<?php

namespace App\Engine\Account;

use App\Engine\Plugins\PluginManager;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

/**
 * The sections of the reader account page below Profile and Password.
 *
 * Core's own sections come first, in the order core adds them, then each
 * plugin's, in the order plugins boot. Plugins add theirs through
 * {@see \App\Engine\Plugins\PluginContext::accountSection()} while they boot.
 * At render each section's callback receives only the signed-in reader and
 * returns a view, an `Htmlable`, a plain string (escaped), or null to stay
 * hidden. A plugin section is left out once its plugin is disabled, and one
 * whose callback throws or returns anything else is reported, shown on the
 * Plugins screen, and left out, so the page still renders.
 */
final class AccountSections
{
    /** Lowercase words joined by hyphens, as in plugin slugs. */
    private const NAME = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /** @var array<string, array{owner: string|null, name: string, title: string, render: Closure(User): mixed, route: string|null}> */
    private array $core = [];

    /** @var array<string, array{owner: string|null, name: string, title: string, render: Closure(User): mixed, route: string|null}> */
    private array $plugins = [];

    public function __construct(private readonly PluginManager $pluginManager) {}

    /**
     * A section core renders itself. `$route` is any named route without
     * parameters, shown as "View all".
     *
     * @param  Closure(User): mixed  $render
     */
    public function addCore(string $name, string $title, Closure $render, ?string $route = null): void
    {
        $this->core[$this->key(null, $name)] = $this->section(null, $name, $title, $render, $route);
    }

    /**
     * A plugin's section, keyed `<slug>.<name>`. `$route` is one of the
     * plugin's own public route names, with or without its `plugin.<slug>.`
     * prefix, and becomes the section's "View all" link while that route
     * exists.
     *
     * @param  Closure(User): mixed  $render
     */
    public function add(string $slug, string $name, string $title, Closure $render, ?string $route = null): string
    {
        if (preg_match('/^'.self::NAME.'$/', $slug) !== 1) {
            throw new InvalidArgumentException("Account sections need a plugin slug: [{$slug}].");
        }

        if ($route !== null) {
            $route = str_starts_with($route, "plugin.{$slug}.") ? $route : "plugin.{$slug}.{$route}";
        }

        $key = $this->key($slug, $name);
        $this->plugins[$key] = $this->section($slug, $name, $title, $render, $route);

        return $key;
    }

    /**
     * Every section the reader should see, rendered, in page order.
     *
     * @return list<array{key: string, title: string, html: HtmlString, url: string|null}>
     */
    public function render(User $reader): array
    {
        $rendered = [];

        foreach ([...$this->core, ...$this->plugins] as $key => $section) {
            if ($section['owner'] !== null && ! $this->pluginManager->isEnabled($section['owner'])) {
                continue;
            }

            try {
                $html = $this->html(($section['render'])($reader));
                $url = $section['route'] !== null && Route::has($section['route']) ? route($section['route']) : null;
            } catch (Throwable $exception) {
                $this->failed($section['owner'], $exception);

                continue;
            }

            if ($html === null) {
                continue;
            }

            $rendered[] = ['key' => $key, 'title' => $section['title'], 'html' => $html, 'url' => $url];
        }

        return $rendered;
    }

    private function html(mixed $result): ?HtmlString
    {
        return match (true) {
            $result === null => null,
            $result instanceof View => new HtmlString($result->render()),
            $result instanceof Htmlable => new HtmlString($result->toHtml()),
            is_string($result) => new HtmlString(e($result)),
            default => throw new UnexpectedValueException(
                'An account section returned '.get_debug_type($result).' instead of a view, Htmlable, string, or null.',
            ),
        };
    }

    private function failed(?string $owner, Throwable $exception): void
    {
        report($exception);

        if ($owner === null) {
            return;
        }

        try {
            $this->pluginManager->recordRuntimeFailure($owner, 'account', $exception->getMessage());
        } catch (Throwable $recording) {
            report($recording);
        }
    }

    /**
     * @param  Closure(User): mixed  $render
     * @return array{owner: string|null, name: string, title: string, render: Closure(User): mixed, route: string|null}
     */
    private function section(?string $owner, string $name, string $title, Closure $render, ?string $route): array
    {
        $label = $owner === null ? $name : "{$owner}.{$name}";

        if (preg_match('/^'.self::NAME.'$/', $name) !== 1) {
            throw new InvalidArgumentException("Account section names must be lowercase words joined by hyphens: [{$label}].");
        }

        if (trim($title) === '') {
            throw new InvalidArgumentException("Account section [{$label}] needs a title.");
        }

        if ($route !== null && preg_match('/^[a-z0-9_]+(?:[.-][a-z0-9_]+)*$/', $route) !== 1) {
            throw new InvalidArgumentException("Account section [{$label}] has an invalid route name [{$route}].");
        }

        if (isset($this->core[$this->key($owner, $name)]) || isset($this->plugins[$this->key($owner, $name)])) {
            throw new InvalidArgumentException("Account section [{$label}] is already registered.");
        }

        return ['owner' => $owner, 'name' => $name, 'title' => trim($title), 'render' => $render, 'route' => $route];
    }

    /** Core's keys carry no prefix of their own, so a plugin slug can never collide with them. */
    private function key(?string $owner, string $name): string
    {
        return $owner === null ? "core:{$name}" : "{$owner}.{$name}";
    }
}
