<?php

namespace App\Livewire\Admin;

use App\Engine\Extensions\ExtensionCompatibility;
use App\Engine\Extensions\ExtensionDirectory;
use App\Engine\Extensions\ExtensionInstaller;
use App\Engine\Extensions\ExtensionOperationException;
use App\Engine\Plugins\PluginManager;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Plugins → Add new (the KomaEngine directory) and Plugins → Upload.
 *
 * Add new asks komaengine.com for the signed directory index when it opens,
 * at most once an hour; Upload never contacts it unless a verified match is
 * looked up after an upload. Installing never enables a plugin.
 */
#[Layout('components.layouts.admin')]
class PluginDirectory extends Component
{
    #[Locked]
    public string $tab = 'add';

    public string $search = '';

    /** The result of the last install, update, or enable, shown on the screen. */
    public ?array $notice = null;

    /** Slugs installed from this page during this visit, offered an Enable button. */
    #[Locked]
    public array $installedNow = [];

    public function mount(?string $tab = null): void
    {
        Gate::authorize('manage_plugins');

        if (in_array($tab, ['add', 'upload'], true)) {
            $this->tab = $tab;
        }
    }

    public function install(string $slug, ExtensionInstaller $installer): void
    {
        Gate::authorize('manage_plugins');

        try {
            $package = $installer->installFromDirectory('plugin', $slug);
            $this->installedNow[] = $package->slug;
            $this->notice('status', "Installed {$package->slug} {$package->version}. It stays off until you enable it.");
        } catch (ExtensionOperationException $exception) {
            $this->notice('error', $exception->getMessage());
        }
    }

    public function updatePlugin(string $slug, ExtensionInstaller $installer): void
    {
        Gate::authorize('manage_plugins');

        try {
            $package = $installer->update('plugin', $slug);
            $this->notice('status', "Updated {$package->slug} to {$package->version}.");
        } catch (ExtensionOperationException $exception) {
            $this->notice('error', $exception->getMessage());
        }
    }

    public function enable(string $slug, PluginManager $plugins): void
    {
        Gate::authorize('manage_plugins');

        if (! $plugins->enable($slug)) {
            $this->notice('error', ($plugins->failures()[$slug]['stage'] ?? null) === 'migration'
                ? 'The plugin could not set up its database tables, so it stays disabled.'
                : 'That plugin is missing or is not compatible with this server.');

            return;
        }

        $this->installedNow = array_values(array_diff($this->installedNow, [$slug]));
        $this->notice('status', 'Plugin enabled. It will boot on the next request.');
    }

    private function notice(string $type, string $message): void
    {
        $this->notice = ['type' => $type, 'message' => $message];
    }

    /**
     * @return array{entries: list<array<string, mixed>>, error: ?string}
     */
    private function directory(PluginManager $plugins): array
    {
        try {
            $entries = app(ExtensionDirectory::class)->index();
        } catch (ExtensionOperationException $exception) {
            return ['entries' => [], 'error' => $exception->getMessage()];
        }

        $installed = $plugins->discover();
        $bundled = $plugins->bundledSlugs();
        $search = Str::lower(trim($this->search));

        $entries = array_values(array_filter($entries, fn (array $entry) => $entry['type'] === 'plugin'
            && ($search === '' || str_contains(Str::lower($entry['name'].' '.$entry['description']), $search))));

        // A plugin this site's KomaEngine or PHP cannot run is not listed at all.
        $entries = array_values(array_filter($entries, fn (array $entry) => ExtensionCompatibility::evaluate($entry)['compatible']));

        return ['entries' => array_map(function (array $entry) use ($installed, $bundled, $plugins) {
            $current = $installed[$entry['slug']] ?? null;

            return $entry + [
                'state' => match (true) {
                    in_array($entry['slug'], $bundled, true) => 'bundled',
                    $current === null => 'available',
                    version_compare($entry['version'], (string) $current['version'], '>') => 'update',
                    default => 'installed',
                },
                'installed_version' => $current['version'] ?? null,
                'enabled' => $current !== null && $plugins->isEnabled($entry['slug']),
            ];
        }, $entries), 'error' => null];
    }

    public function render(PluginManager $plugins)
    {
        Gate::authorize('manage_plugins');
        $allowed = ExtensionInstaller::allowed();
        $directory = $allowed && $this->tab === 'add' ? $this->directory($plugins) : ['entries' => [], 'error' => null];

        return view('livewire.admin.plugin-directory', [
            'allowed' => $allowed,
            'entries' => $directory['entries'],
            'directoryError' => $directory['error'],
            'maxKb' => (int) config('koma.extensions.upload_max_kb', 51200),
            'pluginCount' => count($plugins->all()),
            'hookCount' => count(config('koma.hooks', [])),
            'uploaded' => session('plugin_upload'),
        ]);
    }
}
