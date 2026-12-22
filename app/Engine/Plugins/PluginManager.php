<?php

namespace App\Engine\Plugins;

use App\Engine\Account\AccountSections;
use App\Engine\Admin\AdminPages;
use App\Engine\Extensions\ExtensionCompatibility;
use App\Engine\Extensions\ManifestRules;
use App\Engine\Plugins\Contracts\Plugin;
use App\Engine\Settings\Settings;
use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * Discovers, activates and boots plugins living in the top-level `plugins/`
 * directory — Koma's equivalent of `wp-content/plugins`.
 *
 * Each plugin is a folder containing a `plugin.json` manifest and a PHP entry
 * class implementing {@see Plugin}. Enabled/disabled state is persisted in
 * settings (key `enabled_plugins`) so it survives across requests and is
 * editable from the admin without touching the filesystem.
 */
class PluginManager
{
    /**
     * The setting listing the plugins enabled with a manifest that declares
     * `guards_access`, so that a process that cannot read a manifest still
     * knows the slug guards access; see {@see guardsAccess()}.
     */
    public const GUARD_SETTING = 'guard_plugins';

    /** @var array<string, array<string, mixed>>|null */
    protected ?array $discovered = null;

    /**
     * Plugin folders that are not loaded, and why; see {@see rejected()}.
     *
     * @var list<array{folder: string, path: string, slug: ?string, reason: string, guards_access: bool, source: string}>
     */
    protected array $rejected = [];

    /** @var array<string, Plugin> */
    protected array $instances = [];

    /** @var array<string, PluginContext> */
    protected array $contexts = [];

    /**
     * Enabled plugins that guard access and failed while starting in this
     * process, keyed by slug; see {@see recordFailure()}.
     *
     * @var array<string, array{stage: string, message: string}>
     */
    protected array $failedGuards = [];

    protected bool $booted = false;

    public function __construct(protected Settings $settings) {}

    public function path(?string $append = null): string
    {
        $base = rtrim((string) config('koma.paths.plugins', base_path('plugins')), '/\\');

        return $base.($append ? DIRECTORY_SEPARATOR.ltrim($append, '/\\') : '');
    }

    /** Where plugins installed from the directory or by upload live. */
    public function installedPath(?string $append = null): string
    {
        $base = rtrim((string) config('koma.paths.installed_plugins', storage_path('app/extensions/plugins')), '/\\');

        return $base.($append ? DIRECTORY_SEPARATOR.ltrim($append, '/\\') : '');
    }

    /**
     * Scan the bundled plugins directory, then the installed one, and parse
     * each valid manifest. Each manifest records its `source`, bundled or
     * installed; an installed plugin whose slug a bundled one uses does not
     * load.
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
                    $this->reject($dir, $manifest['slug'], 'Shadowed by the bundled copy: the bundled plugin with this slug loads instead.', false, $source);

                    continue;
                }

                $candidates[$manifest['slug']][] = $manifest;
            }

            // Two folders with one slug cannot both be that plugin, and picking
            // one would depend on folder order, so neither loads.
            foreach ($candidates as $slug => $manifests) {
                if ($source === 'bundled') {
                    $bundled[$slug] = true;
                }

                if (count($manifests) === 1) {
                    $this->discovered[$slug] = $manifests[0];

                    continue;
                }

                $reason = ManifestRules::duplicateReason('plugin', (string) $slug,
                    array_map(fn (array $manifest) => basename($manifest['path']), $manifests));

                foreach ($manifests as $manifest) {
                    $this->reject($manifest['path'], (string) $slug, $reason, $manifest['guards_access'], $source);
                }
            }
        }

        return $this->discovered;
    }

    /**
     * Run the manifest checks on a folder outside the plugin roots, such as an
     * unpacked package, without adding it to this manager's lists.
     *
     * @return array{manifest: ?array<string, mixed>, reason: ?string}
     */
    public function inspectFolder(string $dir): array
    {
        $before = count($this->rejected);
        $manifest = $this->readManifest($dir, 'installed');
        $reason = $manifest === null ? ($this->rejected[$before]['reason'] ?? 'It has no plugin.json.') : null;
        array_splice($this->rejected, $before);

        return ['manifest' => $manifest, 'reason' => $reason];
    }

