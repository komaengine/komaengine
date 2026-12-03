<?php

use App\Engine\Settings\Settings;
use App\Livewire\Admin\Settings as SettingsComponent;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());

    $this->reader = User::factory()->create([
        'name' => 'Rin Reader',
        'email' => 'rin@koma.test',
        'password' => 'old-password-123',
        'remember_token' => 'old-remember-token',
    ]);
    $this->reader->assignRole('Member');
});

/** The CSRF middleware skips its check in unit tests; this one checks. */
function enforceAccountCsrf(): void
{
    app()->instance(ValidateCsrfToken::class, new class(app(), app('encrypter')) extends ValidateCsrfToken
    {
        protected function runningUnitTests()
        {
            return false;
        }
    });
}

test('guests are sent to sign in from every account route', function () {
    $this->get('/account')->assertRedirect(route('login'));
    $this->get('/account/comments')->assertRedirect(route('login'));
    $this->put('/account/profile', ['name' => 'Nobody'])->assertRedirect(route('login'));
    $this->put('/account/password', ['password' => 'x'])->assertRedirect(route('login'));
});

test('the account routes keep their names and sit in the web group with AuthenticateSession', function () {
    expect(route('account', absolute: false))->toBe('/account')
        ->and(route('account.comments', absolute: false))->toBe('/account/comments')
        ->and(route('account.profile.update', absolute: false))->toBe('/account/profile')
        ->and(route('account.password.update', absolute: false))->toBe('/account/password');

    $route = app('router')->getRoutes()->getByName('account.password.update');
    $middleware = app('router')->gatherRouteMiddleware($route);

    expect($middleware)->toContain(AuthenticateSession::class)
        ->and($middleware)->toContain(ValidateCsrfToken::class)
        ->and($middleware)->toContain('Illuminate\Routing\Middleware\ThrottleRequests:account');
});

test('a signed-in reader sees their profile, password form, sections, and sign out in the theme layout', function () {
    $this->actingAs($this->reader)
        ->get('/account')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSeeInOrder(['Rin Reader', 'rin@koma.test', 'Profile', 'Password', 'Your comments', 'Sign out', 'To close your account, contact this site.'])
        ->assertSee('action="'.route('account.profile.update').'"', false)
        ->assertSee('action="'.route('account.password.update').'"', false)
        ->assertSee('name="_method" value="PUT"', false)
        ->assertSee('class="koma-button"', false)
        ->assertSee('class="koma-button koma-button-quiet"', false)
        // The theme layout, not Livewire.
        ->assertSee('class="site-header"', false)
        ->assertDontSee('wire:');
});

test('the account page escapes the reader\'s own name', function () {
    $this->reader->update(['name' => '<script>alert(1)</script>']);

    $this->actingAs($this->reader)
        ->get('/account')
        ->assertOk()
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
});

test('a reader changes their name without their password', function () {
    $this->actingAs($this->reader)
        ->from('/account')
        ->put('/account/profile', ['name' => 'Rin Again', 'email' => 'rin@koma.test'])
        ->assertRedirect(route('account').'#profile')
        ->assertSessionHasNoErrors();

    expect($this->reader->fresh()->name)->toBe('Rin Again');

    $this->actingAs($this->reader)->get('/account')->assertSee('Profile saved.');
});

test('an email change needs the current password', function () {
    $this->actingAs($this->reader)
        ->from('/account')
        ->put('/account/profile', ['name' => 'Rin Reader', 'email' => 'rin.new@koma.test'])
        ->assertRedirect(route('account').'#profile')
        ->assertSessionHasErrorsIn('profile', ['current_password']);

    $this->actingAs($this->reader)
        ->from('/account')
        ->put('/account/profile', ['name' => 'Rin Reader', 'email' => 'rin.new@koma.test', 'current_password' => 'wrong-password'])
        ->assertSessionHasErrorsIn('profile', ['current_password']);

    expect($this->reader->fresh()->email)->toBe('rin@koma.test');

    $this->actingAs($this->reader)
        ->from('/account')
        ->put('/account/profile', ['name' => 'Rin Reader', 'email' => 'rin.new@koma.test', 'current_password' => 'old-password-123'])
        ->assertRedirect(route('account').'#profile')
        ->assertSessionHasNoErrors();

    expect($this->reader->fresh()->email)->toBe('rin.new@koma.test');
});

test('profile errors show beside the profile form and keep what was typed', function () {
    $this->actingAs($this->reader)
        ->from('/account')
        ->put('/account/profile', ['name' => '', 'email' => 'not-an-email'])
        ->assertSessionHasErrorsIn('profile', ['name', 'email']);

    $this->actingAs($this->reader)
        ->get('/account')
        ->assertSee('id="account-name-error"', false)
        ->assertSee('id="account-email-error"', false)
        ->assertSee('value="not-an-email"', false)
        ->assertDontSee('id="account-current-password-error"', false);
});

test('an email stays unique', function () {
    User::factory()->create(['email' => 'taken@koma.test']);

    $this->actingAs($this->reader)
        ->from('/account')
        ->put('/account/profile', ['name' => 'Rin Reader', 'email' => 'taken@koma.test', 'current_password' => 'old-password-123'])
        ->assertSessionHasErrorsIn('profile', ['email']);

    expect($this->reader->fresh()->email)->toBe('rin@koma.test');
});

