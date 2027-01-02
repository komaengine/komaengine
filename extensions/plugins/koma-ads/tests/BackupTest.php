<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Recovery\MySqlSiteBackupDumper;
use App\Recovery\SiteBackupCreator;
use App\Recovery\SiteBackupRestorer;
use App\Recovery\SiteBackupVerifier;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use KomaEngine\KomaAds\Totals;

require_once __DIR__.'/Support/helpers.php';

// Its own SQLite file instead of the in-memory database: a full-site backup
// copies the database file, as KomaEngine's own backup tests do.
uses(Tests\TestCase::class);

final class KomaAdsBackupMaintenance implements MaintenanceMode
{
    private bool $active = false;

    public function activate(array $payload): void
    {
        $this->active = true;
    }

    public function deactivate(): void
    {
        $this->active = false;
    }

    public function active(): bool
    {
        return $this->active;
    }

    public function data(): array
    {
        return [];
    }
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/koma-ads-backup-'.bin2hex(random_bytes(8));
    // An installed extension, as a directory install leaves it.
    $this->plugins = $this->root.'/installed-plugins';
    $this->database = $this->root.'/source.sqlite';
    File::ensureDirectoryExists($this->root.'/media');
    File::ensureDirectoryExists($this->root.'/private');
    File::ensureDirectoryExists($this->root.'/themes/aozora');
    File::put($this->root.'/themes/aozora/theme.json', json_encode(['slug' => 'aozora', 'name' => 'Aozora', 'version' => '1.0.0'], JSON_THROW_ON_ERROR));
    File::copyDirectory(app(PluginManager::class)->installedPath('koma-ads'), $this->plugins.'/koma-ads');
    touch($this->database);

    $this->priorConfig = collect([
        'database.default', 'database.connections.sqlite.database', 'filesystems.disks.media.root',
        'filesystems.disks.local.root', 'koma.paths.themes', 'koma.paths.installed_plugins',
    ])->mapWithKeys(fn (string $key) => [$key => config($key)])->all();
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $this->database,
        'filesystems.disks.media.root' => $this->root.'/media',
        'filesystems.disks.local.root' => $this->root.'/private',
        'koma.paths.themes' => $this->root.'/themes',
        'koma.paths.installed_plugins' => $this->plugins,
    ]);
    DB::purge('sqlite');
    Cache::flush();
    app()->forgetInstance(PluginManager::class);
    Artisan::call('migrate', ['--force' => true]);

    $this->maintenance = new KomaAdsBackupMaintenance;
    app()->instance(MaintenanceMode::class, $this->maintenance);
    $this->secretBundle = $this->root.'/operator-secrets.age';
    File::put($this->secretBundle, 'age-encrypted-fixture-content');
});

afterEach(function () {
    DB::disconnect('sqlite');
    config($this->priorConfig);
    DB::purge('sqlite');
    Cache::flush();
    app()->forgetInstance(MaintenanceMode::class);
    app()->forgetInstance(PluginManager::class);
    File::deleteDirectory($this->root);
});

test('a full-site backup keeps the ads and the plugin', function () {
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    expect(app(PluginManager::class)->enable('koma-ads'))->toBeTrue();
    app()->forgetInstance(PluginManager::class);
    app(PluginManager::class)->boot();
    $code = "<script>window.a = \"1 && 2\";</script>\n<ins data-ad='é'></ins>";
    komaAd(['code' => $code, 'spots' => ['home', 'reader-between'], 'starts_on' => '2027-06-01']);

    $banner = komaBanner(['name' => 'Sponsor', 'spots' => ['home']]);
    $image = Storage::disk('media')->get($banner->image);
    Totals::add($banner, 'views');

    $backup = (new SiteBackupCreator(
        $this->maintenance,
        app(ThemeManager::class),
        app(PluginManager::class),
        app(SiteBackupVerifier::class),
        app(MySqlSiteBackupDumper::class),
    ))->create($this->root.'/backup', $this->secretBundle);
    (new SiteBackupRestorer(app(SiteBackupVerifier::class)))->restore($this->root.'/backup', $this->root.'/restored', true);

    $restored = new PDO('sqlite:'.$this->root.'/restored/database/database.sqlite');
    $ads = $restored->query('select code, spots, starts_on from plugin_koma_ads_ads where image is null')->fetchAll(PDO::FETCH_ASSOC);
    $migrations = $restored->query("select count(*) from migrations where migration like '%plugin_koma_ads%'")->fetchColumn();

    expect($ads)->toBe([['code' => $code, 'spots' => '["home","reader-between"]', 'starts_on' => '2027-06-01']])
        ->and((int) $migrations)->toBe(2)
        ->and($restored->query('select ad_id, views, clicks from plugin_koma_ads_totals')->fetchAll(PDO::FETCH_NUM))->toBe([[$banner->id, 1, 0]])
        ->and(File::get($this->root.'/restored/storage/app/media/'.$restored->query('select image from plugin_koma_ads_ads where image is not null')->fetchColumn()))->toBe($image)
        ->and(collect($backup->manifest['release']['extensions'])->firstWhere('name', 'koma-ads')['kind'])->toBe('plugin')
        ->and(File::exists($this->root.'/restored/release/extensions/plugins/koma-ads/koma-ads.php'))->toBeTrue();
});
