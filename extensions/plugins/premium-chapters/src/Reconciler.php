<?php

namespace KomaEngine\PremiumChapters;

use Closure;
use KomaEngine\PremiumChapters\Models\Subscription;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * Re-reads recent Stripe activity and repairs unlocks, for events the
 * webhook missed (an outage, a wrong signing secret, a retry Stripe gave up
 * on). Safe to run again and again: each step only changes what differs
 * from Stripe. Refunds and disputes go first, so a payment that was both
 * missed and refunded is recorded as refunded and never unlocks.
 */
final class Reconciler
{
    /** Disputes that end with the money kept, so they lock nothing. */
    private const DISPUTES_KEPT = ['won', 'warning_closed'];

    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly Subscriptions $subscriptions,
    ) {}

    /**
     * Each change is passed to `$report` as it is made, so a run that stops
     * at a Stripe error still reports what it saved. A subscription this
     * Stripe account does not have, such as one made with test keys before
     * the site went live, says nothing about the others: it is left as it is
     * and returned. It is not locked, because wrong keys entered for a moment
     * would otherwise lock every subscriber.
     *
     * @param  Closure(string): void  $report
     * @return list<string> the subscriptions skipped
     */
    public function run(StripeClient $stripe, int $days, Closure $report): array
    {
        $since = ['gte' => now()->subDays($days)->getTimestamp()];

        foreach ($stripe->refunds->all(['created' => $since, 'limit' => 100, 'expand' => ['data.charge']])->autoPagingIterator() as $refund) {
            $refund = $refund->toArray();
            $charge = $refund['charge'] ?? null;
            // A partial refund leaves the purchase in place, as the webhook does.
            if (($refund['status'] ?? null) === 'succeeded' && is_array($charge) && ($charge['refunded'] ?? false) === true) {
                $this->revoke($stripe, $refund['payment_intent'] ?? $charge['payment_intent'] ?? null, 'refunded', $report);
            }
        }

        foreach ($stripe->disputes->all(['created' => $since, 'limit' => 100])->autoPagingIterator() as $dispute) {
            $dispute = $dispute->toArray();
            if (! in_array($dispute['status'] ?? null, self::DISPUTES_KEPT, true)) {
                $this->revoke($stripe, self::disputedPayment($stripe, $dispute), 'disputed', $report);
            }
        }

        $subscriptionIds = [];
        foreach ($stripe->checkout->sessions->all(['created' => $since, 'status' => 'complete', 'limit' => 100])->autoPagingIterator() as $session) {
            $session = $session->toArray();
            // The account may serve other sites too; their sales are not ours to change.
            if (! SiteTag::owns($session['metadata'] ?? null)) {
                continue;
            }

            if (($session['mode'] ?? null) === 'subscription' && is_string($session['subscription'] ?? null)) {
                $subscriptionIds[$session['subscription']] = true;

                continue;
            }

            $entitlement = $this->entitlements->grantFromCheckout($session);
            if ($entitlement?->wasRecentlyCreated) {
                $report(Entitlements::describeGrant($entitlement));
            }
        }

        // Every subscription that could still change, not only recent ones:
        // a cancellation missed last month still has to lock.
        Subscription::query()->whereNotIn('status', Subscriptions::FINAL_STATUSES)
            ->pluck('stripe_subscription_id')
            ->each(function (string $id) use (&$subscriptionIds): void {
                $subscriptionIds[$id] = true;
            });

        $unknown = [];
        foreach (array_keys($subscriptionIds) as $id) {
            try {
                $subscription = Subscriptions::fetch($stripe, (string) $id);
            } catch (ApiErrorException $e) {
                if (! StripeConnection::isMissing($e)) {
                    throw $e;
                }
                $unknown[] = (string) $id;

                continue;
            }

            foreach ($this->subscriptions->sync($subscription) as $change) {
                $report($change);
            }
        }

        return $unknown;
    }

    /**
     * The payment a dispute names, read from its charge when the dispute
     * does not name it itself.
     *
     * @param  array<string, mixed>  $dispute
     */
    public static function disputedPayment(StripeClient $stripe, array $dispute): ?string
    {
        $paymentIntent = $dispute['payment_intent'] ?? null;
        if (! is_string($paymentIntent) && is_string($dispute['charge'] ?? null)) {
            $paymentIntent = $stripe->charges->retrieve($dispute['charge'])->toArray()['payment_intent'] ?? null;
        }

        return is_string($paymentIntent) ? $paymentIntent : null;
    }

    /** @param  Closure(string): void  $report */
    private function revoke(StripeClient $stripe, mixed $paymentIntent, string $reason, Closure $report): void
    {
        if (! is_string($paymentIntent)) {
            return;
        }

        $change = $this->entitlements->revokeForPayment($paymentIntent, $reason, $this->entitlements->checkoutForPayment($stripe, $paymentIntent));
        if ($change !== null) {
            $report($change);
        }
    }
}
