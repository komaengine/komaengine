<?php

namespace App\Engine\Notifications;

/**
 * Whether mail this site sends can reach a reader's inbox: Settings → Mail
 * (or the environment) sends through SMTP or sendmail, and a From address is
 * set. In log mode mail only reaches storage/logs, so anything that asks a
 * reader to check their inbox, such as password reset, stays off.
 */
class MailDelivery
{
    /** Laravel's placeholder From address, which no mail host accepts as a sender. */
    public const PLACEHOLDER_FROM = 'hello@example.com';

    public function reachesInboxes(): bool
    {
        $from = trim((string) config('mail.from.address'));

        return in_array(config('mail.default'), ['smtp', 'sendmail'], true)
            && filter_var($from, FILTER_VALIDATE_EMAIL) !== false
            && strcasecmp($from, self::PLACEHOLDER_FROM) !== 0;
    }
}