    /**
     * Run an enabled plugin's pending migrations, as the Plugins screen's
     * "Run database update" does. A failure is recorded and rethrown.
     */
    public function runPendingMigrations(string $slug): void
    {
        if (! $this->isEnabled($slug) || ! isset($this->discover()[$slug])) {
            throw new RuntimeException("Plugin [{$slug}] is not installed and enabled.");
        }

        try {
            $this->migrate($slug);
            $this->clearFailure($slug);
        } catch (Throwable $e) {
            report($e);
            $this->storeFailure($slug, 'migration', $this->failureMessage($e->getMessage()));

            throw $e;
        }
    }

    /** Read the plugin folders again on the next discover(). */
    public function forgetDiscovery(): void
    {
        $this->discovered = null;
        $this->rejected = [];
    }

    /**
     * A plugin's code changed on disk (installed, updated, or deleted): ask
     * queue workers to restart, drop the route cache, and rescan, without
     * loading the new code in this process.
     */
    public function codeChanged(): void
    {
        $this->forgetDiscovery();
        $this->restartQueueWorkers();
        $this->clearRouteCache();
    }

    /**
     * Slugs the bundled plugins directory provides, whether or not they load.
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
     * Plugin folders with a plugin.json that are not loaded: an invalid
     * manifest, slug, or entry file, or a slug another folder also uses.
     *
     * @return list<array{folder: string, path: string, slug: ?string, reason: string, guards_access: bool, source: string}>
     */
    public function rejected(): array
    {
        $this->discover();

        return $this->rejected;
    }

    protected function reject(string $dir, ?string $slug, string $reason, bool $guardsAccess = false, string $source = 'bundled'): void
    {
        $this->rejected[] = [
            'folder' => basename($dir),
            'path' => $dir,
            'slug' => $slug,
            'reason' => $reason,
            'guards_access' => $guardsAccess,
            'source' => $source,
        ];
    }

    /** Why an enabled slug did not load, when a rejected folder claimed it. */
    protected function rejectionReason(string $slug): ?string
    {
        foreach ($this->rejected() as $rejected) {
            if ($rejected['slug'] === $slug) {
                return $rejected['reason'];
            }
        }

        return null;
    }

    /**
     * All discovered plugins, each flagged with its current enabled state.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $enabled = $this->enabledSlugs();
        $failures = $this->failures();

        return array_map(
            function (array $manifest) use ($enabled, $failures) {
                return array_merge(
                    $manifest,
                    ExtensionCompatibility::evaluate($manifest),
                    [
                        'enabled' => in_array($manifest['slug'], $enabled, true),
                        'failure' => $failures[$manifest['slug']] ?? null,
                        'guard_failure' => $this->failedGuards[$manifest['slug']] ?? null,
                    ],
                );
            },
            $this->discover(),
        );
    }

    /**
     * @return array<int, string>
     */
    public function enabledSlugs(): array
    {
        return (array) $this->settings->get('enabled_plugins', []);
    }

    public function isEnabled(string $slug): bool
    {
        return in_array($slug, $this->enabledSlugs(), true);
    }

    public function enable(string $slug): bool
    {
        $manifest = $this->discover()[$slug] ?? null;

        if ($manifest === null || ! ExtensionCompatibility::evaluate($manifest)['compatible']) {
            return false;
        }

        $this->clearFailure($slug);

        if ($this->isEnabled($slug)) {
            $this->rememberGuard($slug, $manifest['guards_access']);

            return true;
        }

        // A plugin is enabled only once its tables exist. If one of its
        // migrations fails it stays disabled, and the Plugins screen shows why.
        try {
            $this->migrate($slug);
        } catch (Throwable $e) {
            report($e);
            $this->storeFailure($slug, 'migration', $this->failureMessage($e->getMessage()));

            return false;
        }

        $this->settings->setMany([
            'enabled_plugins' => array_values(array_unique([...$this->enabledSlugs(), $slug])),
            self::GUARD_SETTING => $this->guardSlugsWith($slug, $manifest['guards_access']),
        ]);
        $this->restartQueueWorkers();
        $this->clearRouteCache();

        return true;
    }

