<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Livewire\Auth\Login;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;

// The fixture plugin is loaded here as in ChapterAccessTest.
require_once __DIR__.'/../Fixtures/plugins/chapter-gate/chapter-gate.php';

uses(RefreshDatabase::class);

const LOCKED_THEMES = ['aozora', 'kasai', 'sumi', 'tankobon'];

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');
    app(Settings::class)->set('installed_at', now()->toIso8601String());

    $this->series = Series::create([
        'title' => 'Lantern Archive',
        'slug' => 'lantern-archive',
        'content_rating' => 'safe',
        'is_public' => true,
    ]);
    $this->chapters = collect([1, 2])->map(fn (int $number) => Chapter::create([
        'series_id' => $this->series->id,
        'number' => $number,
        'title' => "Night {$number}",
        'status' => Chapter::STATUS_PUBLISHED,
        'published_at' => now()->subHours(3 - $number),
    ]));
    $this->page = Page::create([
        'chapter_id' => $this->chapters[0]->id,
        'sort_order' => 1,
        'image_path' => 'pages/lantern-1.jpg',
    ]);
    Storage::disk('media')->put('pages/lantern-1.jpg', 'page-bytes');

    $this->member = User::factory()->create(['email' => 'reader@koma.test', 'password' => 'password']);
    $this->member->assignRole('Member');
});

/** Activates a built-in theme and boots the chapter-gate fixture with the given behavior. */
function lockedThemeWithGate(string $theme, string $mode, array $config = []): void
{
    app(Settings::class)->set('active_theme', $theme);
    app(ThemeManager::class)->registerViews();

    config()->set('koma.paths.plugins', base_path('tests/Fixtures/plugins'));
    config()->set(['testing.chapter_gate' => $mode, ...$config]);
    app(Settings::class)->set('enabled_plugins', ['chapter-gate']);
    app()->forgetInstance(PluginManager::class);
    app(PluginManager::class)->boot();
}

function lockedReaderUrl(Chapter $chapter): string
{
    return route('reader', [$chapter->series, $chapter->displayNumber()]);
}

test('a plugin-locked chapter renders the theme locked view without any page', function (string $theme) {
    lockedThemeWithGate($theme, 'guests', ['testing.chapter_gate_panel' => 'html']);
    $url = lockedReaderUrl($this->chapters[0]);

    expect(app('view')->getFinder()->find('theme::chapter-locked'))
        ->toBe(realpath(base_path("themes/{$theme}/views/chapter-locked.blade.php")));

    $this->get($url)
        ->assertForbidden()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee('chapter-locked-card', false)
        ->assertSee('Chapter 1 · Night 1')
        ->assertSee('Lantern Archive')
        ->assertSee('Sign in to read this chapter.')
        ->assertSee('href="'.route('login').'"', false)
        ->assertSee('href="'.route('series.show', $this->series).'"', false)
        ->assertSee('<p class="qa-panel">Members read <strong>free</strong> (sign_in_required).</p>', false)
        ->assertSee('href="'.lockedReaderUrl($this->chapters[1]).'" rel="next"', false)
        ->assertDontSee('/pages/', false)
        ->assertDontSee('readerConfig', false)
        ->assertDontSee('page-bytes');

    expect(session('url.intended'))->toBe($url);
})->with(LOCKED_THEMES);

test('an allowed reader keeps the normal reader in every theme', function (string $theme) {
    lockedThemeWithGate($theme, 'guests', ['testing.chapter_gate_panel' => 'html']);

    $this->actingAs($this->member)
        ->get(lockedReaderUrl($this->chapters[0]))
        ->assertOk()
        ->assertSee($this->page->url(), false)
        ->assertSee('readerConfig', false)
        ->assertDontSee('chapter-locked', false)
        ->assertDontSee('qa-panel', false);
})->with(LOCKED_THEMES);

test('a string panel is escaped and the locked page offers no sign-in to a signed-in reader', function (string $theme) {
    lockedThemeWithGate($theme, 'everyone', ['testing.chapter_gate_panel' => 'text']);

    $this->actingAs($this->member)
        ->get(lockedReaderUrl($this->chapters[1]))
        ->assertForbidden()
        ->assertSee('&lt;b&gt;Join&lt;/b&gt; today', false)
        ->assertDontSee('<b>Join</b>', false)
        ->assertSee('This chapter is not available to you.')
        ->assertDontSee('Sign in to read this chapter.')
        ->assertSee('href="'.lockedReaderUrl($this->chapters[0]).'" rel="prev"', false);
})->with(LOCKED_THEMES);

