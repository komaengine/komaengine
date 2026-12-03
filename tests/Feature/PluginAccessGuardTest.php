<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\Settings;
use App\Livewire\Admin\Extensions;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterAccess;
use App\Publishing\ChapterAccessDecision;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');
    config()->set('koma.paths.plugins', base_path('tests/Fixtures/plugins'));

    $this->series = Series::create([
        'title' => 'Guarded Pages',
        'slug' => 'guarded-pages',
        'content_rating' => 'safe',
        'is_public' => true,
    ]);
    $this->chapter = Chapter::create([
        'series_id' => $this->series->id,
        'number' => 1,
        'status' => Chapter::STATUS_PUBLISHED,
        'published_at' => now()->subMinute(),
    ]);
    $this->page = Page::create([
        'chapter_id' => $this->chapter->id,
        'sort_order' => 1,
        'image_path' => 'pages/guarded-1.jpg',
    ]);
    $this->draft = Chapter::create([
        'series_id' => $this->series->id,
        'number' => 2,
        'status' => Chapter::STATUS_DRAFT,
    ]);
    Storage::disk('media')->put('pages/guarded-1.jpg', 'page-bytes');

    $this->member = User::factory()->create();
    $this->member->assignRole('Member');
    $this->editor = User::factory()->create();
    $this->editor->assignRole('Editor');
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
});

/**
 * Starts the enabled plugins again, as the next request does, with the
 * gatekeeper fixture failing where asked.
 */
function startGuardedPlugins(?string $gatekeeperFails = null): PluginManager
{
    config()->set('testing.gatekeeper_fails', $gatekeeperFails);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(PluginRoutes::class);
    app(PluginManager::class)->boot();

    return app(PluginManager::class);
}

function guardedReaderUrl(Chapter $chapter): string
{
    return route('reader', [$chapter->series, $chapter->displayNumber()]);
}

test('a guard that fails to start stays enabled and closes every chapter', function (string $stage, string $message) {
    Exceptions::fake();
    app(Settings::class)->set('enabled_plugins', ['gatekeeper']);
    $plugins = startGuardedPlugins($stage);

    expect($plugins->isEnabled('gatekeeper'))->toBeTrue()
        ->and($plugins->failures()['gatekeeper'])->toMatchArray(['stage' => $stage, 'message' => $message])
        ->and(array_keys($plugins->failedGuards()))->toBe(['gatekeeper']);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === $message);

    $this->get(guardedReaderUrl($this->chapter))
        ->assertForbidden()
        ->assertSee('This chapter cannot be opened right now. Please try again later.')
        ->assertDontSee('Sign in to read this chapter.')
        ->assertDontSee('/pages/', false);
    $this->actingAs($this->member)
        ->get(guardedReaderUrl($this->chapter))
        ->assertForbidden()
        ->assertSee('This chapter cannot be opened right now. Please try again later.')
        ->assertDontSee('/pages/', false);
    $this->get(guardedReaderUrl($this->draft))->assertNotFound();

    $access = app(ChapterAccess::class);
    foreach ([ChapterAccess::READER, ChapterAccess::MEDIA, ChapterAccess::COMMENT] as $context) {
        $decision = $access->decide($this->chapter, $this->member, $context);

        expect($decision->reason())->toBe(ChapterAccessDecision::PLUGIN_ERROR)
            ->and($decision->deniedBy())->toBe('gatekeeper');
    }
    expect($access->decide($this->draft, $this->member, ChapterAccess::READER)->reason())
        ->toBe(ChapterAccessDecision::UNPUBLISHED);
})->with([
    'in register()' => ['register', 'Intentional gatekeeper registration failure.'],
    'in boot()' => ['boot', 'Intentional gatekeeper boot failure.'],
]);

test('page images return 404 while a guard fails to start, for editors too', function () {
    Exceptions::fake();
    app(Settings::class)->set('enabled_plugins', ['gatekeeper']);
    startGuardedPlugins('register');

    $this->get($this->page->url())->assertNotFound()->assertDontSee('page-bytes');
    $this->actingAs($this->member)->get($this->page->url())->assertNotFound()->assertDontSee('page-bytes');
    $this->actingAs($this->editor)->get($this->page->url())->assertNotFound()->assertDontSee('page-bytes');
});

test('a plugin that does not declare guards_access is still disabled when it fails to start', function () {
    Exceptions::fake();
    app(Settings::class)->set('enabled_plugins', ['broken']);
    $plugins = startGuardedPlugins();

    expect($plugins->isEnabled('broken'))->toBeFalse()
        ->and($plugins->failures()['broken']['stage'])->toBe('register')
        ->and($plugins->failedGuards())->toBe([])
        ->and($plugins->all()['broken']['guards_access'])->toBeFalse();

    $this->get(guardedReaderUrl($this->chapter))->assertOk()->assertSee($this->page->url(), false);
    $this->get($this->page->url())->assertOk();
});

