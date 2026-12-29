<?php

namespace KomaEngine\PremiumChapters\Http;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use KomaEngine\PremiumChapters\Entitlements;
use KomaEngine\PremiumChapters\MissingSecretKey;
use KomaEngine\PremiumChapters\Models\WebhookEvent;
use KomaEngine\PremiumChapters\StripeConnection;
use KomaEngine\PremiumChapters\StripeCredentials;
use KomaEngine\PremiumChapters\StripeEvents;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\Webhook;

/**
 * POST /webhooks/premium-chapters/stripe. Stripe signs each event with the
 * endpoint's signing secret; an unsigned, wrongly signed, or stale request
 * gets 400 and changes nothing. Whatever the event needs from Stripe is read
 * first; then the event is recorded and acted on in one transaction, so a
 * duplicate delivery is acknowledged and ignored, and a failure leaves no
 * record and is retried by Stripe. See {@see StripeEvents} for what each
 * event changes.
 */
final class WebhookController
{
    public function __invoke(Request $request, StripeEvents $events): JsonResponse
    {
        $credentials = StripeCredentials::forSite();
        $secret = $credentials->get(StripeCredentials::WEBHOOK_SECRET);
        if ($secret === '') {
            return response()->json(['message' => 'Webhook signing secret is not set.'], 400);
        }

        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        } catch (SignatureVerificationException|UnexpectedValueException) {
            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        $id = (string) $event->id;
        if ($id === '' || WebhookEvent::query()->where('stripe_event_id', $id)->exists()) {
            return response()->json(['received' => true, 'duplicate' => $id !== '']);
        }

        try {
            $change = $events->prepare($event, $credentials->get(StripeCredentials::SECRET_KEY));
        } catch (ApiErrorException $e) {
            StripeConnection::report('read Stripe for a '.$event->type.' event', $e);

            return response()->json(['message' => 'Stripe could not be read; send the event again.'], 500);
        } catch (MissingSecretKey $e) {
            report($e);

            return response()->json(['message' => 'The Stripe secret key is not set.'], 500);
        }

        try {
            DB::transaction(function () use ($event, $id, $change): void {
                $record = WebhookEvent::query()->create([
                    'stripe_event_id' => $id,
                    'type' => (string) $event->type,
                    'received_at' => now(),
                ]);

                if ($change !== null) {
                    $change();
                }

                $record->forceFill(['processed_at' => now()])->save();
            }, Entitlements::ATTEMPTS);
        } catch (UniqueConstraintViolationException $e) {
            // Delivered twice at once; the other delivery handled it. Anything
            // else unique fails the request, so Stripe sends the event again.
            if (! WebhookEvent::query()->where('stripe_event_id', $id)->exists()) {
                throw $e;
            }

            return response()->json(['received' => true, 'duplicate' => true]);
        }

        return response()->json(['received' => true]);
    }
}
