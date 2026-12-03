<?php

use App\Engine\Account\AccountSections;
use App\Engine\Plugins\PluginManager;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\Settings;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\HtmlString;

uses(RefreshDatabase::class);

require_once __DIR__.'/../Fixtures/plugins/reading-log/reading-log.php';
require_once __DIR__.'/../Fixtures/plugins/margin-note/margin-note.php';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    config()->set('koma.paths.plugins', base_path('tests/Fixtures/plugins'));

    $this->readerA = User::factory()->create(['name' => 'Reader A']);
    $this->readerA->assignRole('Member');
    $this->readerB = User::factory()->create(['name' => 'Reader B']);
    $this->readerB->assignRole('Member');
});

/**
 * Boots the given fixture plugins, in that order, as a new request would,
 * then loads the route files again: they loaded when the test application
 * booted, before any plugin was enabled. The account sections registry is
 * rebuilt too, since plugins add to it while they boot.
 *
 * @param  list<string>  $slugs
 */
function bootAccountPlugins(array $slugs): void
{
    app(Settings::class)->set('enabled_plugins', $slugs);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(PluginRoutes::class);
    app()->forgetInstance(AccountSections::class);
    app(PluginManager::class)->boot();

    app()->call((new ReflectionProperty(RouteServiceProvider::class, 'alwaysLoadRoutesUsing'))->getValue());
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

/** The section titles the account page shows, in order. */
function accountSectionTitles(string $html): array
{
    preg_match_all('/<h2 id="account-section-\d+">([^<]+)<\/h2>/', $html, $matches);

    return array_map('html_entity_decode', $matches[1]);
}

test('core sections come first, then plugin sections in boot order', function () {
    bootAccountPlugins(['margin-note', 'reading-log']);

    $html = $this->actingAs($this->readerA)->get('/account')->assertOk()->getContent();
    expect(accountSectionTitles($html))->toBe(['Your comments', 'Margin notes', 'Reading log', 'Shelf']);

    bootAccountPlugins(['reading-log', 'margin-note']);

    $html = $this->actingAs($this->readerA)->get('/account')->assertOk()->getContent();
    expect(accountSectionTitles($html))->toBe(['Your comments', 'Reading log', 'Shelf', 'Margin notes']);
});

test('plugin sections render between the password form and sign out', function () {
    bootAccountPlugins(['margin-note']);

    $this->actingAs($this->readerA)
        ->get('/account')
        ->assertSeeInOrder(['Profile', 'Password', 'Your comments', 'Margin notes', 'Notes for Reader A', 'Sign out']);
});

test('each section gets only the signed-in reader, so reader A never sees reader B\'s data', function () {
    config()->set('testing.reading_log.entries', [
        $this->readerA->id => ['A read Harbor Lights'],
        $this->readerB->id => ['B read Night Market'],
    ]);
    bootAccountPlugins(['reading-log', 'margin-note']);

    $this->actingAs($this->readerA)
        ->get('/account')
        ->assertSee('A read Harbor Lights')
        ->assertSee('Notes for Reader A')
        ->assertDontSee('B read Night Market')
        ->assertDontSee('Reader B');

    $this->actingAs($this->readerB)
        ->get('/account')
        ->assertSee('B read Night Market')
        ->assertDontSee('A read Harbor Lights');
});

test('a section may return a view, an Htmlable, or a string, which is escaped', function (string $mode, string $expected) {
    config()->set('testing.reading_log.mode', $mode);
    config()->set('testing.reading_log.entries', [$this->readerA->id => ['<i>Harbor</i>']]);
    bootAccountPlugins(['reading-log']);

    $this->actingAs($this->readerA)
        ->get('/account')
        ->assertOk()
        ->assertSee($expected, false)
        ->assertDontSee('<i>Harbor</i>', false);
})->with([
    'view' => ['view', '<ul class="reading-log">'],
    'Htmlable' => ['htmlable', '<p class="reading-log-html">&lt;i&gt;Harbor&lt;/i&gt;</p>'],
    'string' => ['string', '&lt;b&gt;&lt;i&gt;Harbor&lt;/i&gt;&lt;/b&gt;'],
]);

test('a section that returns null is hidden', function () {
    config()->set('testing.reading_log.mode', 'null');
    bootAccountPlugins(['reading-log']);

    $html = $this->actingAs($this->readerA)->get('/account')->assertOk()->getContent();

    expect(accountSectionTitles($html))->toBe(['Your comments', 'Shelf']);
});

test('a section that throws is reported, recorded on the Plugins screen, and left out', function () {
    Exceptions::fake();
    config()->set('testing.reading_log.mode', 'throws');
    bootAccountPlugins(['reading-log', 'margin-note']);

    $html = $this->actingAs($this->readerA)->get('/account')->assertOk()->getContent();

    expect(accountSectionTitles($html))->toBe(['Your comments', 'Shelf', 'Margin notes'])
        ->and(app(PluginManager::class)->failures()['reading-log'])
        ->toMatchArray(['stage' => 'account', 'message' => 'The reading log is unreadable.'])
        ->and(app(PluginManager::class)->isEnabled('reading-log'))->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'The reading log is unreadable.');
});

