<?php

use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;
use App\Support\MatureContentAccess;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // A Livewire page in an earlier test would add its assets to the next page fetched.
    Livewire::flushState();
    Storage::fake('media');
    app(Settings::class)->setMany([
        'active_theme' => 'aozora',
        'installed_at' => now()->toIso8601String(),
        'community_ads_enabled' => true,
    ]);
    app(ThemeManager::class)->registerViews();

    $this->theme = function (string $theme) {
        app(Settings::class)->set('active_theme', $theme);
        app(ThemeManager::class)->registerViews();
    };
    $this->series = Series::create([
        'title' => 'Harbor Lights', 'slug' => 'harbor-lights', 'status' => 'ongoing',
        'reading_direction' => 'rtl', 'content_rating' => 'safe', 'is_public' => true,
    ]);
    $this->chapter = function (int $pages, int $number = 1, ?Series $series = null): Chapter {
        $chapter = Chapter::create([
            'series_id' => ($series ?? $this->series)->id, 'number' => $number,
            'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subMinute(),
        ]);
        foreach ($pages > 0 ? range(1, $pages) : [] as $order) {
            Page::create(['chapter_id' => $chapter->id, 'sort_order' => $order, 'image_path' => "pages/{$chapter->id}/$order.webp", 'width' => 8, 'height' => 12]);
        }

        return $chapter;
    };
    $this->reader = fn (Chapter $chapter): string => route('reader', [$chapter->series, $chapter->displayNumber()]);

    // Fills every spot and remembers what it was asked.
    $this->asked = [];
    $this->fill = function (): void {
        Hook::addFilter('monetization.slot', function (Htmlable $content, string $slot, array $context): Htmlable {
            $this->asked[] = [$slot, $context];

            return new HtmlString("<b>ad:$slot</b>");
        });
    };

    // A plugin's own template.
    $this->views = sys_get_temp_dir().'/koma-ad-views-'.getmypid();
    File::ensureDirectoryExists($this->views);
    View::addNamespace('test-ads', $this->views);
    $this->view = function (string $name, string $blade): string {
        File::put("{$this->views}/$name.blade.php", $blade);

        return "test-ads::$name";
    };
    // A page without its ads, white space, and what differs from one visit to the next.
    $this->plain = fn (string $html): string => preg_replace([
        '/<template data-after-page.*?<\/template>/s', '/<aside class="community-slot.*?<\/aside>/s', '/<style>\s*:where\(\.community-slot.*?<\/style>/s',
        '/value="[^"]*"/', '/content="[^"]*"/', '/\s+/',
    ], '', $html);
    $this->plainPages = function (array $urls): array {
        // The pages count their views; start from none each time.
        Series::query()->update(['views' => 0]);
        Chapter::query()->update(['views' => 0]);

        return array_map(fn (string $url) => ($this->plain)($this->get($url)->assertOk()->getContent()), $urls);
    };
});

afterEach(fn () => File::deleteDirectory($this->views));

dataset('built-in themes', ['aozora', 'kasai', 'sumi', 'tankobon']);

test('each public page has its own spots', function (string $theme) {
    ($this->theme)($theme);
    ($this->fill)();
    $chapter = ($this->chapter)(3);
    $kinds = [];
    $slotsOf = function (string $url) use (&$seen, &$kinds): array {
        $this->asked = [];
        $html = $this->get($url)->assertOk()->getContent();
        preg_match_all('/<aside class="community-slot community-slot-([a-z-]+)" data-community-slot="\1"/', $html, $found);
        $seen = $html;
        $kinds[] = array_values(array_unique(array_map(fn (array $call) => $call[1]['page'], $this->asked)));

        return array_count_values($found[1]);
    };

    expect($slotsOf(route('home')))->toEqualCanonicalizing(['header' => 1, 'home' => 1, 'footer' => 1])
        ->and($slotsOf(route('browse')))->toEqualCanonicalizing(['header' => 1, 'browse' => 1, 'footer' => 1])
        ->and($slotsOf(route('series.show', $this->series)))->toEqualCanonicalizing(['header' => 1, 'series' => 1, 'footer' => 1]);

    // Below the chapters and above the discussion.
    expect(strpos($seen, 'ad:series'))->toBeGreaterThan(strrpos($seen, ($this->reader)($chapter)))
        ->toBeLessThan(strpos($seen, 'id="comments"'));

    expect($slotsOf(($this->reader)($chapter)))->toEqualCanonicalizing(['reader-before' => 1, 'reader-between' => 2, 'reader-after' => 1])
        ->and($slotsOf(route('mature.confirmation')))->toEqualCanonicalizing(['header' => 1, 'footer' => 1])
        ->and($kinds)->toBe([['home'], ['browse'], ['series'], ['reader'], ['other']]);
})->with('built-in themes');

