<?php

namespace App\Livewire\Admin;

use App\Engine\Extensions\ExtensionDirectory;
use App\Engine\Extensions\ExtensionHistory;
use App\Engine\Extensions\ExtensionInstaller;
use App\Engine\Extensions\ExtensionOperationException;
use App\Engine\Hooks\HookManager;
use App\Engine\Plugins\PluginManager;
use App\Engine\Themes\ThemeManager;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

#[Layout('components.layouts.admin')]
class Extensions extends Component
{
    #[Locked]
    public string $tab = 'themes';

    /** The result of the last install, update, delete, or check, shown on the screen. */
    public ?array $notice = null;

    public function mount(?string $tab = null): void
    {
        if (in_array($tab, ['themes', 'plugins', 'hooks'], true)) {
            $this->tab = $tab;
        }

        Gate::authorize($this->tab === 'themes' ? 'manage_themes' : 'manage_plugins');
    }

    public function activateTheme(string $slug, ThemeManager $themes): void
    {
        Gate::authorize('manage_themes');

        if (! $themes->activate($slug)) {
            session()->flash('error', 'That theme is missing or is not compatible with this server.');

            return;
        }

        session()->flash('status', 'Theme activated.');
    }

    public function togglePlugin(string $slug, PluginManager $plugins): void
    {
        Gate::authorize('manage_plugins');

        if ($plugins->isEnabled($slug)) {
            $plugins->disable($slug);
            session()->flash('status', 'Plugin disabled.');

            return;
        }

        if (! $plugins->enable($slug)) {
            session()->flash('error', ($plugins->failures()[$slug]['stage'] ?? null) === 'migration'
                ? 'The plugin could not set up its database tables, so it stays disabled.'
                : 'That plugin is missing or is not compatible with this server.');

            return;
        }

        session()->flash('status', 'Plugin enabled. It will boot on the next request.');
    }

    public function updatePlugin(string $slug, ExtensionInstaller $installer): void
    {
        Gate::authorize('manage_plugins');

        try {
            $package = $installer->update('plugin', $slug);
            $this->notice('status', "Updated {$package->slug} to {$package->version}. The new version runs from the next page you open.");
        } catch (ExtensionOperationException $exception) {
            $this->notice('error', $exception->getMessage());
        }
    }

    public function deletePlugin(string $slug, ExtensionInstaller $installer): void
    {
        Gate::authorize('manage_plugins');

        try {
            $installer->delete('plugin', $slug);
            $this->notice('status', "Deleted {$slug}. Its database tables and settings are kept.");
        } catch (ExtensionOperationException $exception) {
            $this->notice('error', $exception->getMessage());
        }
    }

    public function runDatabaseUpdate(string $slug, PluginManager $plugins): void
    {
        Gate::authorize('manage_plugins');

        try {
            $plugins->runPendingMigrations($slug);
            $this->notice('status', 'Database update finished.');
        } catch (Throwable) {
            $this->notice('error', 'The database update failed; the reason is shown on the plugin.');
        }
    }

    public function updateTheme(string $slug, ExtensionInstaller $installer): void
    {
        Gate::authorize('manage_themes');

        try {
            $package = $installer->update('theme', $slug);
            $this->notice('status', "Updated {$package->slug} to {$package->version}.");
        } catch (ExtensionOperationException $exception) {
            $this->notice('error', $exception->getMessage());
        }
    }

    public function deleteTheme(string $slug, ExtensionInstaller $installer): void
    {
        Gate::authorize('manage_themes');

        try {
            $installer->delete('theme', $slug);
            $this->notice('status', "Deleted {$slug}.");
        } catch (ExtensionOperationException $exception) {
            $this->notice('error', $exception->getMessage());
        }
    }

    public function checkForUpdates(ExtensionDirectory $directory): void
    {
        Gate::authorize($this->tab === 'themes' ? 'manage_themes' : 'manage_plugins');

        try {
            $directory->index(refresh: true);
            $this->notice('status', $this->tab === 'themes' ? 'Checked komaengine.com for theme updates.' : 'Checked komaengine.com for plugin updates.');
        } catch (ExtensionOperationException $exception) {
            $this->notice('error', $exception->getMessage());
        }
    }

    private function notice(string $type, string $message): void
    {
        $this->notice = ['type' => $type, 'message' => $message];
    }

    public function clearPluginFailure(string $slug, PluginManager $plugins): void
    {
        Gate::authorize('manage_plugins');

        $plugins->clearFailure($slug);
        session()->flash('status', 'Plugin failure notice cleared.');
    }

