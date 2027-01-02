<?php

namespace App\Engine\Hooks;

use Throwable;

/**
 * A WordPress-style action/filter system.
 *
 * Actions let plugins run side effects at defined points in the engine
 * (e.g. after a chapter is published). Filters let plugins transform a value
 * before the engine uses it (e.g. the list of admin menu items).
 *
 * Callbacks are grouped by priority (lower runs first) and, within the same
 * priority, in registration order — mirroring WordPress semantics that theme
 * and plugin authors already understand.
 */
class HookManager
{
    /** @var array<string, array<int, array<int, callable>>> */
    protected array $actions = [];

    /** @var array<string, array<int, array<int, callable>>> */
    protected array $filters = [];

    public function addAction(string $hook, callable $callback, int $priority = 10): void
    {
        $this->actions[$hook][$priority][] = $callback;
    }

    public function addFilter(string $hook, callable $callback, int $priority = 10): void
    {
        $this->filters[$hook][$priority][] = $callback;
    }

    public function hasAction(string $hook): bool
    {
        return ! empty($this->actions[$hook]);
    }

    public function hasFilter(string $hook): bool
    {
        return ! empty($this->filters[$hook]);
    }

    /**
     * Fire every callback registered for an action, in priority order.
     */
    public function doAction(string $hook, mixed ...$args): void
    {
        foreach ($this->actionCallbacks($hook) as $callback) {
            $callback(...$args);
        }
    }

    /**
     * Fire an action about something that is already done and saved. A callback
     * that throws is reported, and the ones after it still run.
     */
    public function doActionSafely(string $hook, mixed ...$args): void
    {
        foreach ($this->actionCallbacks($hook) as $callback) {
            try {
                $callback(...$args);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * Pass a value through every registered filter and return the result.
     *
     * The first argument is the value being filtered; any further arguments
     * are passed to each callback for context but are not themselves filtered.
     */
    public function applyFilters(string $hook, mixed $value, mixed ...$args): mixed
    {
        foreach ($this->filterCallbacks($hook) as $callback) {
            $value = $callback($value, ...$args);
        }

        return $value;
    }

    /**
     * The callbacks registered for an action, in the order doAction runs them.
     *
     * @return array<int, callable>
     */
    public function actionCallbacks(string $hook): array
    {
        return $this->sortedCallbacks($this->actions[$hook] ?? []);
    }

    /**
     * The callbacks registered for a filter, in the order applyFilters runs
     * them. For core code that must call each one itself, for example to
     * contain a callback that throws.
     *
     * @return array<int, callable>
     */
    public function filterCallbacks(string $hook): array
    {
        return $this->sortedCallbacks($this->filters[$hook] ?? []);
    }

    /**
     * Flatten a priority-keyed callback bag into a single ordered list.
     *
     * @param  array<int, array<int, callable>>  $byPriority
     * @return array<int, callable>
     */
    protected function sortedCallbacks(array $byPriority): array
    {
        ksort($byPriority);

        return array_merge(...array_values($byPriority)) ?: [];
    }
}
