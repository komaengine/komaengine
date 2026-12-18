<?php

use App\Engine\Plugins\PluginCapabilities;
use App\Engine\Plugins\PluginManager;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\Settings;
use App\Engine\Settings\SettingsConfigBridge;
use App\Livewire\Admin\Settings as SettingsComponent;
use App\Media\MediaCdn;
use App\Media\PublicMedia;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterPageService;
use App\Support\Koma;
use App\Support\MatureContentAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Koma\Plugins\MembersOnly\MembersOnlyChapters;
use Livewire\Livewire;
use Tests\Support\Buckets;

uses(RefreshDatabase::class);

// CDN URL rewriting (S12, rule E of O5): with a CDN set, media that is public
// to everyone is linked on the CDN with a version and sent with
// `public, max-age=3600` and no cookies; everything else keeps this site's
// URL and `private, no-store`. Without a CDN every URL and header is as
// before (MediaDeliveryTest keeps the exact local header sets).

const MEDIA_CDN = 'https://cdn.koma.test';

/** A 1×1 PNG, so the served content type is a real image type. */
const MEDIA_CDN_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
        'mature_gate' => true,
    ]);

    $this->series = Series::create([
        'title' => 'Open Sky',
        'slug' => 'open-sky',
        'content_rating' => 'safe',
        'is_public' => true,
        'cover_path' => 'covers/sky/cover.png',
        'cover_thumbnail_path' => 'covers/sky/thumb.png',
    ]);
    $this->chapter = Chapter::create([
        'series_id' => $this->series->id,
        'number' => 1,
        'status' => Chapter::STATUS_PUBLISHED,
        'published_at' => now()->subHour(),
    ]);
    $this->page = Page::create([
        'chapter_id' => $this->chapter->id,
        'sort_order' => 1,
        'image_path' => 'pages/sky-1.png',
    ]);
    $this->logo = 'branding/logo-'.str_repeat('a', 32).'.png';
    app(Settings::class)->set('branding_logo', ['path' => $this->logo, 'width' => 1, 'height' => 1, 'mime' => 'image/png']);

    foreach (['covers/sky/cover.png', 'covers/sky/thumb.png', 'pages/sky-1.png', $this->logo] as $file) {
        Storage::disk('media')->put($file, base64_decode(MEDIA_CDN_PNG));
    }

    $this->member = User::factory()->create();
    $this->member->assignRole('Member');
    $this->editor = User::factory()->create();
    $this->editor->assignRole('Editor');
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');

    config(['filesystems.media_cdn_url' => MEDIA_CDN, 'filesystems.media_cdn_from_environment' => false]);
});

/** This site's path of a media URL, wherever it points. */
function cdnPath(string $url): string
{
    return (string) parse_url($url, PHP_URL_PATH);
}

function cdnLinked(?string $url): bool
{
    return is_string($url) && str_starts_with($url, MEDIA_CDN.'/');
}

/** The headers a shared cache decides by, and whether any cookie is set. */
function cdnHeaders(TestResponse $response): array
{
    return [
        'status' => $response->getStatusCode(),
        'Cache-Control' => $response->headers->get('Cache-Control'),
        'Pragma' => $response->headers->get('Pragma'),
        'cookies' => array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies()),
    ];
}

function cdnShared(TestResponse $response): void
{
    expect(cdnHeaders($response))->toBe([
        'status' => 200,
        'Cache-Control' => 'max-age='.MediaCdn::MAX_AGE.', public',
        'Pragma' => null,
        'cookies' => [],
    ]);
}

function cdnPrivate(TestResponse $response): void
{
    $cacheControl = (string) $response->headers->get('Cache-Control');

    expect($cacheControl)->toContain('private')->toContain('no-store')->not->toContain('public');
}

/** Starts plugins again, as the next request does, from the given folder. */
function cdnStartPlugins(array $enabled, string $folder = 'tests/Fixtures/plugins', array $config = []): void
{
    config()->set('koma.paths.plugins', base_path($folder));
    config()->set($config);
    app(Settings::class)->set('enabled_plugins', $enabled);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(PluginCapabilities::class);
    app()->forgetInstance(PluginRoutes::class);
    app(PluginManager::class)->boot();
    app()->forgetScopedInstances();
}