test('the denying plugin\'s message replaces core\'s line, escaped, and the reason still decides sign-in', function (string $theme) {
    lockedThemeWithGate($theme, 'guests', ['testing.chapter_gate_message' => '<b>Patrons</b> read this one first.']);

    $this->get(lockedReaderUrl($this->chapters[0]))
        ->assertForbidden()
        ->assertSee('<p>&lt;b&gt;Patrons&lt;/b&gt; read this one first.</p>', false)
        ->assertDontSee('<b>Patrons</b>', false)
        ->assertDontSee('Sign in to read this chapter.')
        ->assertSee('href="'.route('login').'"', false);

    lockedThemeWithGate($theme, 'everyone', ['testing.chapter_gate_message' => 'Patrons only.']);

    $this->actingAs($this->member)
        ->get(lockedReaderUrl($this->chapters[0]))
        ->assertForbidden()
        ->assertSee('Patrons only.')
        ->assertDontSee('This chapter is not available to you.')
        ->assertDontSee('href="'.route('login').'"', false);
})->with(LOCKED_THEMES);

test('a plugin_error denial keeps core\'s line even when the plugin words it', function () {
    lockedThemeWithGate('sumi', 'plugin_error', ['testing.chapter_gate_message' => 'Nothing to see here.']);

    $this->get(lockedReaderUrl($this->chapters[0]))
        ->assertForbidden()
        ->assertSee('This chapter cannot be opened right now. Please try again later.')
        ->assertDontSee('Nothing to see here.');
});

test('chapter badges render once per chapter, escaped, in series and home lists', function (string $theme) {
    lockedThemeWithGate($theme, 'allow', ['testing.chapter_gate_badge' => '<i>Members</i>']);
    $escaped = '<span class="chapter-badge">&lt;i&gt;Members&lt;/i&gt;</span>';

    foreach ([route('series.show', $this->series), route('home')] as $url) {
        $html = $this->get($url)->assertOk()->assertDontSee('<i>Members</i>', false)->assertDontSee('Ghost')->getContent();

        expect(substr_count($html, $escaped))->toBeGreaterThanOrEqual(2);
    }
})->with(LOCKED_THEMES);

test('without a badge callback the chapter lists carry no badge markup', function (string $theme) {
    lockedThemeWithGate($theme, 'allow');

    $this->get(route('series.show', $this->series))->assertOk()->assertDontSee('chapter-badge', false);
    $this->get(route('home'))->assertOk()->assertDontSee('chapter-badge', false);
})->with(LOCKED_THEMES);

test('signing in from a locked chapter returns to it', function () {
    lockedThemeWithGate('aozora', 'guests');
    $url = lockedReaderUrl($this->chapters[0]);

    $this->get($url)->assertForbidden();

    Livewire::test(Login::class)
        ->set('email', 'reader@koma.test')
        ->set('password', 'password')
        ->call('login')
        ->assertRedirect($url);

    $this->get($url)->assertOk()->assertSee($this->page->url(), false);
});

test('a failing access callback or panel still renders the locked page', function () {
    Exceptions::fake();

    lockedThemeWithGate('kasai', 'throw', ['testing.chapter_gate_panel' => 'throw']);
    $this->get(lockedReaderUrl($this->chapters[0]))
        ->assertForbidden()
        ->assertSee('This chapter cannot be opened right now. Please try again later.')
        ->assertDontSee('/pages/', false);

    lockedThemeWithGate('kasai', 'guests', ['testing.chapter_gate_panel' => 'throw']);
    $this->get(lockedReaderUrl($this->chapters[0]))
        ->assertForbidden()
        ->assertSee('Sign in to read this chapter.')
        ->assertDontSee('data-chapter-locked-panel', false);

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Intentional locked panel failure.');
});

test('the application fallback locked view renders for themes without one', function () {
    lockedThemeWithGate('aozora', 'guests', ['testing.chapter_gate_panel' => 'html']);
    // A theme without chapter-locked.blade.php: the app fallback answers first,
    // and Aozora still supplies the layout.
    View::replaceNamespace('theme', [resource_path('views/theme'), base_path('themes/aozora/views')]);

    expect(app('view')->getFinder()->find('theme::chapter-locked'))
        ->toBe(realpath(resource_path('views/theme/chapter-locked.blade.php')));

    $this->get(lockedReaderUrl($this->chapters[0]))
        ->assertForbidden()
        ->assertSee('chapter-locked-card', false)
        ->assertSee('Sign in to read this chapter.')
        ->assertSee('qa-panel', false)
        ->assertDontSee('/pages/', false);
});
