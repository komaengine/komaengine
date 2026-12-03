<?php

use App\Engine\Hooks\HookManager;
use App\Engine\Plugins\PluginCapabilities;
use App\Engine\Plugins\PluginManager;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\Settings;
use App\Livewire\Auth\Register;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Koma\Plugins\MembersOnly\ChaptersPage;
use Koma\Plugins\MembersOnly\MembersOnlyChapters;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);
    config()->set('koma.paths.plugins', base_path('plugins'));

    $this->series = Series::create([
        'title' => 'Paper Lanterns',
        'slug' => 'paper-lanterns',
        'content_rating' => 'safe',
        'is_public' => true,
    ]);
    $this->chapters = collect([1, 2])->map(fn (int $number) => Chapter::create([
        'series_id' => $this->series->id,
        'number' => $number,
        'title' => "Lantern {$number}",
        'status' => Chapter::STATUS_PUBLISHED,
        'published_at' => now()->subHours(3 - $number),
    ]));
    $this->page = Page::create([
        'chapter_id' => $this->chapters[0]->id,
        'sort_order' => 1,
        'image_path' => 'pages/lantern-1.jpg',
    ]);
    Storage::disk('media')->put('pages/lantern-1.jpg', 'page-bytes');

    $this->member = User::factory()->create();
    $this->member->assignRole('Member');
    $this->editor = User::factory()->create();
    $this->editor->assignRole('Editor');
    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('Moderator');
});

/**
 * Enables the plugin as the Plugins screen does (running its migration), then
 * boots it and loads the route files as the next request would.
 */