test('the reader keeps the spots between pages out of the page until its script places them', function (string $theme) {
    ($this->theme)($theme);
    $url = ($this->reader)(($this->chapter)(3));
    $without = $this->get($url)->assertOk()->getContent();

    ($this->fill)();
    $html = $this->get($url)->assertOk()->getContent();

    preg_match_all('/<template data-after-page="(\d+)">\s*<aside [^>]*data-community-slot="([a-z-]+)".*?<\/template>/s', $html, $templates, PREG_SET_ORDER);
    expect(array_map(fn (array $match) => [$match[2], $match[1]], $templates))
        ->toBe([['reader-before', '0'], ['reader-between', '1'], ['reader-between', '2']]);

    // They come after the reader's script, where faulty ad code cannot hide it.
    expect(strpos($html, '<template data-after-page'))->toBeGreaterThan(strpos($html, 'reader.js'));

    // An older reader script knows nothing of the templates. What it does see is
    // the page as before, with one spot above the discussion.
    $seen = preg_replace('/<template .*?<\/template>/s', '', $html);
    expect(substr_count($seen, 'data-community-slot='))->toBe(1)
        ->and(strpos($seen, 'ad:reader-after'))->toBeLessThan(strpos($seen, 'id="comments"'))
        ->toBeGreaterThan(strpos($seen, 'id="readerZones"'));

    expect(($this->plain)($html))->toBe(($this->plain)($without));

    // The script of this theme does place them, and counts only the chapter's own pages.
    expect(File::get(base_path("themes/$theme/assets/reader.js")))
        ->toContain('template[data-after-page]')
        ->toContain("stage.querySelectorAll('.page[data-index]')");
})->with('built-in themes');

test('reader spots are told where they are', function () {
    ($this->fill)();
    $chapter = ($this->chapter)(4);
    $this->get(($this->reader)($chapter))->assertOk();

    $here = fn (int $after): array => [
        'route_name' => 'reader', 'page' => 'reader', 'mature' => false,
        'series_id' => $this->series->id, 'chapter_id' => $chapter->id,
        'after_page' => $after, 'page_count' => 4,
    ];
    expect($this->asked)->toBe([
        ['reader-after', $here(4)],
        ['reader-before', $here(0)],
        ['reader-between', $here(1)], ['reader-between', $here(2)], ['reader-between', $here(3)],
    ]);
});

test('a chapter of one page has no spot between pages, and an empty one has none', function () {
    ($this->fill)();
    $this->get(($this->reader)(($this->chapter)(1)))->assertOk();
    expect(array_column($this->asked, 0))->toBe(['reader-after', 'reader-before']);

    $this->asked = [];
    $this->get(($this->reader)(($this->chapter)(0, 2)))->assertOk()->assertDontSee('data-community-slot', false);
    expect($this->asked)->toBe([]);
});

test('every theme gets the basic styles of the new spots, once and only with one of them', function () {
    ($this->fill)();
    $styles = fn (string $url): int => substr_count($this->get($url)->assertOk()->getContent(), ':where(.reader-stage.paged .community-slot) { display: none; }');

    expect($styles(($this->reader)(($this->chapter)(4))))->toBe(1)
        ->and($styles(route('home')))->toBe(1)
        // The header and footer spots stay as they were.
        ->and($styles(route('mature.confirmation')))->toBe(0);
});

