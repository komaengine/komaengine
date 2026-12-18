<?php

use App\Engine\Account\AccountSections;
use App\Engine\Plugins\PluginCapabilities;
use App\Engine\Plugins\PluginConsole;
use App\Engine\Plugins\PluginManager;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\SiteTag;
use KomaEngine\PremiumChapters\StripeCredentials;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\CaseInsensitiveArray;
use Stripe\WebhookSignature;
use Tests\Support\Buckets;

// Test files load before KomaEngine boots the module, so load its classes and
// the bundled Stripe SDK here, as the entry file does.
require_once dirname(__DIR__, 2).'/vendor/autoload.php';

// Plain words, never a real provider's key format.
const PREMIUM_TEST_SECRET_KEY = 'plain-fixture-secret-wxyz';
const PREMIUM_TEST_SIGNING_SECRET = 'plain-fixture-signing-text';

/** The module's tables, in migration order. */
const PREMIUM_CHAPTERS_TABLES = [
    'plugin_premium_chapters_series_defaults',
    'plugin_premium_chapters_chapter_prices',
    'plugin_premium_chapters_subscriptions',
    'plugin_premium_chapters_entitlements',
    'plugin_premium_chapters_webhook_events',
];

/**
 * Enable the module as the Plugins screen does (running its migrations), then
 * boot it and load the route files as the next request would.
 */
function enablePremiumChapters(): void
{
    expect(app(PluginManager::class)->enable('premium-chapters'))->toBeTrue();

    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(PluginCapabilities::class);
    app()->forgetInstance(PluginRoutes::class);
    app()->forgetInstance(PluginConsole::class);
    // The account page's sections, which the module adds to while it boots.
    app()->forgetInstance(AccountSections::class);
    app(PluginManager::class)->boot();

    // Artisan and the scheduler start again, with the module's command.
    app(Kernel::class)->setArtisan(null);
    app()->forgetInstance(Schedule::class);

    app()->call((new ReflectionProperty(RouteServiceProvider::class, 'alwaysLoadRoutesUsing'))->getValue());
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

/**
 * Stands in for Stripe: answers every request with one status and JSON body,
 * or throws, and records what was sent.
 */
final class FakeStripeHttp implements ClientInterface
{
    /** @var list<array{method: string, url: string, headers: array<int, string>, params: array<string, mixed>}> */
    public array $requests = [];

    /** @param  array<string, mixed>  $body */
    public function __construct(
        private readonly int $status = 200,
        private readonly array $body = [],
        private readonly ?Throwable $throw = null,
    ) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = ['method' => $method, 'url' => $absUrl, 'headers' => $headers, 'params' => (array) $params];

        if ($this->throw !== null) {
            throw $this->throw;
        }

        return [json_encode($this->body, JSON_THROW_ON_ERROR), $this->status, new CaseInsensitiveArray([])];
    }
}

/**
 * Stands in for Stripe with an answer per request, keyed "METHOD /v1/path"
 * (no query string): a JSON body, `[status, body]`, or a closure given the
 * parameters sent that returns either. Anything else is Stripe's 404. Records
 * what was sent, with GET parameters read from the query string.
 */
final class RoutedStripeHttp implements ClientInterface
{
    /** @var list<array{method: string, path: string, params: array<string, mixed>}> */
    public array $requests = [];

    /** @param  array<string, array<string, mixed>|Closure>  $routes */
    public function __construct(public array $routes = []) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        parse_str((string) parse_url($absUrl, PHP_URL_QUERY), $query);
        $params = array_replace($query, (array) $params);
        $this->requests[] = ['method' => strtoupper($method), 'path' => $path, 'params' => $params];

        $answer = $this->routes[strtoupper($method).' '.$path] ?? null;
        if ($answer instanceof Closure) {
            $answer = $answer($params);
        }

        [$status, $body] = match (true) {
            $answer === null => [404, ['error' => ['type' => 'invalid_request_error', 'message' => 'No such object.']]],
            array_is_list($answer) && count($answer) === 2 && is_int($answer[0]) => $answer,
            default => [200, $answer],
        };

        return [json_encode($body, JSON_THROW_ON_ERROR), $status, new CaseInsensitiveArray([])];
    }

    /** @return list<string> "METHOD /v1/path" for each request, in order */
    public function sent(): array
    {
        return array_map(fn (array $request): string => $request['method'].' '.$request['path'], $this->requests);
    }
}

function routedStripe(array $routes = []): RoutedStripeHttp
{
    $stripe = new RoutedStripeHttp($routes);
    ApiRequestor::setHttpClient($stripe);

    return $stripe;
}

/**
 * A Stripe list as the API returns one.
 *
 * @param  list<array<string, mixed>>  $data
 * @return array<string, mixed>
 */
function stripeList(string $url, array $data = []): array
{
    return ['object' => 'list', 'url' => $url, 'has_more' => false, 'data' => $data];
}