function enableMembersOnly(): void
{
    expect(app(PluginManager::class)->enable('members-only'))->toBeTrue();

    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(PluginCapabilities::class);
    app()->forgetInstance(PluginRoutes::class);
    app(PluginManager::class)->boot();

    app()->call((new ReflectionProperty(RouteServiceProvider::class, 'alwaysLoadRoutesUsing'))->getValue());
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

function membersOnlyReaderUrl(Chapter $chapter): string
{
    return route('reader', [$chapter->series, $chapter->displayNumber()]);
}

function makeMembersOnly(Chapter $chapter): void
{
    app(MembersOnlyChapters::class)->set($chapter, true);
}

test('the plugin ships disabled and enabling it creates its table', function () {
    $plugin = app(PluginManager::class)->all()['members-only'];

    expect($plugin['enabled'])->toBeFalse()
        ->and($plugin['compatible'])->toBeTrue()
        ->and($plugin['guards_access'])->toBeTrue()
        ->and(Schema::hasTable('plugin_members_only_chapters'))->toBeFalse();

    enableMembersOnly();

    expect(Schema::hasTable('plugin_members_only_chapters'))->toBeTrue()
        ->and(app(PluginManager::class)->failures())->toBe([]);
});

test('a signed-out reader gets the locked page and a signed-in reader reads the chapter', function () {
    enableMembersOnly();
    makeMembersOnly($this->chapters[0]);
    $url = membersOnlyReaderUrl($this->chapters[0]);

    $html = $this->get($url)
        ->assertForbidden()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee('<p>This chapter is for members. Sign in to read it.</p>', false)
        ->assertDontSee('Sign in to read this chapter.')
        ->assertSee('href="'.route('login').'"', false)
        ->assertSee('New here? <a class="koma-link" href="'.route('register').'"', false)
        ->assertSee('Create an account</a></p>', false)
        ->assertDontSee('/pages/', false)
        ->getContent();

    expect(substr_count($html, 'This chapter is for members.'))->toBe(1)
        ->and(session('url.intended'))->toBe($url);

    $this->get(membersOnlyReaderUrl($this->chapters[1]))->assertOk();

    $this->actingAs($this->member)
        ->get($url)
        ->assertOk()
        ->assertDontSee('Sign in to read this chapter.');
});

test('creating an account from the locked page returns to the chapter', function () {
    enableMembersOnly();
    makeMembersOnly($this->chapters[0]);
    $url = membersOnlyReaderUrl($this->chapters[0]);
    $this->get($url)->assertForbidden();

    Livewire::test(Register::class)
        ->set('name', 'New Reader')
        ->set('email', 'new-reader@koma.test')
        ->set('password', 'password1234')
        ->set('password_confirmation', 'password1234')
        ->call('register')
        ->assertRedirect($url);

    $this->get($url)->assertOk()->assertSee($this->page->url(), false);
});

test('the locked page offers no account while readers cannot register', function () {
    enableMembersOnly();
    makeMembersOnly($this->chapters[0]);
    app(Settings::class)->set('allow_registration', false);

    $this->get(membersOnlyReaderUrl($this->chapters[0]))
        ->assertForbidden()
        ->assertSee('This chapter is for members. Sign in to read it.')
        ->assertSee('href="'.route('login').'"', false)
        ->assertDontSee('Create an account')
        ->assertDontSee('data-chapter-locked-panel', false);
});

test('members-only page images are 404 for signed-out readers', function () {
    enableMembersOnly();
    makeMembersOnly($this->chapters[0]);
    $image = route('media.page', [$this->series, $this->chapters[0], $this->page]);

    $this->get($image)->assertNotFound();
    expect($this->actingAs($this->member)->get($image)->assertOk()->streamedContent())->toBe('page-bytes');
});

test('chapter lists show a Members badge on members-only chapters only', function () {
    enableMembersOnly();
    makeMembersOnly($this->chapters[1]);

    $html = $this->get(route('series.show', $this->series))->assertOk()->getContent();

    expect(substr_count($html, '<span class="chapter-badge">Members</span>'))->toBe(1);
});

test('the admin page is open to administrators and editors and lets them mark chapters', function () {
    enableMembersOnly();
    $page = route('admin.plugin.members-only.chapters');

    expect(route('admin.plugin.members-only.chapters', [], false))->toBe('/admin/plugins/members-only/chapters');

    $this->actingAs($this->editor)->get($page)->assertOk()->assertSee('Members-only chapters')->assertSee('Lantern 2');
    $this->actingAs($this->moderator)->get($page)->assertForbidden();
    $this->actingAs($this->member)->get($page)->assertForbidden();
    auth()->logout();
    $this->get($page)->assertRedirect(route('login'));

    Livewire::actingAs($this->editor)
        ->test(ChaptersPage::class)
        ->call('toggle', $this->chapters[1]->id)
        ->set('message', 'Join the reading club to continue.')
        ->call('saveMessage')
        ->assertHasNoErrors();

    expect(DB::table('plugin_members_only_chapters')->pluck('chapter_id')->all())->toBe([$this->chapters[1]->id])
        ->and(app(Settings::class)->get('plugin.members-only.message'))->toBe('Join the reading club to continue.');

    auth()->logout();
    $html = $this->get(membersOnlyReaderUrl($this->chapters[1]))
        ->assertForbidden()
        ->assertSee('<p>Join the reading club to continue.</p>', false)
        ->assertDontSee('This chapter is for members.')
        ->getContent();
    expect(substr_count($html, 'Join the reading club to continue.'))->toBe(1);

    Livewire::actingAs($this->moderator)
        ->test(ChaptersPage::class)
        ->call('toggle', $this->chapters[0]->id)
        ->assertForbidden();
});

test('the menu offers the page under Series & Chapters to those who may use it', function () {
    enableMembersOnly();
    $link = 'href="'.route('admin.plugin.members-only.chapters').'"';

    $this->actingAs($this->editor)->get(route('admin.dashboard'))->assertSee($link, false);
    $this->actingAs($this->moderator)->get(route('admin.dashboard'))->assertDontSee($link, false);
});

test('disabling the plugin opens every chapter again and keeps the marks', function () {
    enableMembersOnly();
    makeMembersOnly($this->chapters[0]);
    $url = membersOnlyReaderUrl($this->chapters[0]);
    $this->get($url)->assertForbidden();

    app(PluginManager::class)->disable('members-only');
    // The next request boots without the plugin's hooks.
    app()->forgetInstance(HookManager::class);

    $this->get($url)->assertOk();
    $this->get(route('series.show', $this->series))->assertDontSee('chapter-badge', false);
    expect(DB::table('plugin_members_only_chapters')->count())->toBe(1);
});

test('deleting a chapter removes its members-only mark', function () {
    enableMembersOnly();
    makeMembersOnly($this->chapters[0]);

    $this->chapters[0]->delete();

    expect(DB::table('plugin_members_only_chapters')->count())->toBe(0);
});
