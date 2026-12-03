<?php

namespace App\Http\Controllers;

use App\Community\AccountComments;
use App\Engine\Account\AccountSections;
use App\Engine\Notifications\MailDelivery;
use App\Http\Requests\Account\UpdatePasswordRequest;
use App\Http\Requests\Account\UpdateProfileRequest;
use App\Notifications\EmailAddressChanged;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * The signed-in reader's account page, rendered in the theme layout. Theme
 * layouts do not load Livewire, so the page posts plain forms and shows its
 * own messages.
 */
class AccountController extends Controller
{
    public function show(Request $request, AccountSections $sections)
    {
        return view('theme::account', [
            'user' => $request->user(),
            'sections' => $sections->render($request->user()),
            'saved' => session('account_saved'),
        ]);
    }

    public function comments(Request $request, AccountComments $comments)
    {
        return view('theme::account-comments', [
            'user' => $request->user(),
            'comments' => $comments->paginate($request->user()),
        ]);
    }

    /**
     * When mail can reach readers, a new email address also sends a notice to
     * the old one, queued so a slow mail host never holds up the page.
     */
    public function updateProfile(UpdateProfileRequest $request, MailDelivery $mail): RedirectResponse
    {
        $user = $request->user();
        $oldEmail = (string) $user->email;

        $user->forceFill($request->safe()->only(['name', 'email']))->save();

        if ($user->wasChanged('email') && $mail->reachesInboxes()) {
            try {
                Notification::route('mail', $oldEmail)->notify(new EmailAddressChanged($user->name));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return redirect()->to(route('account').'#profile')->with('account_saved', 'profile');
    }

    /**
     * A new password also gets a new remember-me token and session ID.
     * `AuthenticateSession` in the web group then signs out every other
     * device on its next request, while this one keeps the new hash.
     */
    public function updatePassword(UpdatePasswordRequest $request): RedirectResponse
    {
        $user = $request->user();
        $user->forceFill(['password' => Hash::make($request->validated('password'))])
            ->setRememberToken(Str::random(60));
        $user->save();

        $request->session()->regenerate();

        return redirect()->to(route('account').'#password')->with('account_saved', 'password');
    }
}
