<?php

namespace App\Engine\Admin;

use App\Engine\Hooks\HookManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * The admin sidebar's three sections, extended by plugins through the
 * `admin.menu` filter.
 *
 * The filter receives `['primary' => […], 'manage' => […], 'system' => […]]`
 * in the documented item shape and returns it changed. Only two kinds of
 * change are kept: a new top-level item, which joins the end of System, and a
 * new child of an existing core item, which may have children of its own. All
 * must link to a plugin admin page (`admin.plugin.*`) and name a capability.
 * Every core item comes back exactly as core defined it, in core's order, so a
 * plugin cannot remove, reorder, or rewrite core navigation.
 */
final class AdminMenu
{
    public const FILTER = 'admin.menu';

    private const SECTIONS = ['primary', 'manage', 'system'];

    /** The Plugins menu's plug, for plugin items that bring no icon of their own. */
    public const DEFAULT_ICON = '<path d="M12 2v6"/><path d="M5 8h14"/><path d="M5 8v4a7 7 0 0 0 14 0V8"/><path d="M8 22v-4"/><path d="M16 22v-4"/>';

    public function __construct(private readonly HookManager $hooks) {}

    /**
     * @param  list<array<string, mixed>>  $primary
     * @param  list<array<string, mixed>>  $manage
     * @param  list<array<string, mixed>>  $system
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>}
     */
    public function extend(array $primary, array $manage, array $system): array
    {
        $core = ['primary' => $primary, 'manage' => $manage, 'system' => $system];

        if (! $this->hooks->hasFilter(self::FILTER)) {
            return [$primary, $manage, $system];
        }

        try {
            $returned = $this->hooks->applyFilters(self::FILTER, $core);
        } catch (Throwable $exception) {
            report($exception);

            return [$primary, $manage, $system];
        }

        if (! is_array($returned)) {
            return [$primary, $manage, $system];
        }

        $returnedItems = collect(self::SECTIONS)
            ->flatMap(fn (string $section) => is_array($returned[$section] ?? null) ? $returned[$section] : [])
            ->filter(fn (mixed $item): bool => is_array($item))
            ->values();
        $coreRoutes = collect($core)->flatten(1)->pluck('route')->all();

        foreach (self::SECTIONS as $section) {
            foreach ($core[$section] as $index => $item) {
                $added = $returnedItems
                    ->filter(fn (array $candidate): bool => ($candidate['route'] ?? null) === $item['route'])
                    ->flatMap(fn (array $candidate) => is_array($candidate['children'] ?? null) ? $candidate['children'] : [])
                    ->map(fn (mixed $child) => $this->pluginItem($child))
                    ->filter()
                    ->unique('route')
                    ->values()
                    ->all();

                if ($added !== []) {
                    // A plugin child page also makes its core section current.
                    $core[$section][$index]['children'] = [...($item['children'] ?? []), ...$added];
                    $core[$section][$index]['match'] = [...Arr::wrap($item['match']), ...Arr::flatten(array_column($added, 'match'))];
                }
            }
        }

        $core['system'] = [
            ...$core['system'],
            ...$returnedItems
                ->reject(fn (array $item): bool => in_array($item['route'] ?? null, $coreRoutes, true))
                ->map(fn (array $item) => $this->pluginItem($item))
                ->filter()
                ->map(fn (array $item): array => $item + ['icon' => self::DEFAULT_ICON])
                ->unique('route')
                ->values()
                ->all(),
        ];

        return [$core['primary'], $core['manage'], $core['system']];
    }

    /**
     * A plugin menu item in the shape the sidebar renders, or null when it does
     * not link to a registered plugin admin page or lacks a label or capability.
     *
     * @return array<string, mixed>|null
     */
    private function pluginItem(mixed $item, bool $withChildren = true): ?array
    {
        if (! is_array($item)) {
            return null;
        }

        $route = $item['route'] ?? null;
        $label = is_string($item['label'] ?? null) ? trim($item['label']) : '';
        $can = is_string($item['can'] ?? null) ? trim($item['can']) : '';

        if (! is_string($route) || ! str_starts_with($route, 'admin.plugin.') || ! Route::has($route) || $label === '' || $can === '') {
            return null;
        }

        // Further pages of the same plugin that belong to the item, such as an editor the menu does not list.
        $own = implode('.', array_slice(explode('.', $route), 0, 3)).'.';
        $also = array_filter(Arr::wrap($item['match'] ?? []), fn (mixed $page): bool => is_string($page) && str_starts_with($page, $own));
        $clean = ['route' => $route, 'label' => $label, 'match' => [$route, ...array_values($also)], 'can' => $can];

        if ($withChildren) {
            $children = collect(is_array($item['children'] ?? null) ? $item['children'] : [])
                ->map(fn (mixed $child) => $this->pluginItem($child, withChildren: false))
                ->filter()
                ->values()
                ->all();

            if (is_string($item['icon'] ?? null) && $item['icon'] !== '') {
                $clean['icon'] = $item['icon'];
            }
            if ($children !== []) {
                $clean['match'] = [...$clean['match'], ...Arr::flatten(array_column($children, 'match'))];
                $clean['children'] = $children;
            }
        }

        return $clean;
    }
}