test('a section that returns anything else is treated as a failure', function () {
    Exceptions::fake();
    config()->set('testing.reading_log.mode', 'wrong');
    bootAccountPlugins(['reading-log']);

    $html = $this->actingAs($this->readerA)->get('/account')->assertOk()->getContent();

    expect(accountSectionTitles($html))->toBe(['Your comments', 'Shelf'])
        ->and(app(PluginManager::class)->failures()['reading-log']['message'])
        ->toContain('returned int instead of a view');
});

test('a section links to its route as View all only while that route exists', function () {
    bootAccountPlugins(['reading-log']);

    $sections = collect(app(AccountSections::class)->render($this->readerA))->keyBy('key');

    expect($sections['reading-log.log']['url'])->toBe(route('plugin.reading-log.history'))
        ->and($sections['reading-log.shelf']['url'])->toBeNull()
        ->and($sections['core:comments']['url'])->toBe(route('account.comments'));

    $this->actingAs($this->readerA)
        ->get('/account')
        ->assertSee('href="'.route('plugin.reading-log.history').'">View all</a>', false);
});

test('a disabled plugin\'s section is absent, even in the process that registered it', function () {
    bootAccountPlugins(['reading-log', 'margin-note']);
    app(PluginManager::class)->disable('reading-log');

    $titles = array_column(app(AccountSections::class)->render($this->readerA), 'title');
    expect($titles)->toBe(['Your comments', 'Margin notes']);

    bootAccountPlugins(['margin-note']);

    $html = $this->actingAs($this->readerA)->get('/account')->assertOk()->getContent();
    expect(accountSectionTitles($html))->toBe(['Your comments', 'Margin notes']);
});

test('section declarations are checked', function (Closure $declare, string $message) {
    $sections = new AccountSections(app(PluginManager::class));

    expect(fn () => $declare($sections))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'bad name' => [fn (AccountSections $s) => $s->add('reading-log', 'Log', 'Log', fn () => null), 'lowercase words joined by hyphens'],
    'blank title' => [fn (AccountSections $s) => $s->add('reading-log', 'log', '  ', fn () => null), 'needs a title'],
    'bad route' => [fn (AccountSections $s) => $s->add('reading-log', 'log', 'Log', fn () => null, 'has spaces'), 'invalid route name'],
    'duplicate' => [function (AccountSections $s) {
        $s->add('reading-log', 'log', 'Log', fn () => null);
        $s->add('reading-log', 'log', 'Log again', fn () => null);
    }, 'already registered'],
    'bad slug' => [fn (AccountSections $s) => $s->add('Reading Log', 'log', 'Log', fn () => null), 'plugin slug'],
]);

test('a plugin route name may leave out or include its prefix', function () {
    $sections = new AccountSections(app(PluginManager::class));

    expect($sections->add('reading-log', 'a', 'A', fn () => null, 'history'))->toBe('reading-log.a');
    $sections->add('reading-log', 'b', 'B', fn () => null, 'plugin.reading-log.history');
    $sections->add('reading-log', 'c', 'C', fn () => null, 'plugin.margin-note.history');

    $routes = (new ReflectionProperty(AccountSections::class, 'plugins'))->getValue($sections);

    expect(array_column($routes, 'route'))->toBe([
        'plugin.reading-log.history',
        'plugin.reading-log.history',
        // Another plugin's route is never reached: it is read under this plugin's prefix.
        'plugin.reading-log.plugin.margin-note.history',
    ]);
});

test('a plugin section cannot take the place of a core section', function () {
    $sections = new AccountSections(app(PluginManager::class));
    $sections->addCore('comments', 'Your comments', fn () => new HtmlString('core'));

    expect($sections->add('core', 'comments', 'Fake comments', fn () => 'plugin'))->toBe('core.comments');
});
