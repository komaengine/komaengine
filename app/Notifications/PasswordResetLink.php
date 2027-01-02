<?php

namespace App\Notifications;

use App\Support\Koma;
use App\Support\MailText;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The link a reader asked for on the forgot-password page. It is sent at
 * once, not queued, so the page can say when delivery failed.
 *
 * The link is built from `APP_URL`, never from the request's host, so a
 * forged `Host` header cannot send a reader's reset token to another site.
 */
class PasswordResetLink extends ResetPassword
{
    public function toMail($notifiable): MailMessage
    {
        $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

        return (new MailMessage)
            ->subject('['.Koma::siteTitle().'] Reset your password')
            ->line('Someone asked to reset the password for your account on '.Koma::siteTitle().'.')
            ->action('Choose a new password', $this->resetUrl($notifiable))
            ->line("The link works once, for {$minutes} minutes.")
            ->line('If you did not ask for this, ignore this email: your password stays as it is.');
    }

    protected function resetUrl($notifiable): string
    {
        return MailText::url('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);
    }
}
