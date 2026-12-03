<?php

use App\Community\AccountComments;
use App\Engine\Account\AccountSections;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

const ACCOUNT_THEMES = ['aozora', 'kasai', 'sumi', 'tankobon'];

/** Account links per layout: Kasai and Sumi repeat theirs in the mobile menu. */
const ACCOUNT_LINKS = ['aozora' => 1, 'kasai' => 2, 'sumi' => 2, 'tankobon' => 1];

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());

    $this->reader = User::factory()->create(['name' => 'Theme Reader']);
    $this->reader->assignRole('Member');
});

function activateAccountTheme(string $theme): void
{
    app(Settings::class)->set('active_theme', $theme);
    app(ThemeManager::class)->registerViews();
}

test('the theme owns both account views', function (string $theme) {
    activateAccountTheme($theme);
    $finder = app('view')->getFinder();

    expect($finder->find('theme::account'))->toBe(realpath(base_path("themes/{$theme}/views/account.blade.php")))
        ->and($finder->find('theme::account-comments'))->toBe(realpath(base_path("themes/{$theme}/views/account-comments.blade.php")));

    $this->actingAs($this->reader)->get('/account')->assertOk()->assertSee('Theme Reader');
    $this->actingAs($this->reader)->get('/account/comments')->assertOk()->assertSee('Your comments');
})->with(ACCOUNT_THEMES);

test('the layout links signed-in readers to their account before Sign out', function (string $theme) {
    activateAccountTheme($theme);

    $html = $this->actingAs($this->reader)->get(route('home'))->assertOk()->getContent();
    $link = 'href="'.route('account').'"';

    expect(substr_count($html, $link))->toBe(ACCOUNT_LINKS[$theme])
        ->and(strpos($html, $link))->toBeLessThan(strpos($html, 'Sign out'));

    auth()->logout();

    $this->get(route('home'))->assertOk()->assertDontSee($link, false)->assertSee('Sign in');
})->with(ACCOUNT_THEMES);

test('the Account link is marked current on the account pages', function (string $theme) {
    activateAccountTheme($theme);

    foreach (['/account', '/account/comments'] as $url) {
        $html = $this->actingAs($this->reader)->get($url)->assertOk()->getContent();

        expect(substr_count($html, 'aria-current="page">Account</a>'))->toBe(ACCOUNT_LINKS[$theme])
            ->and(substr_count($html, 'aria-current="page"'))->toBe(ACCOUNT_LINKS[$theme]);
    }

    $home = $this->actingAs($this->reader)->get(route('home'))->getContent();
    expect($home)->not->toContain('aria-current="page">Account</a>');
})->with(ACCOUNT_THEMES);

test('the theme styles koma-button, koma-button-quiet, and koma-link in its accent', function (string $theme) {
    $css = file_get_contents(base_path("themes/{$theme}/assets/theme.css"));

    expect($css)->toMatch('/\.koma-button\s*\{[^}]*background:\s*var\(--accent\)/')
        ->and($css)->toMatch('/\.koma-button\.koma-button-quiet\s*\{[^}]*\}/')
        ->and($css)->toMatch('/\.koma-link\s*\{[^}]*color:[^;]*var\(--accent\)[^}]*text-decoration:\s*underline/');

    activateAccountTheme($theme);
    $this->actingAs($this->reader)
        ->get('/account')
        ->assertSee('class="koma-button"', false)
        ->assertSee('class="koma-button koma-button-quiet"', false)
        ->assertSee('class="koma-link"', false);
})->with(ACCOUNT_THEMES);

test('Sumi\'s breadcrumb names the account pages', function () {
    activateAccountTheme('sumi');

    $this->actingAs($this->reader)->get('/account')->assertSee('<span class="topbar-path">Account / Profile</span>', false);
    $this->actingAs($this->reader)->get('/account/comments')->assertSee('<span class="topbar-path">Account / Comments</span>', false);
    $this->actingAs($this->reader)->get(route('home'))->assertSee('<span class="topbar-path">Catalog / Home</span>', false);
});

test('the fallback account views render for a theme that leaves them out', function () {
    activateAccountTheme('aozora');
    Route::middleware('web')->get('/_fallback-account/{view}', fn (string $view) => view()->file(resource_path("views/theme/{$view}.blade.php"), [
        'user' => auth()->user(),
        'sections' => app(AccountSections::class)->render(auth()->user()),
        'saved' => 'password',
        'comments' => app(AccountComments::class)->paginate(auth()->user()),
    ]));

    $this->actingAs($this->reader)
        ->get('/_fallback-account/account')
        ->assertOk()
        ->assertSee('action="'.route('account.profile.update').'"', false)
        ->assertSee('action="'.route('account.password.update').'"', false)
        ->assertSee('Password changed. Your other devices are signed out.')
        ->assertSee('Your comments')
        ->assertSee('class="koma-button koma-button-quiet"', false);
    $this->actingAs($this->reader)
        ->get('/_fallback-account/account-comments')
        ->assertOk()
        ->assertSee('You have not posted any comments yet.');
});
