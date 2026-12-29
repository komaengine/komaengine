<?php

namespace App\Engine\Themes;

use App\Engine\Extensions\ExtensionCompatibility;
use App\Engine\Extensions\ManifestRules;
use App\Engine\Settings\Settings;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;

/**
 * Resolves the active front-end theme from the top-level `themes/` directory.
 *
 * A theme is a folder with a `theme.json` manifest, a `views/` directory of
 * Blade templates (home, browse, series, reader, …) and an `assets/` directory
 * of *precompiled* CSS/JS — so a theme can be dropped onto a server with no
 * build step, which is essential for flat-file/shared hosting.
 *
 * Views are exposed under the `theme::` namespace. The active theme is checked
 * first, then a built-in fallback, so a theme that omits a template still
 * renders instead of erroring.
 */
class ThemeManager
{
    protected const DEFAULT_THEME = 'aozora';

    public const DEFAULT_ACCENT = '#2f6df6';

    /** Session key holding the theme an administrator is previewing on the site. */
    public const PREVIEW_SESSION_KEY = 'koma.theme_preview';

    protected const PREVIEW_EXTENSIONS = [
        'avif',
        'gif',
        'jpeg',
        'jpg',
        'png',
        'svg',
        'webp',
    ];

    /** @var array<string, array<string, mixed>>|null */
    protected ?array $discovered = null;

    /** The theme rendered for this request instead of the active one, while an administrator previews it. */
    protected ?string $previewing = null;

    /**
     * Theme folders that are not loaded, and why; see {@see rejected()}.
     *
     * @var list<array{folder: string, path: string, slug: ?string, reason: string, source: string}>
     */
    protected array $rejected = [];

    public function __construct(protected Settings $settings) {}

    public function path(?string $append = null): string
    {
        $base = rtrim((string) config('koma.paths.themes', base_path('themes')), '/\\');

        return $base.($append ? DIRECTORY_SEPARATOR.ltrim($append, '/\\') : '');
    }

    /** Where themes installed from the directory or by upload live. */
    public function installedPath(?string $append = null): string
    {
        $base = rtrim((string) config('koma.paths.installed_themes', storage_path('app/extensions/themes')), '/\\');

        return $base.($append ? DIRECTORY_SEPARATOR.ltrim($append, '/\\') : '');
    }