test('staff disabling a failed guard opens its chapters', function () {
    Exceptions::fake();
    app(Settings::class)->set('enabled_plugins', ['gatekeeper']);
    startGuardedPlugins('register');

    Livewire::actingAs($this->admin)
        ->test(Extensions::class, ['tab' => 'plugins'])
        ->assertSee('Failed during register: every chapter is closed')
        ->call('togglePlugin', 'gatekeeper')
        ->assertDontSee('every chapter is closed')
        ->assertSee('Disabled after register failure');

    expect(app(PluginManager::class)->isEnabled('gatekeeper'))->toBeFalse()
        ->and(app(PluginManager::class)->failedGuards())->toBe([])
        ->and(app(ChapterAccess::class)->decide($this->chapter, null, ChapterAccess::READER)->allowed())->toBeTrue();

    // The next request does not start the plugin at all.
    expect(startGuardedPlugins('register')->failedGuards())->toBe([])
        ->and(app(ChapterAccess::class)->decide($this->chapter, null, ChapterAccess::MEDIA)->allowed())->toBeTrue();
    $this->get(guardedReaderUrl($this->chapter))->assertOk()->assertSee($this->page->url(), false);
    $this->get($this->page->url())->assertOk();
});

test('a failed guard serves chapters by its own rules again once it starts cleanly', function () {
    Exceptions::fake();
    app(Settings::class)->set('enabled_plugins', ['gatekeeper']);
    startGuardedPlugins('register');
    $this->actingAs($this->member)->get(guardedReaderUrl($this->chapter))->assertForbidden();

    $plugins = startGuardedPlugins();

    expect($plugins->isEnabled('gatekeeper'))->toBeTrue()
        ->and($plugins->failedGuards())->toBe([])
        ->and($plugins->failures()['gatekeeper']['stage'])->toBe('register');
    $this->get(guardedReaderUrl($this->chapter))->assertOk()->assertSee($this->page->url(), false);
    $this->get($this->page->url())->assertOk();
    expect(app(ChapterAccess::class)->decide($this->chapter, null, ChapterAccess::READER)->reason())
        ->toBe(ChapterAccessDecision::SIGN_IN_REQUIRED);

    Livewire::actingAs($this->admin)
        ->test(Extensions::class, ['tab' => 'plugins'])
        ->assertSee('Failed during register')
        ->assertDontSee('every chapter is closed');
});

test('the Plugins screen tells a guard closing every chapter from a plugin disabled after a failure', function () {
    Exceptions::fake();
    app(Settings::class)->set('enabled_plugins', ['gatekeeper', 'broken']);
    startGuardedPlugins('boot');

    Livewire::actingAs($this->admin)
        ->test(Extensions::class, ['tab' => 'plugins'])
        ->assertSeeInOrder([
            'Broken Fixture',
            'Disabled after register failure',
            'Gatekeeper Fixture',
            'Guards access',
            'Failed during boot: every chapter is closed',
            'Intentional gatekeeper boot failure.',
            'disable it to open the chapters it restricts to everyone',
        ])
        ->assertSeeHtml("wire:click=\"togglePlugin('gatekeeper')\"");
});

test('a guard the site no longer meets the requirements of closes every chapter too', function () {
    app(Settings::class)->set('enabled_plugins', ['gatekeeper']);
    config()->set('koma.version', '0.0.1');
    $plugins = startGuardedPlugins();

    expect($plugins->isEnabled('gatekeeper'))->toBeTrue()
        ->and($plugins->failedGuards()['gatekeeper']['stage'])->toBe('compatibility');
    $this->actingAs($this->member)->get(guardedReaderUrl($this->chapter))->assertForbidden();
});

test('a guard whose route callback throws closes every chapter too', function () {
    Exceptions::fake();
    app(Settings::class)->set('enabled_plugins', ['gatekeeper']);
    $plugins = startGuardedPlugins('routes');

    // Load the route files again, as a request with the plugin enabled does.
    app()->call((new ReflectionProperty(RouteServiceProvider::class, 'alwaysLoadRoutesUsing'))->getValue());
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();

    expect($plugins->isEnabled('gatekeeper'))->toBeTrue()
        ->and($plugins->failedGuards()['gatekeeper'])->toBe([
            'stage' => 'routes',
            'message' => 'Intentional gatekeeper route failure.',
        ]);
    $this->actingAs($this->member)->get(guardedReaderUrl($this->chapter))->assertForbidden();
    $this->get(route('home'))->assertOk();
});