    public function disable(string $slug): void
    {
        unset($this->failedGuards[$slug]);

        if (! $this->isEnabled($slug)) {
            $this->rememberGuard($slug, false);

            return;
        }

        $this->settings->setMany([
            'enabled_plugins' => array_values(array_diff($this->enabledSlugs(), [$slug])),
            self::GUARD_SETTING => $this->guardSlugsWith($slug, false),
        ]);
        $this->restartQueueWorkers();
        $this->clearRouteCache();
    }

    /**
     * The plugins recorded as guarding access when they were enabled, or
     * when a process last read their manifest while they were enabled.
     *
     * @return list<string>
     */
    public function recordedGuards(): array
    {
        $slugs = $this->settings->get(self::GUARD_SETTING, []);

        return is_array($slugs) ? array_values(array_filter($slugs, 'is_string')) : [];
    }

    /**
     * Record whether an enabled plugin guards access, writing only when that
     * changes what is recorded.
     */
    protected function rememberGuard(string $slug, bool $guardsAccess): void
    {
        if (in_array($slug, $this->recordedGuards(), true) !== $guardsAccess) {
            $this->settings->set(self::GUARD_SETTING, $this->guardSlugsWith($slug, $guardsAccess));
        }
    }

    /**
     * Bring the recorded guards in line with the manifests this process can
     * read, for a plugin enabled before guards were recorded or updated to a
     * manifest that changes `guards_access`. A slug whose manifest this
     * process cannot find keeps what is recorded. Writes only when the
     * record changes.
     *
     * Slugs no longer enabled are left for disable() to drop: the enabled
     * list read here may predate a guard staff just enabled, and dropping
     * that guard would open its chapters in a process missing its folder.
     *
     * @param  array<int, string>  $enabled
     */
    protected function syncRecordedGuards(array $enabled): void
    {
        try {
            $recorded = $this->recordedGuards();
            $guards = $recorded;

            foreach ($enabled as $slug) {
                $manifest = $this->discover()[$slug] ?? null;

                if ($manifest !== null && in_array($slug, $guards, true) !== $manifest['guards_access']) {
                    $guards = $manifest['guards_access'] ? [...$guards, $slug] : array_values(array_diff($guards, [$slug]));
                }
            }

            if ($guards !== $recorded) {
                $this->settings->set(self::GUARD_SETTING, $guards);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return list<string> the recorded guards, with or without this slug */
    protected function guardSlugsWith(string $slug, bool $guardsAccess): array
    {
        $slugs = array_values(array_diff($this->recordedGuards(), [$slug]));

        return $guardsAccess ? [...$slugs, $slug] : $slugs;
    }

    /**
     * The migrations folder of every enabled plugin that is installed and
     * compatible. `php artisan migrate` runs these with core's migrations.
     *
     * @return list<string>
     */
    public function migrationPaths(): array
    {
        $paths = [];

        foreach ($this->enabledSlugs() as $slug) {
            $manifest = $this->discover()[$slug] ?? null;
            $path = $this->migrationPath($slug);

            if ($manifest !== null && $path !== null && ExtensionCompatibility::evaluate($manifest)['compatible']) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /** A plugin's `database/migrations` folder, or null when it has none. */
    public function migrationPath(string $slug): ?string
    {
        $manifest = $this->discover()[$slug] ?? null;

        if ($manifest === null) {
            return null;
        }

        $path = $manifest['path'].DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations';

        return is_dir($path) ? $path : null;
    }

    /**
     * The names of a plugin's migrations that have not run yet.
     *
     * @return list<string>
     */
    public function pendingMigrations(string $slug): array
    {
        $names = array_keys($this->migrationFiles($slug));

        if ($names === []) {
            return [];
        }

        try {
            $migrator = $this->migrator();
            $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];
        } catch (Throwable) {
            $ran = [];
        }

        return array_values(array_diff($names, $ran));
    }

    /**
     * Run a plugin's pending migrations, and only its own. A migration named
     * like one in core or in another installed plugin would be taken for that
     * one and never run, so it stops the plugin instead.
     */
    protected function migrate(string $slug): void
    {
        $path = $this->migrationPath($slug);

        if ($path === null) {
            return;
        }

        $taken = array_fill_keys(
            array_keys($this->migrator()->getMigrationFiles([database_path('migrations')])),
            'core',
        );

        foreach (array_keys($this->discover()) as $other) {
            if ($other !== $slug) {
                $taken += array_fill_keys(array_keys($this->migrationFiles($other)), "the {$other} plugin");
            }
        }

        foreach (array_keys($this->migrationFiles($slug)) as $name) {
            if (isset($taken[$name])) {
                throw new RuntimeException("Migration [{$name}] has the same name as one in {$taken[$name]}. Rename the plugin's migration file.");
            }
        }

        $this->migrator()->run([$path]);
    }

    /** @return array<string, string> migration name => file */
    protected function migrationFiles(string $slug): array
    {
        $path = $this->migrationPath($slug);

        return $path === null ? [] : $this->migrator()->getMigrationFiles([$path]);
    }

    protected function migrator(): Migrator
    {
        return app('migrator');
    }

    /**
     * A running queue worker loaded the plugin list when it started, so it
     * would keep importing archives without a newly enabled adapter (or with
     * a disabled one). Ask workers to exit after their current job; Docker,
     * systemd, and the cron recipe all start a fresh one.
     *
     * This writes the signal queue:restart writes rather than calling it: a
     * plugin can be disabled while the application is still starting (its
     * folder is gone), and calling Artisan then builds the command list
     * before KomaEngine's own commands are loaded, losing them for that run.
     */
    protected function restartQueueWorkers(): void
    {
        try {
            app(Repository::class)->forever('illuminate:queue:restart', Carbon::now()->getTimestamp());
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * A cached route file lists the routes of the plugins enabled when it was
     * built. Drop it, as saving new permalinks does, so the next request
     * loads the routes of the plugins enabled now.
     */
    protected function clearRouteCache(): void
    {
        // What route:clear does, without calling Artisan (see restartQueueWorkers).
        try {
            if (app()->routesAreCached()) {
                unlink(app()->getCachedRoutesPath());
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @return array<string, array{stage: string, message: string, at: string}>
     */
    public function failures(): array
    {
        $failures = $this->settings->get('plugin_failures', []);

        return is_array($failures) ? $failures : [];
    }

    public function clearFailure(string $slug): void
    {
        $failures = $this->failures();

        if (! isset($failures[$slug])) {
            return;
        }

        unset($failures[$slug]);
        $this->settings->set('plugin_failures', $failures);
    }

    /**
     * Register and boot every enabled plugin. Safe to call once per request;
     * a plugin that throws is skipped so one bad plugin cannot take down the
     * whole site. It is disabled, unless it guards access; see
     * {@see recordFailure()}.
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        $plugins = [];
        $enabled = $this->enabledSlugs();
        $this->syncRecordedGuards($enabled);

        foreach ($enabled as $slug) {
            $manifest = $this->discover()[$slug] ?? null;

            if ($manifest === null) {
                $this->recordFailure($slug, 'loading', $this->rejectionReason($slug) ?? 'The plugin manifest could not be found.');

                continue;
            }

            $compatibility = ExtensionCompatibility::evaluate($manifest);

            if (! $compatibility['compatible']) {
                $this->recordFailure($slug, 'compatibility', implode(' ', $compatibility['issues']));

                continue;
            }

            $views = $manifest['path'].DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'views';
            if (is_dir($views)) {
                View::addNamespace($slug, $views);
            }

            try {
                $instance = $this->instantiate($slug);
                $instance->register();
                $plugins[$slug] = $instance;
            } catch (Throwable $e) {
                report($e);
                $this->recordFailure($slug, 'register', $e->getMessage());
            }
        }

        foreach ($plugins as $slug => $instance) {
            try {
                $instance->boot();
            } catch (Throwable $e) {
                report($e);
                $this->recordFailure($slug, 'boot', $e->getMessage());
            }
        }
    }

    /**
     * The handle an enabled plugin uses to register admin pages and Livewire
     * components; see {@see PluginContext}.
     */
    public function context(string $slug): PluginContext
    {
        if (isset($this->contexts[$slug])) {
            return $this->contexts[$slug];
        }

        $manifest = $this->discover()[$slug] ?? null;

        if ($manifest === null || ! $this->isEnabled($slug)) {
            throw new RuntimeException("Plugin [{$slug}] is not installed and enabled.");
        }

        return $this->contexts[$slug] = new PluginContext(
            $slug,
            $manifest['path'],
            app(AdminPages::class),
            app(PluginCapabilities::class),
            app(PluginRoutes::class),
            app(PluginConsole::class),
            app(AccountSections::class),
            $this->settings,
        );
    }

    protected function instantiate(string $slug): Plugin
    {
        if (isset($this->instances[$slug])) {
            return $this->instances[$slug];
        }

        $manifest = $this->discover()[$slug] ?? null;

        if ($manifest === null) {
            throw new RuntimeException("Plugin [{$slug}] is not installed.");
        }

        // Resolved and checked to lie inside the plugin's folder by readManifest().
        $entry = $manifest['entry_path'];

        if (! class_exists($manifest['class']) && is_file($entry)) {
            require_once $entry;
        }

        if (! class_exists($manifest['class'])) {
            throw new RuntimeException("Plugin entry class [{$manifest['class']}] could not be loaded.");
        }

        $instance = app($manifest['class']);

        if (! $instance instanceof Plugin) {
            throw new RuntimeException("Plugin entry class [{$manifest['class']}] must implement the plugin contract.");
        }

        return $this->instances[$slug] = $instance;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function readManifest(string $dir, string $source = 'bundled'): ?array
    {
        $file = $dir.DIRECTORY_SEPARATOR.'plugin.json';

        if (! is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);
        $guardsAccess = is_array($data) && ($data['guards_access'] ?? false) === true;

        if (! is_array($data) || array_is_list($data)) {
            $this->reject($dir, null, 'Its plugin.json is not a valid JSON object.', false, $source);

            return null;
        }

        $slug = $data['slug'] ?? Str::slug(basename($dir));
        $slugProblem = ManifestRules::slugProblem($slug);

        if ($slugProblem !== null) {
            $this->reject($dir, is_string($slug) ? $slug : null, $slugProblem, $guardsAccess, $source);

            return null;
        }

        if (! is_string($data['class'] ?? null) || $data['class'] === ''
            || ! is_string($data['entry'] ?? null) || $data['entry'] === '') {
            $this->reject($dir, $slug, 'Its plugin.json needs a "class" and an "entry" file.', $guardsAccess, $source);

            return null;
        }

        $entryPath = $this->containedEntry($dir, $data['entry']);

        if ($entryPath === null) {
            $this->reject($dir, $slug, 'The entry file "'.ManifestRules::printable($data['entry']).'" is not a file inside the plugin\'s folder.', $guardsAccess, $source);

            return null;
        }

        $requirements = is_array($data['requires'] ?? null) ? $data['requires'] : [];

        return [
            'slug' => $slug,
            'name' => $data['name'] ?? Str::headline($slug),
            'description' => $data['description'] ?? '',
            'version' => $data['version'] ?? '1.0.0',
            'author' => $data['author'] ?? '',
            'class' => $data['class'],
            'entry' => $data['entry'],
            'entry_path' => $entryPath,
            'path' => $dir,
            'source' => $source,
            'requires' => [
                'koma' => $requirements['koma'] ?? $data['requires_koma'] ?? null,
                'php' => $requirements['php'] ?? $data['requires_php'] ?? null,
            ],
            'guards_access' => $guardsAccess,
        ];
    }

    /**
     * The real path of a plugin's entry file, only when it is a regular file
     * inside the plugin's own folder (after following any links).
     */
    protected function containedEntry(string $dir, string $entry): ?string
    {
        if (str_contains($entry, "\0") || preg_match('#\A(?:[/\\\\]|[A-Za-z]:)#', $entry) === 1) {
            return null;
        }

        $base = realpath($dir);
        $target = realpath($dir.DIRECTORY_SEPARATOR.$entry);

        if ($base === false || $target === false || ! str_starts_with($target, $base.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return is_file($target) ? $target : null;
    }

    /**
     * The installed plugin whose folder holds a callback's code, or null when
     * the code lives anywhere else (core, a test, an unreadable callable).
     */
    public function ownerOf(callable $callback): ?string
    {
        try {
            $reflection = match (true) {
                $callback instanceof Closure => new ReflectionFunction($callback),
                is_string($callback) && str_contains($callback, '::') => new ReflectionMethod($callback),
                is_string($callback) => new ReflectionFunction($callback),
                is_array($callback) => new ReflectionMethod($callback[0], $callback[1]),
                default => new ReflectionMethod($callback, '__invoke'),
            };
        } catch (ReflectionException) {
            return null;
        }

        $file = $reflection->getFileName();
        $file = $file === false ? false : realpath($file);
        if ($file === false) {
            return null;
        }

        foreach ($this->discover() as $slug => $manifest) {
            $root = realpath($manifest['path']);

            if ($root !== false && str_starts_with($file, $root.DIRECTORY_SEPARATOR)) {
                return $slug;
            }
        }

        return null;
    }

    /**
     * Record that an enabled plugin failed while serving a request, without
     * disabling it. The Plugins screen shows the failure until an operator
     * clears it or enables the plugin again. A failure identical to the one
     * already recorded is not written again, so a plugin that fails on every
     * request does not write to the database on every request.
     */
    public function recordRuntimeFailure(string $slug, string $stage, string $message): void
    {
        $existing = $this->failures()[$slug] ?? null;
        $message = $this->failureMessage($message);

        if (($existing['stage'] ?? null) === $stage && ($existing['message'] ?? null) === $message) {
            return;
        }

        $this->storeFailure($slug, $stage, $message);
    }

    /**
     * Record that a plugin failed while starting and disable it, as a failing
     * `register()` does. A plugin whose manifest declares `guards_access`
     * stays enabled instead, since disabling it would open every chapter it
     * restricts: while it is in {@see failedGuards()},
     * {@see \App\Publishing\ChapterAccess} denies every chapter. That holds
     * for a process that cannot find the manifest at all, such as a container
     * missing a folder copied into another by hand, when the slug was
     * recorded as a guard. A later process that boots it cleanly serves its
     * chapters again, and staff disabling it opens them.
     */
    public function recordFailure(string $slug, string $stage, string $message): void
    {
        if ($this->guardsAccess($slug) && $this->isEnabled($slug)) {
            $this->failedGuards[$slug] = ['stage' => $stage, 'message' => $this->failureMessage($message)];
            $this->recordRuntimeFailure($slug, $stage, $message);

            return;
        }

        $this->storeFailure($slug, $stage, $this->failureMessage($message));
        $this->disable($slug);
    }

    /**
     * Whether the plugin with this slug guards chapter access, including a
     * folder that did not load because another folder uses its slug, and a
     * slug recorded as a guard whose manifest this process cannot find:
     * failing such a plugin closed keeps the chapters it restricts closed.
     */
    protected function guardsAccess(string $slug): bool
    {
        if ($this->discover()[$slug]['guards_access'] ?? false) {
            return true;
        }

        if (! isset($this->discover()[$slug]) && in_array($slug, $this->recordedGuards(), true)) {
            return true;
        }

        foreach ($this->rejected as $rejected) {
            if ($rejected['slug'] === $slug && $rejected['guards_access']) {
                return true;
            }
        }

        return false;
    }

    /**
     * The enabled plugins that guard access and failed while starting in this
     * process, keyed by slug.
     *
     * @return array<string, array{stage: string, message: string}>
     */
    public function failedGuards(): array
    {
        return $this->failedGuards;
    }

    /**
     * The failed guards no plugin folder in this process claims: their
     * manifest could not be found. Neither the plugin list nor the folders
     * that did not load show them, so the Plugins screen lists them apart.
     *
     * @return array<string, array{stage: string, message: string}>
     */
    public function missingGuards(): array
    {
        $claimed = array_keys($this->discover());

        foreach ($this->rejected as $rejected) {
            if ($rejected['slug'] !== null) {
                $claimed[] = $rejected['slug'];
            }
        }

        return array_diff_key($this->failedGuards, array_flip($claimed));
    }

    protected function storeFailure(string $slug, string $stage, string $message): void
    {
        $failures = $this->failures();
        $failures[$slug] = [
            'stage' => $stage,
            'message' => $message,
            'at' => now()->toIso8601String(),
        ];

        $this->settings->set('plugin_failures', $failures);
    }

    protected function failureMessage(string $message): string
    {
        return Str::limit($message !== '' ? $message : 'Unknown plugin error.', 240, '');
    }
}