test('a spot can be filled at some places and left empty at others', function () {
    Hook::addFilter('monetization.slot', fn (Htmlable $content, string $slot, array $context) => match (true) {
        $slot === 'reader-between' && $context['after_page'] === 2 => new HtmlString('<b>only here</b>'),
        // What a plugin's template prints when it has nothing to say.
        $slot === 'reader-before' => new HtmlString("\n    \n"),
        default => $content,
    });

    $html = $this->get(($this->reader)(($this->chapter)(4)))->assertOk()->getContent();

    expect(substr_count($html, 'data-community-slot='))->toBe(1)
        ->and($html)->toMatch('/<template data-after-page="2">\s*<aside [^>]*>\s*<b>only here<\/b>/')
        // Inside the template, the styles would be missing until the script places the spot.
        ->and(strpos($html, ':where(.reader-stage.paged'))->toBeLessThan(strpos($html, '<template'));
});

test('the locked page is its own kind of page and gets no new spot', function (string $theme) {
    ($this->theme)($theme);
    ($this->fill)();
    Hook::addFilter('chapter.access', fn (ChapterAccessDecision $decision) => $decision->deny('members_only'));

    $this->get(($this->reader)(($this->chapter)(3)))->assertForbidden();

    $context = ['route_name' => 'reader', 'page' => 'locked', 'mature' => false, 'series_id' => $this->series->id];
    expect($this->asked)->toBe([['header', $context], ['footer', $context]]);
})->with('built-in themes');

test('pages without a place of their own are called other', function () {
    ($this->fill)();
    $this->get(route('mature.confirmation'))->assertOk();
    $this->actingAs(User::factory()->create())->get(route('account'))->assertOk();

    expect(array_column($this->asked, 1))->toBe([
        ...array_fill(0, 2, ['route_name' => 'mature.confirmation', 'page' => 'other', 'mature' => false]),
        ...array_fill(0, 2, ['route_name' => 'account', 'page' => 'other', 'mature' => false]),
    ]);
});

test('a spot is told whether its page may show mature work', function () {
    ($this->fill)();
    ($this->chapter)(2);
    $mature = fn (string $url): array => value(function () use ($url) {
        $this->asked = [];
        $this->get($url)->assertOk();

        return array_values(array_unique(array_map(fn (array $call) => $call[1]['mature'], $this->asked)));
    });

    // The gate is off, but there is nothing mature to show.
    app(Settings::class)->set('mature_gate', false);
    expect($mature(route('home')))->toBe([false]);

    $adult = Series::create(['title' => 'Late Hours', 'status' => 'ongoing', 'content_rating' => 'mature', 'is_public' => true]);
    expect($mature(route('home')))->toBe([false]);
    $chapter = ($this->chapter)(2, 1, $adult);

    expect($mature(route('home')))->toBe([true])
        ->and($mature(route('browse')))->toBe([true])
        ->and($mature(route('series.show', $this->series)))->toBe([false])
        ->and($mature(route('series.show', $adult)))->toBe([true])
        ->and($mature(($this->reader)($chapter)))->toBe([true]);

    // With the gate on, lists hold no mature work until the visitor confirms.
    app(Settings::class)->set('mature_gate', true);
    expect($mature(route('home')))->toBe([false])
        ->and($mature(route('browse')))->toBe([false]);

    // Other pages do not ask: the account page names every series its reader commented on.
    $reader = User::factory()->create();
    Comment::query()->forceCreate([
        'user_id' => $reader->id, 'commentable_type' => Series::class, 'commentable_id' => $adult->id,
        'body' => 'Good.', 'status' => 'approved',
    ]);
    $this->actingAs($reader)->get(route('account.comments'))->assertOk()->assertSee('Late Hours');
    expect($mature(route('account.comments')))->toBe([true]);

    $this->withSession([MatureContentAccess::CONFIRMED_SESSION_KEY => true]);
    expect($mature(route('browse')))->toBe([true]);

    // A locked chapter's page shows the series' cover and title.
    Hook::addFilter('chapter.access', fn (ChapterAccessDecision $decision) => $decision->deny('members_only'));
    $this->asked = [];
    $this->get(($this->reader)($chapter))->assertForbidden();
    expect(array_column($this->asked, 1))->each->toMatchArray(['page' => 'locked', 'mature' => true]);
});

