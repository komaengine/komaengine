<?php

namespace App\Livewire\Admin;

use App\Engine\Extensions\DirectoryPreviews;
use App\Engine\Extensions\ExtensionCompatibility;
use App\Engine\Extensions\ExtensionDirectory;
use App\Engine\Extensions\ExtensionInstaller;
use App\Engine\Extensions\ExtensionOperationException;
use App\Engine\Themes\ThemeManager;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Themes → Add new (the KomaEngine directory, with preview images the server
 * fetched and checked) and Themes → Upload. Installing never activates.
 */
#[Layout('components.layouts.admin')]
class ThemeDirectory extends Component
{
    #[Locked]
    public string $tab = 'add';

    public string $search = '';

    /** The result of the last install, update, or activation, shown on the screen. */
    public ?array $notice = null;

    /** Slugs installed from this page during this visit, offered an Activate button. */
    #[Locked]
    public array $installedNow = [];

    public function mount(?string $tab = null): void
    {
        Gate::authorize('manage_themes');

        if (in_array($tab, ['add', 'upload'], true)) {
            $this->tab = $tab;
        }
    }

    public function install(string $slug, ExtensionInstaller $installer): void
    {
        Gate::authorize('manage_themes');

        try {
            $package = $installer->installFromDirectory('theme', $slug);
            $this->installedNow[] = $package->slug;
            $this->notice('status', "Installed {$package->slug} {$package->version}. Your site keeps its current theme until you activate this one.");
        } catch (ExtensionOperationException $exception) {
            $this->notice('error', $exception->getMessage());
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

    public function activate(string $slug, ThemeManager $themes): void
    {
        Gate::authorize('manage_themes');

        if (! $themes->activate($slug)) {
            $this->notice('error', 'That theme is missing or is not compatible with this server.');

            return;
        }

        $this->installedNow = array_values(array_diff($this->installedNow, [$slug]));
        $this->notice('status', 'Theme activated.');
    }

    private function notice(string $type, string $message): void
    {
        $this->notice = ['type' => $type, 'message' => $message];
    }

    /**
     * @return array{entries: list<array<string, mixed>>, error: ?string}
     */
    private function directory(ThemeManager $themes): array
    {
        try {
            $entries = app(ExtensionDirectory::class)->index();
        } catch (ExtensionOperationException $exception) {
            return ['entries' => [], 'error' => $exception->getMessage()];
        }

        $previews = app(DirectoryPreviews::class);
        $installed = $themes->discover();
        $bundled = $themes->bundledSlugs();
        $active = $themes->activeSlug();
        $search = Str::lower(trim($this->search));

        $entries = array_values(array_filter($entries, fn (array $entry) => $entry['type'] === 'theme'
            && ($search === '' || str_contains(Str::lower($entry['name'].' '.$entry['description']), $search))));

        // A theme this site's KomaEngine or PHP cannot run is not listed at all.
        $entries = array_values(array_filter($entries, fn (array $entry) => ExtensionCompatibility::evaluate($entry)['compatible']));

        return ['entries' => array_map(function (array $entry) use ($installed, $bundled, $active, $previews) {
            $current = $installed[$entry['slug']] ?? null;
            $preview = $previews->pathFor($entry);

            return $entry + [
                'state' => match (true) {
                    in_array($entry['slug'], $bundled, true) => 'bundled',
                    $current === null => 'available',
                    version_compare($entry['version'], (string) $current['version'], '>') => 'update',
                    default => 'installed',
                },
                'installed_version' => $current['version'] ?? null,
                'active' => $entry['slug'] === $active,
                'preview_src' => $preview === null ? null : route('admin.themes.directory-preview', ['sha256' => $entry['preview_sha256']], false),
            ];
        }, $entries), 'error' => null];
    }

    public function render(ThemeManager $themes)
    {
        Gate::authorize('manage_themes');
        $allowed = ExtensionInstaller::allowed();
        $directory = $allowed && $this->tab === 'add' ? $this->directory($themes) : ['entries' => [], 'error' => null];

        return view('livewire.admin.theme-directory', [
            'allowed' => $allowed,
            'entries' => $directory['entries'],
            'directoryError' => $directory['error'],
            'maxKb' => (int) config('koma.extensions.upload_max_kb', 51200),
            'themeCount' => count($themes->all()),
            'uploaded' => session('theme_upload'),
        ]);
    }
}