/** Enables the bundled Members-only plugin and locks the chapter to members. */
function cdnMembersOnly(Chapter $chapter): void
{
    config()->set('koma.paths.plugins', base_path('plugins'));
    app()->forgetInstance(PluginManager::class);
    expect(app(PluginManager::class)->enable('members-only'))->toBeTrue();
    cdnStartPlugins(['members-only'], 'plugins');
    app(MembersOnlyChapters::class)->set($chapter, true);
    app()->forgetScopedInstances();
}

describe('rule E', function () {
    test('decides which media a CDN may link and keep', function (string $case, bool $cover, bool $page) {
        match ($case) {
            'a public series' => null,
            'a private series' => $this->series->update(['is_public' => false]),
            'a mature series behind the gate' => $this->series->update(['content_rating' => 'mature']),
            'a mature series with the gate off' => [$this->series->update(['content_rating' => 'mature']), app(Settings::class)->set('mature_gate', false)],
            'an unpublished chapter' => $this->chapter->update(['status' => Chapter::STATUS_DRAFT, 'published_at' => null]),
            'a scheduled chapter' => $this->chapter->update(['status' => Chapter::STATUS_SCHEDULED, 'published_at' => now()->addDay()]),
            'a members-only chapter' => cdnMembersOnly($this->chapter),
            'a plugin that locks out signed-out readers' => cdnStartPlugins(['chapter-gate'], config: ['testing.chapter_gate' => 'guests']),
            'a plugin that throws' => [Exceptions::fake(), cdnStartPlugins(['chapter-gate'], config: ['testing.chapter_gate' => 'throw'])],
            'a guard that failed to start' => [Exceptions::fake(), cdnStartPlugins(['gatekeeper'], config: ['testing.gatekeeper_fails' => 'boot'])],
        };

        $series = $this->series->fresh();
        $chapter = $this->chapter->fresh();
        $public = app(PublicMedia::class);

        expect($public->series($series))->toBe($cover)
            ->and($public->chapter($chapter))->toBe($page)
            ->and(cdnLinked($series->coverUrl()))->toBe($cover)
            ->and(cdnLinked($series->coverThumbnailUrl()))->toBe($cover)
            ->and(cdnLinked($this->page->fresh()->url()))->toBe($page);

        // The origin's answer to a signed-out visitor, which is all a CDN
        // ever gets: shared only for rule E media, private otherwise.
        $coverResponse = $this->get(cdnPath($series->coverUrl()));
        $pageResponse = $this->get(cdnPath($this->page->fresh()->url()));
        $cover ? cdnShared($coverResponse) : cdnPrivate($coverResponse);
        $page ? cdnShared($pageResponse) : cdnPrivate($pageResponse);
    })->with([
        'a public series' => ['a public series', true, true],
        'a private series' => ['a private series', false, false],
        'a mature series behind the gate' => ['a mature series behind the gate', false, false],
        'a mature series with the gate off' => ['a mature series with the gate off', true, true],
        'an unpublished chapter (editor preview)' => ['an unpublished chapter', true, false],
        'a scheduled chapter' => ['a scheduled chapter', true, false],
        'a members-only chapter' => ['a members-only chapter', true, false],
        'a plugin that locks out signed-out readers' => ['a plugin that locks out signed-out readers', true, false],
        'a plugin that throws (plugin_error)' => ['a plugin that throws', true, false],
        'a guard that failed to start (plugin_error)' => ['a guard that failed to start', true, false],
    ]);

    test('branding always qualifies', function () {
        $logo = Koma::logo();

        expect($logo['url'])->toBe(MEDIA_CDN.'/branding/'.basename($this->logo));

        $response = $this->get(cdnPath($logo['url']))->assertOk();
        expect(cdnHeaders($response))->toBe([
            'status' => 200,
            'Cache-Control' => 'immutable, max-age=31536000, public',
            'Pragma' => null,
            'cookies' => [],
        ]);
    });

    test('viewers who may read more still get private answers for what is not public to everyone', function () {
        cdnMembersOnly($this->chapter);
        $path = cdnPath($this->page->url());

        $member = $this->actingAs($this->member)->get($path)->assertOk();
        expect(cdnHeaders($member)['Cache-Control'])->toBe('max-age=0, no-store, private')
            ->and($member->headers->get('Pragma'))->toBe('no-cache');

        $this->chapter->update(['status' => Chapter::STATUS_DRAFT, 'published_at' => null]);
        $preview = $this->actingAs($this->editor)->get($path)->assertOk();
        expect($preview->headers->get('Cache-Control'))->toBe('max-age=0, no-store, private');

        $this->series->update(['is_public' => false]);
        $cover = $this->actingAs($this->editor)->get(route('media.series', [$this->series, 'cover']))->assertOk();
        expect($cover->headers->get('Cache-Control'))->toBe('max-age=0, no-store, private');
    });

    test('a mature cover confirmed in one session is still private', function () {
        $this->series->update(['content_rating' => 'mature']);

        $response = $this->withSession([MatureContentAccess::CONFIRMED_SESSION_KEY => true])
            ->get(route('media.series', [$this->series, 'cover']))
            ->assertOk();

        expect($response->headers->get('Cache-Control'))->toBe('max-age=0, no-store, private')
            ->and(cdnLinked($this->series->fresh()->coverUrl()))->toBeFalse();
    });

    test('is never taken from the request\'s host or a URL parameter', function () {
        cdnMembersOnly($this->chapter);
        $path = cdnPath($this->page->url());

        // Asked for on the CDN's host, with a version, as a CDN would.
        cdnPrivate($this->get(MEDIA_CDN.$path.'?v=0123456789ab')->assertNotFound());

        // A CDN set up to forward cookies still gets a private answer for a member.
        $member = $this->actingAs($this->member)->get(MEDIA_CDN.$path.'?v=0123456789ab')->assertOk();
        expect($member->headers->get('Cache-Control'))->toBe('max-age=0, no-store, private');
    });
});