/**
 * A subscription as Stripe returns it for one this module started, with the
 * period end on its item as API versions since 2025 have it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function stripeSubscription(User $user, string $status = 'active', array $overrides = []): array
{
    return array_replace([
        'id' => 'sub_fixture_'.$user->id,
        'object' => 'subscription',
        'customer' => 'cus_fixture_'.$user->id,
        'status' => $status,
        'cancel_at_period_end' => false,
        'metadata' => [...SiteTag::metadata(), 'koma_user_id' => (string) $user->id],
        'items' => ['object' => 'list', 'data' => [[
            'id' => 'si_fixture_'.$user->id,
            'object' => 'subscription_item',
            'current_period_end' => now()->addMonth()->getTimestamp(),
        ]]],
    ], $overrides);
}

/** A monthly USD 9.99 plan already saved, as Settings saves one. */
function savePremiumPlan(): void
{
    app(Settings::class)->set('plugin.premium-chapters.plan', [
        'name' => 'All paid chapters',
        'amount' => 999,
        'currency' => 'usd',
        'interval' => 'month',
        'product' => 'prod_fixture_plan',
        'price' => 'price_fixture_plan',
    ]);
}

/**
 * A public series with a chapter priced at USD 1.99 (three page images) and
 * a free one, readers, an editor, and Stripe keys saved. The module must be
 * enabled first.
 */
function seedPremiumSite(): stdClass
{
    // A local fake, or the S3 test server with KOMA_TEST_MEDIA=s3.
    Buckets::fakeMedia();
    $site = new stdClass;

    $site->series = Series::create(['title' => 'Ink Harbor', 'slug' => 'ink-harbor', 'content_rating' => 'safe', 'is_public' => true]);
    $site->paid = Chapter::create(['series_id' => $site->series->id, 'number' => 1, 'title' => 'Low Tide', 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subDay()]);
    $site->free = Chapter::create(['series_id' => $site->series->id, 'number' => 2, 'title' => 'High Tide', 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subHour()]);
    $site->pages = collect([1, 2, 3])->map(function (int $number) use ($site): Page {
        Storage::disk('media')->put("pages/ink-{$number}.jpg", "page-bytes-{$number}");

        return Page::create(['chapter_id' => $site->paid->id, 'sort_order' => $number, 'image_path' => "pages/ink-{$number}.jpg"]);
    });

    foreach (['reader' => 'Member', 'buyer' => 'Member', 'editor' => 'Editor', 'moderator' => 'Moderator'] as $name => $role) {
        $site->{$name} = User::factory()->create();
        $site->{$name}->assignRole($role);
    }

    app(Settings::class)->set('plugin.premium-chapters.currency', 'usd');
    ChapterPrice::create(['chapter_id' => $site->paid->id, 'price' => 199, 'currency' => 'usd']);
    StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, PREMIUM_TEST_SECRET_KEY);
    StripeCredentials::forSite()->store(StripeCredentials::WEBHOOK_SECRET, PREMIUM_TEST_SIGNING_SECRET);

    return $site;
}

function premiumReaderUrl(Chapter $chapter): string
{
    return route('reader', [$chapter->series, $chapter->displayNumber()]);
}

/**
 * A Checkout Session as Stripe returns it once paid for, as the module
 * creates them.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paidSession(User $user, Chapter $chapter, array $overrides = []): array
{
    return array_replace([
        'id' => "cs_fixture_{$user->id}_{$chapter->id}",
        'object' => 'checkout.session',
        'mode' => 'payment',
        'status' => 'complete',
        'payment_status' => 'paid',
        'amount_total' => 199,
        'currency' => 'usd',
        'payment_intent' => 'pi_fixture',
        'client_reference_id' => (string) $user->id,
        'metadata' => [
            ...SiteTag::metadata(),
            'koma_user_id' => (string) $user->id,
            'koma_chapter_id' => (string) $chapter->id,
        ],
    ], $overrides);
}

/**
 * Metadata as another KomaEngine site on the same Stripe account tags its
 * sales: this module's name with another site's tag.
 *
 * @param  array<string, string>  $ids
 * @return array<string, string>
 */
function anotherSiteMetadata(array $ids = []): array
{
    return ['koma_plugin' => 'premium-chapters', SiteTag::KEY => 'another-site-tag', ...$ids];
}

/**
 * @param  array<string, mixed>  $object
 * @return array<string, mixed>
 */
function stripeEvent(string $type, array $object, string $id = 'evt_fixture_1'): array
{
    return ['id' => $id, 'object' => 'event', 'type' => $type, 'livemode' => false, 'created' => time(), 'data' => ['object' => $object]];
}

/**
 * POST an event to the module's webhook as Stripe does: the raw JSON body
 * (or `$body`), signed with the given secret (none sends no signature
 * header) over the body sent, or over `$signed` instead.
 *
 * @param  array<string, mixed>  $event
 */
function postStripeEvent(TestCase $test, array $event, ?string $secret = PREMIUM_TEST_SIGNING_SECRET, ?int $timestamp = null, ?string $body = null, ?string $signed = null): TestResponse
{
    $payload = json_encode($event, JSON_THROW_ON_ERROR);
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($secret !== null) {
        $server['HTTP_STRIPE_SIGNATURE'] = WebhookSignature::generateSignatureHeader($signed ?? $body ?? $payload, $secret, $timestamp);
    }

    return $test->call('POST', route('webhook.premium-chapters.stripe'), [], [], [], $server, $body ?? $payload);
}
