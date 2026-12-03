<?php

use App\Engine\Settings\Settings;
use App\Http\Controllers\PasswordResetController;
use App\Livewire\Auth\Login;
use App\Models\User;
use App\Notifications\EmailAddressChanged;
use App\Notifications\PasswordResetLink;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;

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

/** Mail that reaches inboxes: SMTP and a real From address. */
function mailIsSetUp(string $mailer = 'smtp', string $from = 'koma@example.org'): void
{
    config(['mail.default' => $mailer, 'mail.from.address' => $from]);
}

/** The token the fake notification carried to `$user`. */
function sentResetToken(User $user): string
{
    $token = null;
    Notification::assertSentTo($user, PasswordResetLink::class, function (PasswordResetLink $notification) use (&$token) {
        $token = $notification->token;

        return true;
    });

    return $token;
}

test('in log mode the login page has no reset link and every reset route answers 404', function (Closure $setup) {
    $setup();

    Livewire::test(Login::class)->assertDontSee('Forgot your password?');
    $this->get('/login')->assertOk()->assertDontSee('Forgot your password?');

    $this->get('/forgot-password')->assertNotFound();
    $this->post('/forgot-password', ['email' => 'rin@koma.test'])->assertNotFound();
    $this->get('/reset-password/some-token?email=rin@koma.test')->assertNotFound();
    $this->post('/reset-password', ['token' => 'x', 'email' => 'rin@koma.test', 'password' => 'new-password-456', 'password_confirmation' => 'new-password-456'])->assertNotFound();

    expect(DB::table('password_reset_tokens')->count())->toBe(0);
})->with([
    'log mode' => [fn () => config(['mail.default' => 'log', 'mail.from.address' => 'koma@example.org'])],
    'the test array mailer' => [fn () => config(['mail.default' => 'array', 'mail.from.address' => 'koma@example.org'])],
    'SMTP without a From address' => [fn () => config(['mail.default' => 'smtp', 'mail.from.address' => ''])],
    'SMTP with the placeholder From address' => [fn () => config(['mail.default' => 'smtp', 'mail.from.address' => 'hello@example.com'])],
]);

test('with SMTP or sendmail and a From address, the login page links to the forgot form', function (string $mailer) {
    mailIsSetUp($mailer);

    Livewire::test(Login::class)
        ->assertSee('Forgot your password?')
        ->assertSee('href="'.route('password.request').'"', false);

    $this->get('/forgot-password')
        ->assertOk()
        ->assertSee('Forgot your password?')
        ->assertSee('action="'.route('password.email').'"', false);
})->with(['smtp', 'sendmail']);

test('the reset routes keep the names Laravel expects', function () {
    expect(route('password.request', absolute: false))->toBe('/forgot-password')
        ->and(route('password.email', absolute: false))->toBe('/forgot-password')
        ->and(route('password.reset', ['token' => 'abc'], absolute: false))->toBe('/reset-password/abc')
        ->and(route('password.update', absolute: false))->toBe('/reset-password');
});

test('the forgot form gives the same reply for a known address, an unknown one, and a throttled one', function () {
    mailIsSetUp();
    Notification::fake();

    $known = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'rin@koma.test']);
    $unknown = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nobody@koma.test']);
    $throttled = $this->from('/forgot-password')->post('/forgot-password', ['email' => 'rin@koma.test']);

    foreach ([$known, $unknown, $throttled] as $response) {
        $response->assertRedirect('/forgot-password')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', PasswordResetController::SENT);
    }

    // The broker sends one link a minute per account.
    Notification::assertSentToTimes($this->reader, PasswordResetLink::class, 1);
    Notification::assertCount(1);

    $this->get('/forgot-password')->assertSee(PasswordResetController::SENT);
});

test('the reset link is built from APP_URL, not the request host', function () {
    mailIsSetUp();
    Notification::fake();

    $this->post('http://evil.example/forgot-password', ['email' => 'rin@koma.test'])->assertSessionHasNoErrors();

    Notification::assertSentTo($this->reader, PasswordResetLink::class, function (PasswordResetLink $notification) {
        $mail = $notification->toMail($this->reader);

        expect($mail->actionUrl)->toBe('http://localhost/reset-password/'.$notification->token.'?email=rin%40koma.test')
            ->and($mail->subject)->toContain('Reset your password')
            ->and(implode(' ', $mail->introLines).' '.implode(' ', $mail->outroLines))->toContain('60 minutes');

        return true;
    });
});

test('on a site in a subdirectory the reset link keeps the path once', function () {
    config(['app.url' => 'https://manga.example/library']);
    URL::forceRootUrl('https://manga.example/library');

    $url = (new PasswordResetLink('token-123'))->toMail($this->reader)->actionUrl;

    expect($url)->toBe('https://manga.example/library/reset-password/token-123?email=rin%40koma.test');
});

