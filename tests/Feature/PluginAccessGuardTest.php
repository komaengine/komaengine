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
use Illuminate\Support\Facades\File;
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

/**
 * Starts the enabled plugins again as a process whose plugins folder holds
 * none of the fixtures, such as a container missing a plugin copied by hand
 * into another one.
 */
function startWithoutGuardFolder(): PluginManager
{
    config()->set('koma.paths.plugins', base_path('tests/Fixtures/no-plugins-here'));

    return startGuardedPlugins();
}

/** Starts the enabled plugins again as a process that has the fixtures. */
function startWithGuardFolder(): PluginManager
{
    config()->set('koma.paths.plugins', base_path('tests/Fixtures/plugins'));

    return startGuardedPlugins();
}

test('a guard whose manifest one process cannot find stays enabled and keeps its chapters closed to guests', function () {
    app()->forgetInstance(PluginManager::class);
    expect(app(PluginManager::class)->enable('gatekeeper'))->toBeTrue()
        ->and(app(PluginManager::class)->recordedGuards())->toBe(['gatekeeper']);

    $plugins = startWithoutGuardFolder();

    expect($plugins->isEnabled('gatekeeper'))->toBeTrue()
        ->and(app(Settings::class)->get('enabled_plugins'))->toBe(['gatekeeper'])
        ->and($plugins->recordedGuards())->toBe(['gatekeeper'])
        ->and($plugins->failedGuards())->toBe([
            'gatekeeper' => ['stage' => 'loading', 'message' => 'The plugin manifest could not be found.'],
        ])
        ->and($plugins->missingGuards())->toHaveKey('gatekeeper')
        ->and($plugins->failures()['gatekeeper'])->toMatchArray([
            'stage' => 'loading',
            'message' => 'The plugin manifest could not be found.',
        ]);

    $this->get(guardedReaderUrl($this->chapter))
        ->assertForbidden()
        ->assertSee('This chapter cannot be opened right now. Please try again later.')
        ->assertDontSee('/pages/', false);
    $this->get($this->page->url())->assertNotFound()->assertDontSee('page-bytes');
    expect(app(ChapterAccess::class)->decide($this->chapter, null, ChapterAccess::READER)->deniedBy())->toBe('gatekeeper');

    // The next process without the folder is closed the same way, rather
    // than finding the guard disabled and the chapter open.
    expect(array_keys(startWithoutGuardFolder()->failedGuards()))->toBe(['gatekeeper']);
    $this->get(guardedReaderUrl($this->chapter))->assertForbidden();

    // A process that has the folder serves chapters by the guard's rules.
    $plugins = startWithGuardFolder();

    expect($plugins->isEnabled('gatekeeper'))->toBeTrue()
        ->and($plugins->failedGuards())->toBe([]);
    $this->get(guardedReaderUrl($this->chapter))->assertForbidden()->assertSee('Sign in to read this chapter.');
    $this->actingAs($this->member)->get(guardedReaderUrl($this->chapter))->assertOk()->assertSee($this->page->url(), false);
});

test('a guard enabled before its flag was recorded is recorded by the next process that reads its manifest', function () {
    // As a site updated from 1.4.0 has it: enabled, with nothing recorded.
    app(Settings::class)->set('enabled_plugins', ['gatekeeper']);
    expect(app(Settings::class)->get(PluginManager::GUARD_SETTING))->toBeNull()
        ->and(startWithGuardFolder()->recordedGuards())->toBe(['gatekeeper']);

    $plugins = startWithoutGuardFolder();

    expect($plugins->isEnabled('gatekeeper'))->toBeTrue()
        ->and(array_keys($plugins->failedGuards()))->toBe(['gatekeeper']);
    $this->get(guardedReaderUrl($this->chapter))->assertForbidden();
});

test('the Plugins screen lists a guard whose manifest cannot be found, and disabling it opens its chapters', function () {
    app()->forgetInstance(PluginManager::class);
    app(PluginManager::class)->enable('gatekeeper');
    startWithoutGuardFolder();

    Livewire::actingAs($this->admin)
        ->test(Extensions::class, ['tab' => 'plugins'])
        ->assertSeeInOrder([
            'Not loaded',
            'gatekeeper',
            'The plugin manifest could not be found.',
            'This plugin is enabled and guards chapter access, so every chapter is closed until it loads again.',
        ])
        ->assertSeeHtml("wire:click=\"togglePlugin('gatekeeper')\"")
        ->call('togglePlugin', 'gatekeeper')
        ->assertDontSee('every chapter is closed');

    expect(app(PluginManager::class)->isEnabled('gatekeeper'))->toBeFalse()
        ->and(app(PluginManager::class)->recordedGuards())->toBe([])
        ->and(app(PluginManager::class)->failedGuards())->toBe([])
        ->and(startWithoutGuardFolder()->failedGuards())->toBe([]);
    $this->get(guardedReaderUrl($this->chapter))->assertOk()->assertSee($this->page->url(), false);
    $this->get($this->page->url())->assertOk();
});

test('a plugin that does not guard access is still disabled for every process when its manifest cannot be found', function () {
    app()->forgetInstance(PluginManager::class);
    expect(app(PluginManager::class)->enable('margin-note'))->toBeTrue()
        ->and(app(PluginManager::class)->recordedGuards())->toBe([]);

    $plugins = startWithoutGuardFolder();

    expect($plugins->isEnabled('margin-note'))->toBeFalse()
        ->and(app(Settings::class)->get('enabled_plugins'))->toBe([])
        ->and($plugins->failures()['margin-note'])->toMatchArray([
            'stage' => 'loading',
            'message' => 'The plugin manifest could not be found.',
        ])
        ->and($plugins->failedGuards())->toBe([])
        ->and($plugins->missingGuards())->toBe([]);
    $this->get(guardedReaderUrl($this->chapter))->assertOk()->assertSee($this->page->url(), false);

    // A process that has the folder does not start it either.
    expect(startWithGuardFolder()->isEnabled('margin-note'))->toBeFalse();
});

test('a guard updated to a manifest without guards_access is no longer recorded as a guard', function () {
    $folder = sys_get_temp_dir().'/koma-guard-update-'.bin2hex(random_bytes(6));
    File::copyDirectory(base_path('tests/Fixtures/plugins/gatekeeper'), $folder.'/gatekeeper');

    try {
        config()->set('koma.paths.plugins', $folder);
        app()->forgetInstance(PluginManager::class);
        expect(app(PluginManager::class)->enable('gatekeeper'))->toBeTrue()
            ->and(app(PluginManager::class)->recordedGuards())->toBe(['gatekeeper']);

        $manifest = json_decode(File::get($folder.'/gatekeeper/plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($manifest['guards_access']);
        File::put($folder.'/gatekeeper/plugin.json', json_encode($manifest, JSON_THROW_ON_ERROR));

        expect(startGuardedPlugins()->recordedGuards())->toBe([]);

        $plugins = startWithoutGuardFolder();

        expect($plugins->isEnabled('gatekeeper'))->toBeFalse()
            ->and($plugins->failedGuards())->toBe([]);
    } finally {
        File::deleteDirectory($folder);
    }
});