describe('URLs', function () {
    test('public media is linked on the CDN at this site\'s path, with a version', function () {
        $origin = route('media.page', [$this->series, $this->chapter, $this->page]);

        expect($this->page->url())->toMatch('#^'.preg_quote(MEDIA_CDN.cdnPath($origin), '#').'\?v=[0-9a-f]{12}$#')
            ->and($this->page->url(cdn: false))->toBe($origin)
            ->and($this->series->coverUrl())->toMatch('#^'.preg_quote(MEDIA_CDN.'/media/series/open-sky/cover', '#').'\?v=[0-9a-f]{12}$#')
            ->and($this->series->coverThumbnailUrl())->toMatch('#^'.preg_quote(MEDIA_CDN.'/media/series/open-sky/thumbnail', '#').'\?v=[0-9a-f]{12}$#')
            ->and($this->series->coverUrl(cdn: false))->toBe(route('media.series', [$this->series, 'cover']))
            ->and(Koma::logo(cdn: false)['url'])->toBe(route('branding', ['file' => basename($this->logo)]));
    });

    test('a page\'s version changes when it is replaced, and a cover\'s when it is', function () {
        $before = $this->page->url();

        $this->travel(5)->seconds();
        $replaced = app(ChapterPageService::class)->replace(
            $this->chapter,
            $this->page,
            UploadedFile::fake()->image('new.png', 40, 60),
        );

        expect($replaced->url())->not->toBe($before)
            ->and(cdnPath($replaced->url()))->toBe(cdnPath($before));

        $cover = $this->series->coverUrl();
        $this->series->update(['cover_path' => 'covers/sky-2/cover.png', 'cover_thumbnail_path' => null]);

        expect($this->series->coverUrl())->not->toBe($cover)
            ->and(cdnPath($this->series->coverUrl()))->toBe(cdnPath($cover))
            ->and($this->series->coverThumbnailUrl())->toBe($this->series->coverUrl());
    });

    test('themes link public pages and covers on the CDN', function () {
        $reader = $this->get(route('reader', [$this->series, $this->chapter->displayNumber()]))->assertOk();
        $series = $this->get(route('series.show', $this->series))->assertOk();

        expect($reader->getContent())->toContain(e($this->page->url()))
            ->not->toContain(e(route('media.page', [$this->series, $this->chapter, $this->page])))
            ->and($series->getContent())->toContain(e($this->series->coverUrl()))
            ->toContain(e(MEDIA_CDN.'/branding/'.basename($this->logo)));
    });

    test('a chapter locked after it was linked on the CDN is linked on this site from then on', function () {
        $readerUrl = route('reader', [$this->series, $this->chapter->displayNumber()]);
        $linked = $this->page->url();
        expect($this->get($readerUrl)->getContent())->toContain(e($linked));

        cdnStartPlugins(['chapter-gate'], config: ['testing.chapter_gate' => 'guests']);

        expect($this->page->fresh()->url())->toBe(route('media.page', [$this->series, $this->chapter, $this->page]))
            ->and($this->get($readerUrl)->assertForbidden()->getContent())->not->toContain('/pages/');
        cdnPrivate($this->get($linked)->assertNotFound());
        cdnPrivate($this->get(cdnPath($linked))->assertNotFound());
    });

    test('admin screens link media on this site', function () {
        app(Settings::class)->set('branding_icon', ['path' => 'branding/icon-'.str_repeat('b', 32).'.png', 'width' => 1, 'height' => 1, 'mime' => 'image/png']);
        $this->actingAs($this->admin);

        foreach ([
            route('admin.series.index'),
            route('admin.series.edit', $this->series),
            route('admin.series.chapters.pages', [$this->series, $this->chapter]),
            route('admin.settings', ['tab' => 'branding']),
            route('admin.dashboard'),
        ] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            expect($html)->not->toContain('cdn.koma.test');
        }

        expect($this->get(route('admin.series.chapters.pages', [$this->series, $this->chapter]))->getContent())
            ->toContain(e($this->page->url(cdn: false)))
            ->and($this->get(route('home'))->getContent())->toContain(e(MEDIA_CDN.'/branding/icon-'.str_repeat('b', 32).'.png'));
    });
});