test('a reader resets their password with the emailed token and signs in again', function () {
    mailIsSetUp();
    Notification::fake();
    $this->post('/forgot-password', ['email' => 'rin@koma.test']);
    $token = sentResetToken($this->reader);

    $this->get('/reset-password/'.$token.'?email=rin@koma.test')
        ->assertOk()
        ->assertSee('value="'.$token.'"', false)
        ->assertSee('value="rin@koma.test"', false)
        ->assertSee('action="'.route('password.update').'"', false);

    $this->post('/reset-password', [
        'token' => $token,
        'email' => 'rin@koma.test',
        'password' => 'new-password-456',
        'password_confirmation' => 'new-password-456',
    ])->assertRedirect(route('login'))->assertSessionHas('status');

    $reader = $this->reader->fresh();
    expect(Hash::check('new-password-456', $reader->password))->toBeTrue()
        ->and($reader->remember_token)->not->toBe('old-remember-token')
        ->and(DB::table('password_reset_tokens')->count())->toBe(0);
    $this->assertGuest();

    // Signing in is the reader's own step, with the new password.
    $this->get('/login')->assertSee('Your password has been reset. Sign in with your new password.');
    expect(Auth::attempt(['email' => 'rin@koma.test', 'password' => 'old-password-123']))->toBeFalse()
        ->and(Auth::attempt(['email' => 'rin@koma.test', 'password' => 'new-password-456']))->toBeTrue();
});

test('a reset signs the account out on every other device', function () {
    mailIsSetUp();
    Notification::fake();
    $guard = Auth::guard('web');
    $otherDevice = [$guard->getName() => $this->reader->id, 'password_hash_web' => $guard->hashPasswordForCookie($this->reader->password)];

    $this->withSession($otherDevice)->get('/account')->assertOk();
    $this->flushSession();
    Auth::forgetGuards();

    $this->post('/forgot-password', ['email' => 'rin@koma.test']);
    $this->post('/reset-password', [
        'token' => sentResetToken($this->reader),
        'email' => 'rin@koma.test',
        'password' => 'new-password-456',
        'password_confirmation' => 'new-password-456',
    ])->assertRedirect(route('login'));
    $this->flushSession();
    Auth::forgetGuards();

    $this->withSession($otherDevice)->get('/account')->assertRedirect(route('login'));
    $this->assertGuest();
});

test('a token works once, for its own address, and until it expires', function () {
    mailIsSetUp();
    Notification::fake();
    $other = User::factory()->create(['email' => 'other@koma.test', 'password' => 'other-password-1']);
    $reset = fn (string $token, string $email) => $this->from('/reset-password/'.$token)->post('/reset-password', [
        'token' => $token,
        'email' => $email,
        'password' => 'new-password-456',
        'password_confirmation' => 'new-password-456',
    ]);

    $this->post('/forgot-password', ['email' => 'rin@koma.test']);
    $token = sentResetToken($this->reader);

    // Another account's address, or a made-up token, reads as invalid.
    $reset($token, 'other@koma.test')->assertSessionHasErrors(['email' => PasswordResetController::INVALID]);
    $reset('made-up-token', 'rin@koma.test')->assertSessionHasErrors(['email' => PasswordResetController::INVALID]);
    $reset($token, 'nobody@koma.test')->assertSessionHasErrors(['email' => PasswordResetController::INVALID]);
    expect(Hash::check('other-password-1', $other->fresh()->password))->toBeTrue();

    // Expired after 60 minutes.
    $this->travel(61)->minutes();
    $reset($token, 'rin@koma.test')->assertSessionHasErrors(['email' => PasswordResetController::INVALID]);
    expect(Hash::check('old-password-123', $this->reader->fresh()->password))->toBeTrue();
    $this->travelBack();

    // A fresh token works once.
    $this->post('/forgot-password', ['email' => 'rin@koma.test']);
    $fresh = null;
    Notification::assertSentTo($this->reader, PasswordResetLink::class, function (PasswordResetLink $notification) use (&$fresh) {
        $fresh = $notification->token;

        return true;
    });
    $reset($fresh, 'rin@koma.test')->assertRedirect(route('login'));
    $reset($fresh, 'rin@koma.test')->assertSessionHasErrors(['email' => PasswordResetController::INVALID]);
});

test('a new password must follow the password rules', function () {
    mailIsSetUp();
    Notification::fake();
    $this->post('/forgot-password', ['email' => 'rin@koma.test']);
    $token = sentResetToken($this->reader);

    $this->from('/reset-password/'.$token)->post('/reset-password', [
        'token' => $token, 'email' => 'rin@koma.test', 'password' => 'short', 'password_confirmation' => 'short',
    ])->assertSessionHasErrors('password');
    $this->from('/reset-password/'.$token)->post('/reset-password', [
        'token' => $token, 'email' => 'rin@koma.test', 'password' => 'new-password-456', 'password_confirmation' => 'different-456',
    ])->assertSessionHasErrors('password');

    expect(Hash::check('old-password-123', $this->reader->fresh()->password))->toBeTrue();
});

