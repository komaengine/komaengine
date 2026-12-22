<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\User;
use App\Recovery\MySqlSiteBackupDumper;
use App\Recovery\SiteBackupCreator;
use App\Recovery\SiteBackupRestorer;
use App\Recovery\SiteBackupVerifier;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\SeriesDefault;
use KomaEngine\PremiumChapters\Models\Subscription;
use KomaEngine\PremiumChapters\Models\WebhookEvent;
use KomaEngine\PremiumChapters\StripeCredentials;

require_once __DIR__.'/Support/helpers.php';

// Its own SQLite file instead of the in-memory database: a full-site backup
// copies the database file, as KomaEngine's own backup tests do.
uses(Tests\TestCase::class);

final class PremiumChaptersBackupMaintenance implements MaintenanceMode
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

const BACKUP_SECRET_KEY = 'plain-fixture-secret-wxyz';

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/premium-chapters-backup-'.bin2hex(random_bytes(8));
    // An installed extension, as a directory install leaves it.
    $this->plugins = $this->root.'/installed-plugins';
    $this->database = $this->root.'/source.sqlite';
    File::ensureDirectoryExists($this->root.'/media');
    File::ensureDirectoryExists($this->root.'/private');
    File::ensureDirectoryExists($this->root.'/themes/aozora');
    File::put($this->root.'/themes/aozora/theme.json', json_encode(['slug' => 'aozora', 'name' => 'Aozora', 'version' => '1.0.0'], JSON_THROW_ON_ERROR));
    File::copyDirectory(app(PluginManager::class)->installedPath('premium-chapters'), $this->plugins.'/premium-chapters');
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

    $this->maintenance = new PremiumChaptersBackupMaintenance;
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

test('a full-site backup keeps the module\'s data and still verifies once the module is removed', function () {
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    expect(app(PluginManager::class)->enable('premium-chapters'))->toBeTrue();

    $reader = User::factory()->create();
    $series = Series::create(['title' => 'Salt Roads', 'slug' => 'salt-roads', 'content_rating' => 'safe', 'is_public' => true]);
    $chapter = Chapter::create(['series_id' => $series->id, 'number' => 1, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()]);
    SeriesDefault::create(['series_id' => $series->id, 'price' => 349, 'currency' => 'usd', 'early_access_days' => 14]);
    ChapterPrice::create(['chapter_id' => $chapter->id, 'price' => 199, 'currency' => 'usd']);
    $subscription = Subscription::create([
        'user_id' => $reader->id, 'stripe_customer_id' => 'cus_fixture', 'stripe_subscription_id' => 'sub_fixture',
        'status' => 'active', 'current_period_end' => now()->addMonth(),
    ]);
    Entitlement::create([
        'user_id' => $reader->id, 'kind' => Entitlement::KIND_CHAPTER, 'chapter_id' => $chapter->id,
        'source' => 'purchase', 'stripe_object_id' => 'cs_fixture', 'granted_at' => now(),
    ]);
    WebhookEvent::create(['stripe_event_id' => 'evt_fixture', 'type' => 'checkout.session.completed', 'received_at' => now(), 'processed_at' => now()]);
    app(Settings::class)->set('plugin.premium-chapters.currency', 'usd');
    StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, BACKUP_SECRET_KEY);

    $backupPath = $this->root.'/backup';
    $target = $this->root.'/restored';
    $backup = (new SiteBackupCreator(
        $this->maintenance,
        app(ThemeManager::class),
        app(PluginManager::class),
        app(SiteBackupVerifier::class),
        app(MySqlSiteBackupDumper::class),
    ))->create($backupPath, $this->secretBundle);
    (new SiteBackupRestorer(app(SiteBackupVerifier::class)))->restore($backupPath, $target, true);

    $restored = new PDO('sqlite:'.$target.'/database/database.sqlite');
    $column = fn (string $sql) => $restored->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    $storedSecret = json_decode($column("select value from settings where key = 'plugin.premium-chapters.stripe_secret_key'")[0], true);
    $module = collect($backup->manifest['release']['extensions'])->firstWhere('name', 'premium-chapters');

    expect($module['kind'])->toBe('plugin')
        ->and(File::get($target.'/release/extensions/plugins/premium-chapters/plugin.json'))
        ->toBe(File::get($this->plugins.'/premium-chapters/plugin.json'))
        ->and(File::exists($target.'/release/extensions/plugins/premium-chapters/vendor/autoload.php'))->toBeTrue()
        ->and($column('select price from plugin_premium_chapters_series_defaults'))->toEqual([349])
        ->and($column('select price from plugin_premium_chapters_chapter_prices'))->toEqual([199])
        ->and($column('select stripe_subscription_id from plugin_premium_chapters_subscriptions'))->toBe(['sub_fixture'])
        ->and($column('select stripe_object_id from plugin_premium_chapters_entitlements'))->toBe(['cs_fixture'])
        ->and($column('select stripe_event_id from plugin_premium_chapters_webhook_events'))->toBe(['evt_fixture'])
        ->and($column("select count(*) from migrations where migration like '%plugin_premium_chapters%'"))->toEqual([6])
        ->and(Crypt::decryptString($storedSecret))->toBe(BACKUP_SECRET_KEY);
    $restored = null;

    // Removed by hand while still listed as enabled: KomaEngine boots
    // without it and says why. It guards access, so it stays enabled and
    // every chapter stays closed until staff disable it or put it back,
    // and the backup still verifies.
    File::deleteDirectory($this->plugins.'/premium-chapters');
    app()->forgetInstance(PluginManager::class);
    app(PluginManager::class)->boot();

    expect(app(PluginManager::class)->failures()['premium-chapters']['message'] ?? null)->toBe('The plugin manifest could not be found.')
        ->and(app(PluginManager::class)->isEnabled('premium-chapters'))->toBeTrue()
        ->and(array_keys(app(PluginManager::class)->failedGuards()))->toBe(['premium-chapters'])
        ->and(app(PluginManager::class)->migrationPaths())->toBe([])
        ->and(app(SiteBackupVerifier::class)->verify($backupPath)->manifest)->toBe($backup->manifest)
        ->and(Artisan::call('migrate', ['--force' => true]))->toBe(0);
});