test('a page without a session can have spots', function () {
    ($this->fill)();
    Route::get('/no-session', fn () => Blade::render('<x-community-slot zone="header" />'))->name('no-session');

    $this->get('/no-session')->assertOk()->assertSee('ad:header');
    Series::create(['title' => 'Late Hours', 'status' => 'ongoing', 'content_rating' => 'mature', 'is_public' => true]);
    $this->get('/no-session')->assertOk()->assertSee('ad:header');

    expect(array_column($this->asked, 1))->toBe([
        ['route_name' => 'no-session', 'page' => 'other', 'mature' => false],
        ['route_name' => 'no-session', 'page' => 'other', 'mature' => true],
    ]);
});

test('content is rendered once', function () {
    $ad = new class implements Htmlable
    {
        public int $rendered = 0;

        public function toHtml(): string
        {
            $this->rendered++;

            return '<b>counted</b>';
        }
    };
    Hook::addFilter('monetization.slot', fn (Htmlable $content, string $slot) => $slot === 'home' ? $ad : $content);

    $this->get(route('home'))->assertOk()->assertSee('<b>counted</b>', false);

    expect($ad->rendered)->toBe(1);
});

test('a plugin that fails leaves its spots empty and the page as it was', function (string $theme, Closure $broken) {
    Exceptions::fake();
    ($this->theme)($theme);
    $urls = [route('home'), route('browse'), route('series.show', $this->series), ($this->reader)(($this->chapter)(12))];
    $before = ($this->plainPages)($urls);

    $calls = 0;
    Hook::addFilter('monetization.slot', function () use ($broken, &$calls) {
        $calls++;

        return $broken->call($this);
    });

    expect(($this->plainPages)($urls))->toBe($before);

    // Once for each spot of a page, not once for each of the chapter's pages.
    expect($calls)->toBe(3 * 3 + 3);
    Exceptions::assertReportedCount($calls);
})->with('built-in themes')->with([
    'throws' => [fn () => throw new RuntimeException('Broken ad')],
    // Laravel by itself would not log this one.
    'looks for a record that is gone' => [fn () => Series::query()->findOrFail(999)],
    'throws while its content is rendered' => [fn () => new class implements Htmlable
    {
        public function toHtml(): string
        {
            throw new TypeError('Broken ad');
        }
    }],
    'throws after printing, with its own output buffer open' => [function () {
        echo '<p>half an ad</p>';
        ob_start();
        echo '<p>the other half</p>';

        throw new RuntimeException('Broken ad');
    }],
    'throws after a template of its own pushed something' => [function () {
        View::make(($this->view)('half', "@push('scripts') half an ad @endpush"))->render();

        throw new RuntimeException('Broken ad');
    }],
    // Laravel forgets the sections of the page around a view that fails.
    'has a template that throws' => [fn () => View::make(($this->view)(
        'broken', "@section('content') mine @endsection @push('scripts') x @endpush <x-dynamic-component component=\"chapter-badges\" :labels=\"[]\" /> @php(throw new RuntimeException('Broken ad'))",
    ))],
]);

