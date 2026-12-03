<?php

namespace App\Notifications;

use App\Support\Koma;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to a reader's previous address when their account's email changes, so
 * someone who took over a session cannot quietly move the account.
 */
class EmailAddressChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $accountName) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('['.Koma::siteTitle().'] Your email address was changed')
            ->greeting('Hello '.$this->accountName.',')
            ->line('The email address for your account on '.Koma::siteTitle().' was just changed, so mail for the account no longer comes here.')
            ->line('If you made this change, there is nothing more to do.')
            ->line('If you did not, contact the site right away.')
            ->action('Visit '.Koma::siteTitle(), rtrim((string) config('app.url'), '/').'/');
    }
}
