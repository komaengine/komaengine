<?php

namespace KomaEngine\PremiumChapters;

use Closure;
use Illuminate\Support\Facades\Log;
use KomaEngine\PremiumChapters\Models\Subscription;
use Stripe\Event;
use Stripe\StripeClient;

/**
 * What each Stripe event changes. {@see prepare()} reads from Stripe first,
 * outside any database transaction, and returns the change to make, so the
 * webhook can record the event and apply its change together.
 */
final class StripeEvents
{
    /** Every event the module acts on; Settings asks staff to send these. */
    public const HANDLED = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'customer.subscription.created',
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'invoice.paid',
        'invoice.payment_failed',
        'charge.refunded',
        'charge.dispute.created',
    ];

    private string $secretKey = '';

    private ?StripeClient $client = null;

    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly Subscriptions $subscriptions,
    ) {}

    /**
     * Null when the event changes nothing. Throws when Stripe must be read
     * and cannot be, so the webhook fails and Stripe sends the event again.
     *
     * @return (Closure(): list<string>)|null
     */
    public function prepare(Event $event, string $secretKey): ?Closure
    {
        $this->secretKey = $secretKey;
        $object = $event->data->object->toArray();

        return match ((string) $event->type) {
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' => $this->checkout($object),
            'customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted' => Subscriptions::follows($object) ? $this->subscription((string) $object['id']) : null,
            'invoice.paid', 'invoice.payment_failed' => $this->invoice($object),
            'charge.refunded' => ($object['refunded'] ?? false) === true ? $this->payment($object['payment_intent'] ?? null, 'refunded') : null,
            'charge.dispute.created' => $this->payment(Reconciler::disputedPayment($this->stripe(), $object), 'disputed'),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $session */
    private function checkout(array $session): ?Closure
    {
        if (($session['mode'] ?? null) === 'subscription') {
            $id = $session['subscription'] ?? null;

            return SiteTag::owns($session['metadata'] ?? null) && is_string($id)
                ? $this->subscription($id)
                : null;
        }

        return function () use ($session): array {
            $entitlement = $this->entitlements->grantFromCheckout($session);
            if ($entitlement?->isUndelivered() && $entitlement->wasRecentlyCreated) {
                Log::warning('Premium Chapters: '.Entitlements::describeGrant($entitlement));
            }

            return $entitlement?->wasRecentlyCreated ? [Entitlements::describeGrant($entitlement)] : [];
        };
    }

    private function subscription(string $id): Closure
    {
        $object = Subscriptions::fetch($this->stripe(), $id);

        return fn (): array => $this->subscriptions->sync($object);
    }

    /** @param  array<string, mixed>  $invoice */
    private function invoice(array $invoice): ?Closure
    {
        // Stripe moved the subscription under `parent` in 2025; read either.
        $details = $invoice['parent']['subscription_details'] ?? [];
        $id = $details['subscription'] ?? $invoice['subscription'] ?? null;

        if (! is_string($id)) {
            return null;
        }

        $ours = SiteTag::owns($details['metadata'] ?? null)
            || Subscription::query()->where('stripe_subscription_id', $id)->exists();

        return $ours ? $this->subscription($id) : null;
    }

    private function payment(mixed $paymentIntent, string $reason): ?Closure
    {
        if (! is_string($paymentIntent)) {
            return null;
        }

        $session = $this->entitlements->checkoutForPayment($this->stripe(), $paymentIntent);

        return fn (): array => array_values(array_filter([$this->entitlements->revokeForPayment($paymentIntent, $reason, $session)]));
    }

    private function stripe(): StripeClient
    {
        if ($this->secretKey === '') {
            throw new MissingSecretKey('handle this event');
        }

        return $this->client ??= StripeConnection::client($this->secretKey);
    }
}