test('a plugin\'s own template cannot change the page around its ad', function (string $theme, Closure $ad) {
    Exceptions::fake();
    ($this->theme)($theme);
    $urls = [route('home'), route('browse'), route('series.show', $this->series), ($this->reader)(($this->chapter)(3))];
    $before = ($this->plainPages)($urls);

    Hook::addFilter('monetization.slot', fn () => $ad->call($this));

    expect(($this->plainPages)($urls))->toBe($before);
    $this->get(route('home'))->assertSeeInOrder(['data-community-slot="header"', 'my ad', 'data-community-slot="home"', 'my ad'], false);
    Exceptions::assertNothingReported();
})->with('built-in themes')->with([
    'has sections named like the page\'s' => [fn () => View::make(($this->view)('sections', "@section('title', 'Ad title') @section('content') mine @endsection my ad"))],
    'leaves a section open' => [fn () => View::make(($this->view)('open', "my ad @section('content') mine"))],
    'has a layout of its own' => [function () {
        ($this->view)('layout', "<div>@yield('content')</div>");

        return View::make(($this->view)('extends', "@extends('test-ads::layout') @section('content') my ad @endsection"));
    }],
    'fails, and the plugin shows something else' => [function () {
        try {
            return new HtmlString(View::make(($this->view)('caught', "@section('content') @php(throw new RuntimeException('Broken ad'))"))->render());
        } catch (Throwable) {
            return new HtmlString('my ad');
        }
    }],
    // The theme's own spot, inside an ad, would ask for an ad without end.
    'has a spot in it' => [fn () => View::make(($this->view)('nested', 'my ad <x-community-slot zone="home" />'))],
]);

test('what an ad\'s template pushes to the end of the page is kept', function () {
    ($this->view)('pushes', "my ad @push('scripts')<script id=\"pushed\"></script>@endpush");
    Hook::addFilter('monetization.slot', fn (Htmlable $content, string $slot) => $slot === 'home' ? View::make('test-ads::pushes') : $content);

    $this->get(route('home'))->assertOk()->assertSeeInOrder(['my ad', '<footer', '<script id="pushed"></script>'], false);
});

test('what the page had pushed before an ad is kept when a template of the ad fails', function () {
    ($this->view)('fails', "@php(throw new RuntimeException('Broken ad'))");
    Hook::addFilter('monetization.slot', function () {
        try {
            return new HtmlString(View::make('test-ads::fails')->render());
        } catch (Throwable) {
            return new HtmlString('my ad');
        }
    });
    Route::get('/pushes', fn () => Blade::render(<<<'BLADE'
        @push('scripts')<script id="page-script"></script>@endpush
        <x-community-slot zone="home" /><x-community-slot zone="browse" />
        @stack('scripts')
        BLADE));

    $html = $this->get('/pushes')->assertOk()->assertSeeInOrder(['my ad', 'my ad', '<script id="page-script"></script>'], false)->getContent();

    expect(substr_count($html, '<style>'))->toBe(1);
});

test('what a plugin prints goes into its spot', function () {
    Hook::addFilter('monetization.slot', function (Htmlable $content, string $slot, array $context) {
        if (($context['after_page'] ?? null) === 1) {
            echo '<b>printed</b>';
        }

        return $content;
    });

    $html = $this->get(($this->reader)(($this->chapter)(3)))->assertOk()->getContent();

    expect(substr_count($html, '<b>printed</b>'))->toBe(1)
        ->and($html)->toMatch('/<template data-after-page="1">\s*<aside [^>]*>\s*<b>printed<\/b>/');
});

test('each plugin answers for itself', function () {
    Exceptions::fake();
    Hook::addFilter('monetization.slot', fn (Htmlable $content, string $slot) => new HtmlString("<b>first:$slot</b>"));
    Hook::addFilter('monetization.slot', fn (Htmlable $content) => throw new RuntimeException('Broken ad'));
    Hook::addFilter('monetization.slot', function (Htmlable $content, string $slot): void {});
    Hook::addFilter('monetization.slot', fn (Htmlable $content, string $slot) => new HtmlString($content->toHtml()."<i>last:$slot</i>"));

    // The two that show something both do, in every spot; the broken one is reported once for each zone.
    $html = $this->get(($this->reader)(($this->chapter)(4)))->assertOk()->getContent();
    foreach (['reader-before' => 1, 'reader-between' => 3, 'reader-after' => 1] as $slot => $times) {
        expect(substr_count($html, "<b>first:$slot</b><i>last:$slot</i>"))->toBe($times);
    }
    Exceptions::assertReportedCount(3);
});

test('a report says what failed and why', function () {
    Exceptions::fake();
    Hook::addFilter('monetization.slot', fn () => Series::query()->findOrFail(999));

    $this->get(route('home'))->assertOk();

    Exceptions::assertReported(fn (RuntimeException $exception) => str_starts_with($exception->getMessage(), 'A plugin failed while filling the ad spot "home": No query results')
        && $exception->getPrevious() instanceof ModelNotFoundException);
});

