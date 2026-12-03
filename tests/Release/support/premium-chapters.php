<?php

/*
 * Steps inside the site for tests/Release/premium-chapters-smoke.sh:
 *
 *   enable    Enable Premium Chapters, as Plugins → Enable does (its
 *             migrations run).
 *   seed      What a site that sells chapters holds: the currency, a series
 *             with an early-access default, a paid chapter (USD 1.99), and a
 *             reader's unlock. No Stripe keys.
 *   state     JSON: where the plugin was found, its version, whether it is
 *             enabled, its failures, its tables' row counts, and which of
 *             its settings exist (names only).
 *   pages     As the administrator, Sales, Pricing, and Settings answer 200;
 *             as a guest, the paid chapter answers 403 saying it is paid.
 *   booted    This process booted the plugin (run it in the worker).
 */

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$root = getenv('KOMA_APP_ROOT') ?: getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

const SLUG = 'premium-chapters';
const TABLES = [
    'plugin_premium_chapters_series_defaults',
    'plugin_premium_chapters_chapter_prices',
    'plugin_premium_chapters_subscriptions',
    'plugin_premium_chapters_entitlements',
    'plugin_premium_chapters_webhook_events',
];

function fail(string $message): never
{
    fwrite(STDERR, "premium-chapters smoke: {$message}\n");
    exit(1);
}

set_exception_handler(fn (Throwable $exception) => fail($exception::class.': '.$exception->getMessage()));

$plugins = app(PluginManager::class);

switch ($argv[1] ?? '') {
    case 'enable':
        $plugins->enable(SLUG) || fail('Premium Chapters could not be enabled.');
        echo "premium-chapters: enabled\n";
        break;

    case 'seed':
        $plugins->isEnabled(SLUG) || fail('enable Premium Chapters before seeding.');
        $series = Series::create(['title' => 'Salt Roads', 'slug' => 'salt-roads', 'content_rating' => 'safe', 'is_public' => true]);
        $chapter = Chapter::create(['series_id' => $series->id, 'number' => 1, 'title' => 'Paid Tide',
            'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subDay()]);
        $reader = User::create(['name' => 'Smoke Reader', 'email' => 'smoke-reader@koma.test', 'password' => bcrypt(bin2hex(random_bytes(16)))]);
        $reader->assignRole('Member');
        app(Settings::class)->set('plugin.premium-chapters.currency', 'usd');
        $now = now();
        DB::table('plugin_premium_chapters_series_defaults')->insert(['series_id' => $series->id, 'price' => 349,
            'currency' => 'usd', 'early_access_days' => 14, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('plugin_premium_chapters_chapter_prices')->insert(['chapter_id' => $chapter->id, 'price' => 199,
            'currency' => 'usd', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('plugin_premium_chapters_entitlements')->insert(['user_id' => $reader->id, 'kind' => 'chapter',
            'chapter_id' => $chapter->id, 'source' => 'purchase', 'stripe_object_id' => 'cs_smoke_fixture',
            'granted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        echo "premium-chapters: seeded a paid chapter (USD 1.99), a series default, and one reader's unlock\n";
        break;

    case 'state':
        $manifest = $plugins->discover()[SLUG] ?? null;
        $rows = [];
        foreach (TABLES as $table) {
            $rows[$table] = Schema::hasTable($table) ? DB::table($table)->count() : null;
        }
        echo json_encode([
            'source' => $manifest['source'] ?? null,
            'version' => $manifest['version'] ?? null,
            'enabled' => $plugins->isEnabled(SLUG),
            'failures' => array_keys($plugins->failures()),
            'rows' => $rows,
            'settings' => DB::table('settings')->where('key', 'like', 'plugin.premium-chapters.%')->orderBy('key')->pluck('key')->all(),
        ], JSON_UNESCAPED_SLASHES)."\n";
        break;

    case 'pages':
        $kernel = app(HttpKernel::class);
        $admin = User::query()->where('email', getenv('KOMA_SMOKE_ADMIN_EMAIL') ?: 'process-owner@koma.test')->first()
            ?? fail('the administrator is missing.');
        foreach (['sales', 'pricing', 'settings'] as $page) {
            Auth::guard('web')->setUser($admin);
            $response = $kernel->handle(Request::create("/admin/plugins/premium-chapters/{$page}"));
            $response->getStatusCode() === 200 && str_contains((string) $response->getContent(), 'Premium Chapters')
                || fail("the {$page} page answered {$response->getStatusCode()}.");
        }
        Auth::guard('web')->forgetUser();
        $chapter = Chapter::query()->whereHas('series', fn ($query) => $query->where('slug', 'salt-roads'))->firstOrFail();
        $response = $kernel->handle(Request::create(route('reader', [$chapter->series, $chapter->displayNumber()], false)));
        $response->getStatusCode() === 403
            && str_contains((string) $response->getContent(), 'This chapter is paid and not on sale right now.')
            || fail("the paid chapter answered {$response->getStatusCode()} without the paid message.");
        echo "premium-chapters: Sales, Pricing, and Settings answer the administrator; the paid chapter is locked for a guest (\"This chapter is paid and not on sale right now.\")\n";
        break;

    case 'booted':
        $class = (string) ($plugins->discover()[SLUG]['class'] ?? '');
        ($plugins->isEnabled(SLUG) && $class !== '' && class_exists($class, false)) || fail('Premium Chapters is not booted here.');
        echo "premium-chapters: enabled and booted in this process ({$class})\n";
        break;

    default:
        fail('usage: enable | seed | state | pages | booted');
}