test('requests are limited per IP address a minute', function () {
    mailIsSetUp();
    Notification::fake();
    config(['koma.account.password_reset_per_minute' => 3, 'koma.account.password_reset_per_hour' => 100]);

    foreach (range(1, 3) as $n) {
        $this->post('/forgot-password', ['email' => "reader{$n}@koma.test"])->assertRedirect();
    }

    $this->post('/forgot-password', ['email' => 'reader4@koma.test'])->assertTooManyRequests();
    $this->post('/reset-password', ['token' => 'x', 'email' => 'reader5@koma.test', 'password' => 'p', 'password_confirmation' => 'p'])->assertTooManyRequests();

    // Another address is not held up.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->post('/forgot-password', ['email' => 'reader4@koma.test'])
        ->assertRedirect();
});

test('requests are limited per email address an hour, from any IP address', function () {
    mailIsSetUp();
    Notification::fake();
    config(['koma.account.password_reset_per_minute' => 100, 'koma.account.password_reset_per_hour' => 2]);

    foreach (['203.0.113.1', '203.0.113.2'] as $ip) {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/forgot-password', ['email' => 'Rin@Koma.test'])
            ->assertRedirect();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.3'])
        ->post('/forgot-password', ['email' => 'rin@koma.test'])
        ->assertTooManyRequests();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.3'])
        ->post('/forgot-password', ['email' => 'other@koma.test'])
        ->assertRedirect();
});

test('a delivery failure is reported and shown, never an exception page, and the reader can ask again', function () {
    Exceptions::fake();
    mailIsSetUp();
    // Nothing listens on port 1, so the SMTP connection is refused.
    config(['mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.scheme' => null]);
    app()->forgetInstance('mail.manager');
    app()->forgetInstance('mailer');

    $this->from('/forgot-password')
        ->post('/forgot-password', ['email' => 'rin@koma.test'])
        ->assertRedirect('/forgot-password')
        ->assertSessionHasErrors(['email' => PasswordResetController::NOT_SENT])
        ->assertSessionMissing('status');

    Exceptions::assertReported(fn (TransportException $e) => true);
    expect(DB::table('password_reset_tokens')->count())->toBe(0);

    $this->get('/forgot-password')->assertOk()->assertSee(PasswordResetController::NOT_SENT)->assertSee('value="rin@koma.test"', false);

    // An unknown address sends nothing, so it still gets the usual reply.
    $this->from('/forgot-password')
        ->post('/forgot-password', ['email' => 'nobody@koma.test'])
        ->assertSessionHas('status', PasswordResetController::SENT);
});

test('signed-in readers are sent away from the reset pages', function () {
    mailIsSetUp();

    $this->actingAs($this->reader)->get('/forgot-password')->assertRedirect();
    $this->actingAs($this->reader)->get('/reset-password/token?email=rin@koma.test')->assertRedirect();
});

test('when mail is set up, an email change sends a notice to the old address', function () {
    mailIsSetUp();
    Notification::fake();

    $this->actingAs($this->reader)
        ->put('/account/profile', ['name' => 'Rin Reader', 'email' => 'rin.new@koma.test', 'current_password' => 'old-password-123'])
        ->assertRedirect(route('account').'#profile');

    Notification::assertSentOnDemand(EmailAddressChanged::class, function (EmailAddressChanged $notification, array $channels, AnonymousNotifiable $notifiable) {
        $mail = $notification->toMail($notifiable);

        return $notifiable->routes['mail'] === 'rin@koma.test'
            && $channels === ['mail']
            && str_contains($mail->subject, 'Your email address was changed')
            && ! str_contains(implode(' ', $mail->introLines), 'rin.new@koma.test');
    });
    Notification::assertCount(1);
});

test('no old-address notice for a name change or in log mode', function () {
    Notification::fake();

    mailIsSetUp();
    $this->actingAs($this->reader)
        ->put('/account/profile', ['name' => 'Rin Renamed', 'email' => 'rin@koma.test'])
        ->assertRedirect(route('account').'#profile');

    config(['mail.default' => 'log']);
    $this->actingAs($this->reader)
        ->put('/account/profile', ['name' => 'Rin Renamed', 'email' => 'rin.new@koma.test', 'current_password' => 'old-password-123'])
        ->assertRedirect(route('account').'#profile');

    expect($this->reader->fresh()->email)->toBe('rin.new@koma.test');
    Notification::assertNothingSent();
});

test('Settings → Mail says delivery turns on password reset', function () {
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');

    $this->actingAs($admin)
        ->get(route('admin.settings', 'mail'))
        ->assertOk()
        ->assertSee('also turns on password reset', false);
});