test('one spot that fails does not empty the others', function () {
    Exceptions::fake();
    Hook::addFilter('monetization.slot', fn (Htmlable $content, string $slot, array $context) => match (true) {
        $slot === 'reader-between' && $context['after_page'] === 2 => throw new RuntimeException('Broken here'),
        default => new HtmlString("<b>ad:$slot</b>"),
    });

    $html = $this->get(($this->reader)(($this->chapter)(6)))->assertOk()->getContent();

    expect(substr_count($html, 'ad:reader-before'))->toBe(1)
        ->and(substr_count($html, 'ad:reader-between'))->toBe(1)
        ->and(substr_count($html, 'ad:reader-after'))->toBe(1);
    Exceptions::assertReportedCount(1);
});

test('a plugin can declare a reader ad-free', function () {
    ($this->fill)();
    $member = User::factory()->create();
    $asked = [];
    Hook::addFilter('monetization.ad_free', function (bool $adFree, ?User $viewer) use (&$asked, $member) {
        $asked[] = $viewer?->id;

        return $adFree || $viewer?->is($member);
    });
    $reader = ($this->reader)(($this->chapter)(5));

    // Guests see every spot, and the question is asked once for the whole page.
    $this->get($reader)->assertOk()->assertSee('data-community-slot', false);
    $this->get(route('home'))->assertOk()->assertSee('ad:header')->assertSee('ad:home')->assertSee('ad:footer');
    expect($asked)->toBe([null, null]);

    $this->asked = [];
    $this->actingAs($member);
    foreach ([$reader, route('home'), route('browse'), route('series.show', $this->series), route('account')] as $url) {
        $this->get($url)->assertOk()->assertDontSee('data-community-slot', false);
    }
    expect($asked)->toBe([null, null, ...array_fill(0, 5, $member->id)])
        ->and($this->asked)->toBe([]);

    $this->actingAs(User::factory()->create())->get(route('home'))->assertOk()->assertSee('ad:header');
});

test('one yes is enough to be ad-free, whatever other plugins say', function () {
    ($this->fill)();
    $given = [];
    foreach ([false, true, false] as $answer) {
        Hook::addFilter('monetization.ad_free', function (bool $adFree) use (&$given, $answer) {
            $given[] = $adFree;

            return $answer;
        });
    }

    $this->get(route('home'))->assertOk()->assertDontSee('data-community-slot', false);

    expect($given)->toBe([false, false]);
});

test('a reader is ad-free when the plugin that knows cannot answer', function (Closure $answer) {
    Exceptions::fake();
    $urls = [route('home'), ($this->reader)(($this->chapter)(5))];
    $before = ($this->plainPages)($urls);
    ($this->fill)();
    Hook::addFilter('monetization.ad_free', fn () => $answer->call($this));

    expect(($this->plainPages)($urls))->toBe($before)
        ->and($this->asked)->toBe([]);
    Exceptions::assertReportedCount(2);
})->with([
    'throws' => [fn () => throw new RuntimeException('No answer')],
    'throws after printing' => [function () {
        echo '<p>half an answer</p>';

        throw new RuntimeException('No answer');
    }],
    'throws in a template' => [fn () => View::make(($this->view)('answer', "@section('content') mine @endsection @php(throw new RuntimeException('No answer'))"))->render()],
]);

test('nobody is asked about ads on a site that shows none', function () {
    $asked = 0;
    Hook::addFilter('monetization.ad_free', function (bool $adFree) use (&$asked) {
        $asked++;

        return $adFree;
    });

    // Advertising is on, but no plugin fills a spot.
    $this->get(route('home'))->assertOk()->assertDontSee('data-community-slot', false);

    ($this->fill)();
    app(Settings::class)->set('community_ads_enabled', false);
    $this->get(($this->reader)(($this->chapter)(5)))->assertOk()->assertDontSee('data-community-slot', false);

    expect($asked)->toBe(0)->and($this->asked)->toBe([]);
});