describe('headers', function () {
    test('public pages, covers, and thumbnails may be kept for an hour, without cookies, for GET and HEAD', function (string $method) {
        foreach ([$this->page->url(), $this->series->coverUrl(), $this->series->coverThumbnailUrl()] as $url) {
            $response = $this->call($method, cdnPath($url));

            cdnShared($response);
            expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
                ->and($response->headers->get('Content-Type'))->toBe('image/png')
                ->and($response->headers->has('Last-Modified'))->toBeTrue();
        }

        // A signed-in reader gets the same answer: nothing in it is theirs.
        cdnShared($this->actingAs($this->member)->call($method, cdnPath($this->page->url())));
    })->with(['GET', 'HEAD']);

    test('404s, 503s, the mature redirect, and its JSON refusal are private, no-store', function () {
        $missingPage = route('media.page', [$this->series, $this->chapter, 999999]);
        cdnPrivate($this->get($missingPage)->assertNotFound());
        cdnPrivate($this->get('/media/series/no-such-series/cover')->assertNotFound());
        cdnPrivate($this->get(route('branding', ['file' => 'logo-'.str_repeat('f', 32).'.png']))->assertNotFound());

        Storage::disk('media')->delete('pages/sky-1.png');
        cdnPrivate($this->get(cdnPath($this->page->url()))->assertNotFound());

        $this->series->update(['content_rating' => 'mature']);
        cdnPrivate($this->get(cdnPath($this->page->url()))->assertRedirect(route('mature.confirmation')));
        cdnPrivate($this->getJson(cdnPath($this->page->url()))->assertForbidden());
        cdnPrivate($this->get(route('media.series', [$this->series, 'cover']))->assertRedirect(route('mature.confirmation')));
    });

    test('a storage outage is a private 503', function () {
        // Nothing listens on port 9, so every call fails at once.
        Storage::set('media', Storage::build([
            'driver' => 's3',
            'key' => 'koma-cdn-test-key',
            'secret' => 'koma-cdn-test-secret',
            'region' => 'us-east-1',
            'bucket' => 'koma-outage',
            'endpoint' => 'http://127.0.0.1:9',
            'use_path_style_endpoint' => true,
            'retries' => 0,
            'throw' => false,
            'report' => false,
        ]));

        foreach ([$this->page->url(), $this->series->coverUrl(), Koma::logo()['url']] as $url) {
            cdnPrivate($this->get(cdnPath($url))->assertStatus(503));
        }
    });

    test('other pages keep their cookies', function () {
        $response = $this->get(route('series.show', $this->series))->assertOk();

        expect(array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies()))->toContain('XSRF-TOKEN');
    });
});