    /**
     * Bundled themes first, then installed ones; each manifest records its
     * `source`. An installed theme whose slug a bundled one uses does not load.
     *
     * @return array<string, array<string, mixed>> keyed by slug
     */
    public function discover(): array
    {
        if ($this->discovered !== null) {
            return $this->discovered;
        }

        $this->discovered = [];
        $this->rejected = [];
        $bundled = [];

        foreach (['bundled' => $this->path(), 'installed' => $this->installedPath()] as $source => $root) {
            $candidates = [];

            foreach (is_dir($root) ? (glob($root.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: []) : [] as $dir) {
                $manifest = $this->readManifest($dir, $source);

                if ($manifest === null) {
                    continue;
                }

                // A bundled slug always wins, and updates only with core.
                if ($source === 'installed' && isset($bundled[$manifest['slug']])) {
                    $this->reject($dir, $manifest['slug'], 'Shadowed by the bundled copy: the bundled theme with this slug loads instead.', $source);

                    continue;
                }

                $candidates[$manifest['slug']][] = $manifest;
            }

            // Two folders with one slug cannot both be that theme, and picking
            // one would depend on folder order, so neither loads.
            foreach ($candidates as $slug => $manifests) {
                if ($source === 'bundled') {
                    $bundled[$slug] = true;
                }

                if (count($manifests) === 1) {
                    $this->discovered[$slug] = $manifests[0];

                    continue;
                }

                $reason = ManifestRules::duplicateReason('theme', (string) $slug,
                    array_map(fn (array $manifest) => basename($manifest['path']), $manifests));

                foreach ($manifests as $manifest) {
                    $this->reject($manifest['path'], (string) $slug, $reason, $source);
                }
            }
        }

        return $this->discovered;
    }

    /**
     * Run the manifest checks on a folder outside the theme roots, such as an
     * unpacked package, without adding it to this manager's lists.
     *
     * @return array{manifest: ?array<string, mixed>, reason: ?string}
     */
    public function inspectFolder(string $dir): array
    {
        $before = count($this->rejected);
        $manifest = $this->readManifest($dir, 'installed');
        $reason = $manifest === null ? ($this->rejected[$before]['reason'] ?? 'It has no theme.json.') : null;
        array_splice($this->rejected, $before);

        return ['manifest' => $manifest, 'reason' => $reason];
    }

    /** Read the theme folders again on the next discover(). */
    public function forgetDiscovery(): void
    {
        $this->discovered = null;
        $this->rejected = [];
    }

    /**
     * Slugs the bundled themes directory provides, whether or not they load.
     *
     * @return list<string>
     */
    public function bundledSlugs(): array
    {
        $slugs = array_keys(array_filter($this->discover(), fn (array $manifest) => $manifest['source'] === 'bundled'));

        foreach ($this->rejected as $rejected) {
            if ($rejected['source'] === 'bundled' && $rejected['slug'] !== null) {
                $slugs[] = $rejected['slug'];
            }
        }

        return array_values(array_unique(array_map('strval', $slugs)));
    }

    /**
     * Theme folders with a theme.json that are not loaded: an invalid manifest
     * or slug, or a slug another folder also uses.
     *
     * @return list<array{folder: string, path: string, slug: ?string, reason: string, source: string}>
     */
    public function rejected(): array
    {
        $this->discover();

        return $this->rejected;
    }

    protected function reject(string $dir, ?string $slug, string $reason, string $source = 'bundled'): void
    {
        $this->rejected[] = ['folder' => basename($dir), 'path' => $dir, 'slug' => $slug, 'reason' => $reason, 'source' => $source];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $active = $this->activeSlug();

        return array_map(
            fn (array $manifest) => array_merge(
                $manifest,
                ExtensionCompatibility::evaluate($manifest),
                [
                    'active' => $manifest['slug'] === $active,
                    'previewing' => $manifest['slug'] === $this->previewing,
                    'preview_url' => $this->previewUrl($manifest['slug']),
                ],
            ),
            $this->discover(),
        );
    }

    public function activeSlug(): string
    {
        $slug = (string) $this->settings->get('active_theme', self::DEFAULT_THEME);

        $themes = $this->discover();

        if (isset($themes[$slug]) && ExtensionCompatibility::evaluate($themes[$slug])['compatible']) {
            return $slug;
        }

        if (isset($themes[self::DEFAULT_THEME])
            && ExtensionCompatibility::evaluate($themes[self::DEFAULT_THEME])['compatible']) {
            return self::DEFAULT_THEME;
        }

        foreach ($themes as $candidate => $manifest) {
            if (ExtensionCompatibility::evaluate($manifest)['compatible']) {
                return $candidate;
            }
        }

        return self::DEFAULT_THEME;
    }

    /**
     * The theme this request renders: the one being previewed, if any,
     * otherwise the active theme.
     *
     * @return array<string, mixed>|null
     */
    public function active(): ?array
    {
        return $this->discover()[$this->renderedSlug()] ?? null;
    }

    /** The slug this request renders; the stored active theme is unchanged. */
    public function renderedSlug(): string
    {
        return $this->previewing ?? $this->activeSlug();
    }

    /**
     * Render a compatible theme for the rest of this request, for an
     * administrator's live preview, and point the views at it.
     */
    public function preview(string $slug): bool
    {
        $manifest = $this->discover()[$slug] ?? null;

        if ($manifest === null || ! ExtensionCompatibility::evaluate($manifest)['compatible']) {
            return false;
        }

        $this->previewing = $slug;
        $this->registerViews();

        return true;
    }

    public function previewing(): ?string
    {
        return $this->previewing;
    }

    /** End a preview in this process and point the views back at the active theme. */
    public function stopPreview(): void
    {
        if ($this->previewing !== null) {
            $this->previewing = null;
            $this->registerViews();
        }
    }

    public function activate(string $slug): bool
    {
        $manifest = $this->discover()[$slug] ?? null;

        if ($manifest === null || ! ExtensionCompatibility::evaluate($manifest)['compatible']) {
            return false;
        }

        $this->settings->set('active_theme', $slug);

        return true;
    }

    /**
     * Point the `theme::` namespace at active theme -> Aozora -> app fallback.
     */
    public function registerViews(): void
    {
        $paths = $this->viewPaths();

        if ($paths !== []) {
            View::replaceNamespace('theme', $paths);
            // The finder remembers where it found each view; drop that so a
            // preview started or ended in this process takes effect.
            View::getFinder()->flush();
        }
    }

    /**
     * Return the ordered, de-duplicated directories in the public view contract.
     *
     * @return array<int, string>
     */
    public function viewPaths(): array
    {
        $themes = $this->discover();
        $candidates = [];

        if ($rendered = $this->active()) {
            $candidates[] = $rendered['path'].DIRECTORY_SEPARATOR.'views';
        }

        if (isset($themes[self::DEFAULT_THEME])) {
            $candidates[] = $themes[self::DEFAULT_THEME]['path'].DIRECTORY_SEPARATOR.'views';
        }

        $candidates[] = resource_path('views/theme');
        $paths = [];

        foreach ($candidates as $candidate) {
            $resolved = realpath($candidate);

            if ($resolved !== false && is_dir($resolved) && ! in_array($resolved, $paths, true)) {
                $paths[] = $resolved;
            }
        }

        return $paths;
    }

    /**
     * Build a cache-busted URL for a file in the active theme's assets dir.
     */
    public function asset(string $file): string
    {
        $file = ltrim($file, '/');
        $slug = $this->renderedSlug();
        $absolute = $this->assetPathForTheme($slug, $file);
        $version = $absolute === null ? null : filemtime($absolute);
        $query = ['theme' => $slug];

        if ($version !== null) {
            $query['v'] = $version;
        }

        // Relative URL so CSS/JS load on whatever host serves the app (MAMP, artisan
        // serve, Docker, flat-file) without depending on APP_URL being exact. The
        // base path is the folder of a site that is not at the root of its host. The
        // theme slug is part of the cache key so switching between themes cannot
        // reuse another theme's immutable CSS/JS response when mtimes match.
        return request()->getBasePath().'/theme-assets/'.$file.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Resolve an asset path against the active theme (used by the asset route).
     */
    public function assetPath(string $file): ?string
    {
        return $this->assetPathForTheme($this->renderedSlug(), $file);
    }

    /**
     * Resolve an asset path against an explicit installed theme.
     */
    public function assetPathForTheme(string $slug, string $file): ?string
    {
        $active = $this->discover()[$slug] ?? null;

        if ($active === null) {
            return null;
        }

        return $this->containedFile(
            $active['path'].DIRECTORY_SEPARATOR.'assets',
            $file,
        );
    }

    /**
     * Resolve one theme's manifest-declared preview without consulting the
     * active theme. The resulting admin URL contains only the explicit slug.
     */
    public function previewPath(string $slug): ?string
    {
        $manifest = $this->discover()[$slug] ?? null;
        $preview = $manifest['preview'] ?? null;

        if ($manifest === null || ! is_string($preview) || trim($preview) === '') {
            return null;
        }

        $target = $this->containedFile($manifest['path'], $preview);

        if ($target === null
            || ! in_array(strtolower(pathinfo($target, PATHINFO_EXTENSION)), self::PREVIEW_EXTENSIONS, true)) {
            return null;
        }

        return $target;
    }

    public function previewUrl(string $slug): ?string
    {
        if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1
            || $this->previewPath($slug) === null) {
            return null;
        }

        return route('admin.themes.preview', ['theme' => $slug], false);
    }

    protected function containedFile(string $directory, string $file): ?string
    {
        if (str_contains($file, "\0")) {
            return null;
        }

        $base = realpath($directory);
        $target = realpath($directory.DIRECTORY_SEPARATOR.ltrim($file, '/\\'));

        if ($base === false
            || $target === false
            || ($target !== $base && ! str_starts_with($target, $base.DIRECTORY_SEPARATOR))) {
            return null;
        }

        return is_file($target) ? $target : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function readManifest(string $dir, string $source = 'bundled'): ?array
    {
        $file = $dir.DIRECTORY_SEPARATOR.'theme.json';

        if (! is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);

        if (! is_array($data) || array_is_list($data)) {
            $this->reject($dir, null, 'Its theme.json is not a valid JSON object.', $source);

            return null;
        }

        $slug = $data['slug'] ?? Str::slug(basename($dir));
        $slugProblem = ManifestRules::slugProblem($slug);

        if ($slugProblem !== null) {
            $this->reject($dir, is_string($slug) ? $slug : null, $slugProblem, $source);

            return null;
        }

        $requirements = is_array($data['requires'] ?? null) ? $data['requires'] : [];

        return [
            'slug' => $slug,
            'name' => $data['name'] ?? Str::headline($slug),
            'description' => $data['description'] ?? '',
            'version' => $data['version'] ?? '1.0.0',
            'author' => $data['author'] ?? '',
            // Printed inside a <style> block, so anything but a plain colour
            // falls back to the default.
            'accent' => ManifestRules::accent($data['accent'] ?? null, self::DEFAULT_ACCENT),
            'preview' => is_string($data['preview'] ?? null) ? trim($data['preview']) : null,
            'path' => $dir,
            'source' => $source,
            'requires' => [
                'koma' => $requirements['koma'] ?? $data['requires_koma'] ?? null,
                'php' => $requirements['php'] ?? $data['requires_php'] ?? null,
            ],
        ];
    }
}
