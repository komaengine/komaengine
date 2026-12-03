<?php

namespace App\Http\Middleware;

use App\Engine\Notifications\MailDelivery;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Password reset answers 404 unless mail can reach the reader, so no one is
 * told to check an inbox for a link that went to the log.
 */
class EnsurePasswordResetIsAvailable
{
    public function __construct(private readonly MailDelivery $mail) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->mail->reachesInboxes(), 404);

        return $next($request);
    }
}