describe('without a CDN', function () {
    beforeEach(function () {
        config(['filesystems.media_cdn_url' => null]);
    });

    test('URLs are this site\'s routes, as before', function () {
        expect($this->page->url())->toBe(route('media.page', ['series' => $this->series, 'chapter' => $this->chapter, 'page' => $this->page]))
            ->and($this->series->coverUrl())->toBe(route('media.series', ['series' => $this->series, 'variant' => 'cover']))
            ->and($this->series->coverThumbnailUrl())->toBe(route('media.series', ['series' => $this->series, 'variant' => 'thumbnail']))
            ->and(Koma::logo()['url'])->toBe(route('branding', ['file' => basename($this->logo)]));
    });

    test('headers are as before, cookies included', function () {
        $page = $this->get(cdnPath($this->page->url()))->assertOk();
        expect(cdnHeaders($page))->toBe([
            'status' => 200,
            'Cache-Control' => 'max-age=0, no-store, private',
            'Pragma' => 'no-cache',
            'cookies' => ['XSRF-TOKEN', config('session.cookie')],
        ]);

        $logo = $this->get(cdnPath(Koma::logo()['url']))->assertOk();
        expect(cdnHeaders($logo))->toBe([
            'status' => 200,
            'Cache-Control' => 'immutable, max-age=31536000, public',
            'Pragma' => null,
            'cookies' => ['XSRF-TOKEN', config('session.cookie')],
        ]);

        expect($this->get(route('media.page', [$this->series, $this->chapter, 999999]))->assertNotFound()->headers->get('Cache-Control'))
            ->toBe('no-cache, private');

        $this->series->update(['content_rating' => 'mature']);
        expect($this->get(cdnPath($this->page->url()))->assertRedirect()->headers->get('Cache-Control'))
            ->toBe('no-cache, private');
    });

    test('rule E asks no plugin', function () {
        cdnStartPlugins(['chapter-gate'], config: ['testing.chapter_gate' => 'allow']);
        Tests\Fixtures\Plugins\ChapterGatePlugin::$calls = [];

        $this->page->url();
        $this->series->coverUrl();
        $this->get(cdnPath($this->page->url()))->assertOk();

        // Only the viewer's own decision for the image request.
        expect(Tests\Fixtures\Plugins\ChapterGatePlugin::$calls)->toHaveCount(1);
    });
});

