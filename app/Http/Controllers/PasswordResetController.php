<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;
use Throwable;

/**
 * Forgotten passwords, on the guest layout, only while mail can reach
 * readers ({@see \App\Http\Middleware\EnsurePasswordResetIsAvailable}).
 *
 * The forgot form says the same thing for every address, known or not, and
 * whether or not the broker throttled it, so it cannot be used to find out
 * who has an account. A reset sets a new password and remember-me token, and
 * the reader then signs in again; `AuthenticateSession` signs the account out
 * everywhere else.
 */
class PasswordResetController extends Controller
{
    public const SENT = 'If an account uses that email address, a link to reset its password is on its way. Check your inbox.';

    public const NOT_SENT = 'The email could not be sent. Try again later.';

    public const INVALID = 'This password reset link is invalid or has expired. Ask for a new one.';

    public function request(): View
    {
        return view('auth.forgot-password');
    }

    public function email(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $credentials = ['email' => (string) $request->input('email')];

        try {
            Password::sendResetLink($credentials);
        } catch (Throwable $exception) {
            report($exception);

            // The broker saved a token before the mail failed; drop it so the
            // reader can ask again without waiting out the broker's throttle.
            $user = Password::getUser($credentials);
            if ($user instanceof User) {
                Password::deleteToken($user);
            }

            return back()->withInput()->withErrors(['email' => self::NOT_SENT]);
        }

        return back()->with('status', self::SENT);
    }

    public function edit(Request $request, string $token): View
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => (string) $request->query('email', ''),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
        ]);

        $result = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password): void {
                $user->forceFill(['password' => Hash::make($password)])
                    ->setRememberToken(Str::random(60));
                $user->save();

                event(new PasswordReset($user));
            },
        );

        if ($result !== Password::PASSWORD_RESET) {
            // An unknown address and a bad or expired token read the same.
            return back()->withInput($request->only('email'))->withErrors(['email' => self::INVALID]);
        }

        return redirect()->route('login')->with('status', 'Your password has been reset. Sign in with your new password.');
    }
}