    /**
     * The hook catalog, each hook with who added callbacks to it on this site:
     * an enabled plugin by name, or KomaEngine for core's own.
     *
     * @return list<array{name: string, type: string, arguments: string, trigger: string, used_by: list<string>}>
     */
    private function hooksInUse(PluginManager $plugins, HookManager $hooks): array
    {
        $names = array_map(fn (array $plugin) => $plugin['name'], $plugins->all());

        return array_map(function (array $hook) use ($plugins, $hooks, $names) {
            $callbacks = $hook['type'] === 'action'
                ? $hooks->actionCallbacks($hook['name'])
                : $hooks->filterCallbacks($hook['name']);
            $usedBy = array_map(function (callable $callback) use ($plugins, $names) {
                $slug = $plugins->ownerOf($callback);

                return $slug === null ? 'KomaEngine' : ($names[$slug] ?? $slug);
            }, $callbacks);

            return $hook + ['used_by' => array_values(array_unique($usedBy))];
        }, config('koma.hooks', []));
    }

    /**
     * Newer directory versions of installed plugins, from the index fetched in
     * the last hour. Opening this screen never contacts komaengine.com.
     *
     * @return array<string, string> slug => version
     */
    private function cachedUpdates(ExtensionDirectory $directory, PluginManager|ThemeManager $manager, string $type): array
    {
        $updates = [];

        foreach ($directory->cached() ?? [] as $entry) {
            $installed = $manager->discover()[$entry['slug']] ?? null;

            if ($entry['type'] === $type && ($installed['source'] ?? null) === 'installed'
                && version_compare($entry['version'], (string) $installed['version'], '>')) {
                $updates[$entry['slug']] = $entry['version'];
            }
        }

        return $updates;
    }

    public function render(ThemeManager $themes, PluginManager $plugins)
    {
        Gate::authorize($this->tab === 'themes' ? 'manage_themes' : 'manage_plugins');
        $history = app(ExtensionHistory::class);

        return view('livewire.admin.extensions', [
            'themes' => $this->tab === 'themes' ? array_values(array_map(
                fn (array $theme) => $theme + [
                    'origin' => $theme['source'] === 'installed' ? $history->sourceOf('theme', $theme['slug']) : null,
                ],
                $themes->all(),
            )) : [],
            'themeUpdates' => $this->tab === 'themes' ? $this->cachedUpdates(app(ExtensionDirectory::class), $themes, 'theme') : [],
            'themeHistory' => $this->tab === 'themes'
                ? array_slice(array_values(array_filter($history->all(), fn (array $entry) => ($entry['type'] ?? null) === 'theme')), 0, 10)
                : [],
            'previewing' => $themes->previewing(),
            'rejectedThemes' => $this->tab === 'themes' ? $themes->rejected() : [],
            'rejectedPlugins' => $this->tab === 'plugins' ? array_map(
                fn (array $rejected) => $rejected + [
                    'enabled' => $rejected['slug'] !== null && $plugins->isEnabled($rejected['slug']),
                    'closes_chapters' => $rejected['slug'] !== null && isset($plugins->failedGuards()[$rejected['slug']]),
                ],
                $plugins->rejected(),
            ) : [],
            'missingGuards' => $this->tab === 'plugins' ? $plugins->missingGuards() : [],
            'plugins' => $this->tab !== 'themes' ? array_values(array_map(
                fn (array $plugin) => $plugin + [
                    'pending_migrations' => $plugin['enabled'] ? count($plugins->pendingMigrations($plugin['slug'])) : 0,
                    'origin' => $plugin['source'] === 'installed' ? $history->sourceOf('plugin', $plugin['slug']) : null,
                ],
                $plugins->all(),
            )) : [],
            'updates' => $this->tab === 'plugins' ? $this->cachedUpdates(app(ExtensionDirectory::class), $plugins, 'plugin') : [],
            'history' => $this->tab === 'plugins'
                ? array_slice(array_values(array_filter($history->all(), fn (array $entry) => ($entry['type'] ?? null) === 'plugin')), 0, 10)
                : [],
            'installsAllowed' => ExtensionInstaller::allowed(),
            'hooks' => match ($this->tab) {
                'hooks' => $this->hooksInUse($plugins, app(HookManager::class)),
                'plugins' => config('koma.hooks', []),
                default => [],
            },
        ]);
    }
}