describe('the CDN address in Settings', function () {
    beforeEach(function () {
        config(['filesystems.media_cdn_url' => null]);
    });

    test('an https host name is saved in one spelling and used at once', function () {
        Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])
            ->assertSeeHtml('id="setting-media-cdn-url"')
            ->set('values.media_cdn_url', ' HTTPS://CDN.Example.com/ ')
            ->call('save')
            ->assertHasNoErrors();

        expect(app(Settings::class)->get(MediaCdn::SETTING))->toBe('https://cdn.example.com')
            ->and(app(MediaCdn::class)->url())->toBe('https://cdn.example.com')
            ->and(cdnPath($this->page->url()))->toBe(cdnPath($this->page->url(cdn: false)))
            ->and($this->page->url())->toStartWith('https://cdn.example.com/media/');

        Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])
            ->set('values.media_cdn_url', '')
            ->call('save')
            ->assertHasNoErrors();

        expect(app(MediaCdn::class)->enabled())->toBeFalse()
            ->and($this->page->url())->toBe($this->page->url(cdn: false));
    });

    test('anything but an https host name is refused and nothing is saved', function (string $address) {
        Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])
            ->set('values.media_cdn_url', $address)
            ->set('values.page_max_width', 3000)
            ->call('save')
            ->assertHasErrors('values.media_cdn_url');

        expect(app(Settings::class)->has(MediaCdn::SETTING))->toBeFalse()
            ->and(app(Settings::class)->has('page_max_width'))->toBeFalse()
            ->and(MediaCdn::normalize($address))->toBeNull();
    })->with([
        'http' => 'http://cdn.example.com',
        'no scheme' => 'cdn.example.com',
        'a path' => 'https://cdn.example.com/media',
        'a query' => 'https://cdn.example.com/?x=1',
        'a fragment' => 'https://cdn.example.com/#top',
        'a user name' => 'https://user:secret@cdn.example.com',
        'a space' => 'https://cdn example.com',
        'a script' => 'javascript:alert(1)',
        'another scheme' => 'ftp://cdn.example.com',
    ]);

    test('MEDIA_CDN_URL wins and is shown read-only', function () {
        app(Settings::class)->set(MediaCdn::SETTING, 'https://saved.example.com');
        config(['filesystems.media_cdn_from_environment' => true, 'filesystems.media_cdn_url' => 'https://env.example.com']);
        app(SettingsConfigBridge::class)->apply();

        expect(app(MediaCdn::class)->url())->toBe('https://env.example.com');

        Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])
            ->assertDontSeeHtml('id="setting-media-cdn-url"')
            ->assertSeeHtml('data-testid="storage-cdn-environment"')
            ->assertSee('https://env.example.com')
            ->set('values.media_cdn_url', 'https://other.example.com')
            ->call('save')
            ->assertHasErrors('values.media_cdn_url');

        // Saving the tab otherwise leaves the stored address alone.
        Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])
            ->set('values.page_max_width', 3000)
            ->call('save')
            ->assertHasNoErrors();

        expect(app(Settings::class)->get(MediaCdn::SETTING))->toBe('https://saved.example.com')
            ->and(app(MediaCdn::class)->url())->toBe('https://env.example.com');
    });

    test('an unusable MEDIA_CDN_URL means no CDN, and Settings say why', function () {
        config(['filesystems.media_cdn_from_environment' => true, 'filesystems.media_cdn_url' => 'http://cdn.example.com']);

        expect(app(MediaCdn::class)->enabled())->toBeFalse()
            ->and($this->page->url())->toBe($this->page->url(cdn: false));

        Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])
            ->assertSeeHtml('data-testid="storage-cdn-problem"')
            ->assertSee('must be an https:// address');
    });

    test('config/filesystems.php lets a non-empty MEDIA_CDN_URL choose', function (?string $value, bool $fromEnvironment) {
        $saved = [$_ENV['MEDIA_CDN_URL'] ?? null, $_SERVER['MEDIA_CDN_URL'] ?? null, getenv('MEDIA_CDN_URL')];
        unset($_ENV['MEDIA_CDN_URL'], $_SERVER['MEDIA_CDN_URL']);
        putenv('MEDIA_CDN_URL');
        if ($value !== null) {
            $_ENV['MEDIA_CDN_URL'] = $_SERVER['MEDIA_CDN_URL'] = $value;
            putenv("MEDIA_CDN_URL={$value}");
        }

        try {
            $config = require config_path('filesystems.php');
        } finally {
            unset($_ENV['MEDIA_CDN_URL'], $_SERVER['MEDIA_CDN_URL']);
            putenv('MEDIA_CDN_URL');
            [$env, $server, $process] = $saved;
            if ($env !== null) {
                $_ENV['MEDIA_CDN_URL'] = $env;
            }
            if ($server !== null) {
                $_SERVER['MEDIA_CDN_URL'] = $server;
            }
            if ($process !== false) {
                putenv("MEDIA_CDN_URL={$process}");
            }
        }

        expect($config['media_cdn_from_environment'])->toBe($fromEnvironment);
    })->with([
        'unset' => [null, false],
        'empty, as Docker passes it' => ['', false],
        'an address' => ['https://cdn.example.com', true],
    ]);
});

describe('on the S3 test server', function () {
    beforeEach(function () {
        $disk = Buckets::disk();
        foreach (['covers/sky/cover.png', 'covers/sky/thumb.png', 'pages/sky-1.png', $this->logo] as $file) {
            $disk->put($file, base64_decode(MEDIA_CDN_PNG));
        }
        Storage::set('media', $disk);
    });

    test('public media streams with the shared header set, everything else stays private', function () {
        foreach ([$this->page->url(), $this->series->coverUrl()] as $url) {
            $response = $this->get(cdnPath($url));

            cdnShared($response);
            expect($response->streamedContent())->toBe(base64_decode(MEDIA_CDN_PNG))
                ->and($response->headers->get('Content-Length'))->toBe((string) strlen(base64_decode(MEDIA_CDN_PNG)));
        }

        $this->chapter->update(['status' => Chapter::STATUS_DRAFT, 'published_at' => null]);
        app()->forgetScopedInstances();
        cdnPrivate($this->get(cdnPath($this->page->url()))->assertNotFound());

        $preview = $this->actingAs($this->editor)->get(cdnPath($this->page->url()))->assertOk();
        expect($preview->headers->get('Cache-Control'))->toBe('max-age=0, no-store, private')
            ->and($preview->streamedContent())->toBe(base64_decode(MEDIA_CDN_PNG));
    });
})->group('s3');