test('a password change needs the current password, a confirmation, and the default rules', function () {
    $this->actingAs($this->reader)
        ->from('/account')
        ->put('/account/password', ['current_password' => 'wrong-password', 'password' => 'new-password-456', 'password_confirmation' => 'new-password-456'])
        ->assertSessionHasErrorsIn('password', ['current_password']);

    $this->actingAs($this->reader)
        ->from('/account')
        ->put('/account/password', ['current_password' => 'old-password-123', 'password' => 'new-password-456', 'password_confirmation' => 'different'])
        ->assertSessionHasErrorsIn('password', ['password']);

    $this->actingAs($this->reader)
        ->from('/account')
        ->put('/account/password', ['current_password' => 'old-password-123', 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertSessionHasErrorsIn('password', ['password']);

    expect(Hash::check('old-password-123', $this->reader->fresh()->password))->toBeTrue()
        ->and($this->reader->fresh()->remember_token)->toBe('old-remember-token');

    $this->actingAs($this->reader)
        ->get('/account')
        ->assertSee('id="account-new-password-error"', false)
        ->assertDontSee('id="account-email-password-error"', false);
});

test('a password change sets a new hash, remember token, and session ID, and keeps this device signed in', function () {
    $this->actingAs($this->reader)->get('/account')->assertOk();
    $before = session()->getId();

    $this->put('/account/password', [
        'current_password' => 'old-password-123',
        'password' => 'new-password-456',
        'password_confirmation' => 'new-password-456',
    ])->assertRedirect(route('account').'#password')->assertSessionHasNoErrors();

    $reader = $this->reader->fresh();
    expect(Hash::check('new-password-456', $reader->password))->toBeTrue()
        ->and($reader->remember_token)->not->toBe('old-remember-token')
        ->and(strlen((string) $reader->remember_token))->toBe(60)
        ->and(session()->getId())->not->toBe($before);

    $this->get('/account')->assertOk()->assertSee('Password changed. Your other devices are signed out.');
    $this->assertAuthenticatedAs($reader);
});

test('a password change signs the reader out on their other devices', function () {
    $guard = Auth::guard('web');

    // Another device's session, as AuthenticateSession left it before the change.
    $otherDevice = [$guard->getName() => $this->reader->id, 'password_hash_web' => $guard->hashPasswordForCookie($this->reader->password)];
    $this->withSession($otherDevice)->get('/account')->assertOk();
    $this->flushSession();
    Auth::forgetGuards();

    $this->actingAs($this->reader)->put('/account/password', [
        'current_password' => 'old-password-123',
        'password' => 'new-password-456',
        'password_confirmation' => 'new-password-456',
    ])->assertSessionHasNoErrors();
    $this->flushSession();
    Auth::forgetGuards();

    $this->withSession($otherDevice)->get('/account')->assertRedirect(route('login'));
    $this->assertGuest();
});

test('the profile and password forms need a CSRF token', function () {
    enforceAccountCsrf();

    $this->actingAs($this->reader)
        ->put('/account/profile', ['name' => 'No Token', 'email' => 'rin@koma.test'])
        ->assertStatus(419);
    $this->actingAs($this->reader)
        ->put('/account/password', ['current_password' => 'old-password-123', 'password' => 'new-password-456', 'password_confirmation' => 'new-password-456'])
        ->assertStatus(419);

    expect($this->reader->fresh()->name)->toBe('Rin Reader')
        ->and(Hash::check('old-password-123', $this->reader->fresh()->password))->toBeTrue();
});

test('profile and password changes are throttled per reader', function () {
    config()->set('koma.account.update_rate_limit_per_minute', 3);

    foreach (range(1, 3) as $attempt) {
        $this->actingAs($this->reader)
            ->from('/account')
            ->put('/account/password', ['current_password' => 'wrong-'.$attempt, 'password' => 'new-password-456', 'password_confirmation' => 'new-password-456'])
            ->assertRedirect(route('account').'#password');
    }

    $this->actingAs($this->reader)
        ->put('/account/profile', ['name' => 'Too Many', 'email' => 'rin@koma.test'])
        ->assertTooManyRequests();
    $this->actingAs($this->reader)->get('/account')->assertOk();

    // Another reader, on their own device, has their own allowance.
    $other = User::factory()->create(['password' => 'other-password-1']);
    $this->flushSession();
    $this->actingAs($other)
        ->put('/account/profile', ['name' => 'Other Reader', 'email' => $other->email])
        ->assertRedirect(route('account').'#profile');
});

test('staff reach the same account page and have it in the admin account menu', function () {
    $admin = User::factory()->create(['name' => 'Ada Admin']);
    $admin->assignRole('Administrator');

    $this->actingAs($admin)->get('/account')->assertOk()->assertSee('Ada Admin');
    $this->actingAs($admin)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSeeInOrder(['Visit site', 'href="'.route('account').'"', 'Your account'], false);
});

test('account and password reset paths cannot be the series permalink base', function (string $base) {
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');

    Livewire::actingAs($admin)
        ->test(SettingsComponent::class, ['tab' => 'permalinks'])
        ->set('values.permalink_series_base', $base)
        ->call('save')
        ->assertHasErrors('values.permalink_series_base');

    expect(app(Settings::class)->has('permalink_series_base'))->toBeFalse();
})->with(['account', 'forgot-password', 'reset-password']);

test('the account page answers before the series routes', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes())->map->getName()->values();

    expect($routes->search('account.comments'))->toBeLessThan($routes->search('series.show'));
});
