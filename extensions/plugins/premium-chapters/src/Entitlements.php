<?php

namespace KomaEngine\PremiumChapters;

use App\Models\Chapter;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use KomaEngine\PremiumChapters\Models\Entitlement;
use Stripe\StripeClient;

/**
 * Who has unlocked which chapter, and the ways that changes: a paid Checkout
 * Session this site created (see {@see SiteTag}) unlocks its chapter, read
 * from Stripe on the buyer's return, from a signed webhook, or by reconcile;
 * a refund or dispute of that payment locks it again. A live subscription (see
 * {@see Subscriptions}) unlocks every paid chapter. Lookups are kept for the
 * request, as page images ask once each.
 */
final class Entitlements
{
    /** Tries of a transaction that loses to another one on MySQL (a deadlock). */
    public const ATTEMPTS = 3;

    /** @var array<string, bool> */
    private array $owned = [];

    /** @var array<int, bool> */
    private array $subscribers = [];

    public function has(User $user, Chapter $chapter): bool
    {
        return $this->subscribes($user) || ($this->owned[$user->getKey().':'.$chapter->getKey()] ??= Entitlement::query()
            ->active()
            ->where('kind', Entitlement::KIND_CHAPTER)
            ->where('user_id', $user->getKey())
            ->where('chapter_id', $chapter->getKey())
            ->exists());
    }

    /** Whether a live subscription unlocks every paid chapter for the reader. */
    public function subscribes(User $user): bool
    {
        return $this->subscribers[$user->getKey()] ??= Entitlement::query()
            ->active()
            ->where('kind', Entitlement::KIND_SUBSCRIPTION)
            ->where('user_id', $user->getKey())
            ->exists();
    }

    /**
     * @param  list<int>  $chapterIds
     * @return list<int>
     */
    public function ownedChapterIds(User $user, array $chapterIds): array
    {
        if ($chapterIds === []) {
            return [];
        }

        if ($this->subscribes($user)) {
            return array_values(array_unique(array_map('intval', $chapterIds)));
        }

        return Entitlement::query()
            ->active()
            ->where('kind', Entitlement::KIND_CHAPTER)
            ->where('user_id', $user->getKey())
            ->whereIn('chapter_id', $chapterIds)
            ->pluck('chapter_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()->values()->all();
    }

    /**
     * Unlock the chapter a Checkout Session paid for. Anything short of a
     * complete, paid, one-time session that this site created, naming one
     * account and chapter (and, when given, the expected ones), grants
     * nothing. A session grants once: the same session again returns its
     * entitlement, even a revoked one. A second payment for the same chapter
     * is an entitlement of its own, so refunding either leaves the other. A
     * payment whose chapter or account was deleted meanwhile is recorded as
     * undelivered: it unlocks nothing, and Sales asks staff to refund it.
     *
     * @param  array<string, mixed>  $session  the Checkout Session as Stripe returns it
     */
    public function grantFromCheckout(array $session, ?User $expectedUser = null, ?Chapter $expectedChapter = null): ?Entitlement
    {
        return $this->recordCheckout($session, $expectedUser, $expectedChapter, null);
    }

    /**
     * The Checkout Session behind a payment, when no unlock records that
     * payment yet: a refund or dispute can arrive before the purchase was
     * recorded. Null when an unlock already names the payment, or when the
     * payment did not come from a Checkout Session (a subscription invoice,
     * or a sale outside this module).
     *
     * @return array<string, mixed>|null
     */
    public function checkoutForPayment(StripeClient $stripe, string $paymentIntent): ?array
    {
        if (! self::isPaymentIntentId($paymentIntent) || Entitlement::query()->where('stripe_payment_intent_id', $paymentIntent)->exists()) {
            return null;
        }

        $session = $stripe->checkout->sessions->all(['payment_intent' => $paymentIntent, 'limit' => 1])->data[0] ?? null;

        return $session?->toArray();
    }

    /**
     * Lock again the chapter a refunded or disputed payment unlocked, keeping
     * the row with the reason. When no unlock records the payment yet, pass
     * the session from {@see checkoutForPayment()}: it is recorded as
     * revoked, so it can never be granted later. Only the unlock that this
     * payment made is touched; another purchase of the same chapter stays.
     * Returns what changed, or null when nothing did.
     *
     * @param  array<string, mixed>|null  $session
     */
    public function revokeForPayment(string $paymentIntent, string $reason, ?array $session = null): ?string
    {
        if (! self::isPaymentIntentId($paymentIntent)) {
            return null;
        }

        // Locked, so MySQL reads the latest rows: a plain read would hide a
        // purchase recorded at this moment from recordCheckout() below.
        $entitlements = Entitlement::query()
            ->where('kind', Entitlement::KIND_CHAPTER)
            ->where('stripe_payment_intent_id', $paymentIntent)
            ->lockForUpdate()
            ->get();

        if ($entitlements->isEmpty()) {
            $recorded = $session !== null && ($session['payment_intent'] ?? null) === $paymentIntent
                ? $this->recordCheckout($session, null, null, $reason)
                : null;

            if ($recorded === null) {
                return null;
            }

            if ($recorded->wasRecentlyCreated) {
                return 'Recorded the '.$reason.' purchase of '.self::describe($recorded).' (payment '.$paymentIntent.'), so it never unlocks.';
            }

            $entitlements->push($recorded);
        }

        // Version 1.0.0 could record one payment twice; every row of it goes.
        $active = $entitlements->whereNull('revoked_at');
        if ($active->isEmpty()) {
            return null;
        }

        $active->each(fn (Entitlement $entitlement) => $entitlement->forceFill(['revoked_at' => now(), 'reason' => $reason])->save());
        $this->forget();

        return 'Locked '.self::describe($active->first()).' again: payment '.$paymentIntent.' was '.$reason.'.';
    }

    /** Forget this request's lookups after a change. */
    public function forget(): void
    {
        $this->owned = [];
        $this->subscribers = [];
    }

    /** What a new purchase did, for reports and logs. */
    public static function describeGrant(Entitlement $entitlement): string
    {
        return $entitlement->isUndelivered()
            ? 'Recorded a payment for '.self::describe($entitlement).' that unlocks nothing (Checkout '.$entitlement->stripe_object_id.'). Refund payment '.($entitlement->stripe_payment_intent_id ?? 'of that Checkout').' in Stripe.'
            : 'Unlocked '.self::describe($entitlement).' from Checkout '.$entitlement->stripe_object_id.'.';
    }

    /** "Ink Harbor · Chapter 3 for user #12", for reports and logs. */
    public static function describe(Entitlement $entitlement): string
    {
        $chapter = $entitlement->chapter;
        $what = $chapter?->series ? $chapter->series->title.' · Chapter '.$chapter->displayNumber() : 'a deleted chapter';

        return $what.' for user #'.($entitlement->user_id ?? 'deleted');
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function recordCheckout(array $session, ?User $expectedUser, ?Chapter $expectedChapter, ?string $revokedReason): ?Entitlement
    {
        $metadata = is_array($session['metadata'] ?? null) ? $session['metadata'] : [];
        $sessionId = $session['id'] ?? null;
        $userId = $session['client_reference_id'] ?? null;
        $chapterId = $metadata['koma_chapter_id'] ?? null;
        $paymentIntent = is_string($session['payment_intent'] ?? null) && self::isPaymentIntentId($session['payment_intent'])
            ? $session['payment_intent']
            : null;

        if (($session['object'] ?? null) !== 'checkout.session'
            || ($session['mode'] ?? null) !== 'payment'
            || ($session['status'] ?? null) !== 'complete'
            || ($session['payment_status'] ?? null) !== 'paid'
            || ! SiteTag::owns($metadata)
            || ! is_string($sessionId) || preg_match('/^cs_[A-Za-z0-9_]+$/', $sessionId) !== 1
            || ! is_string($userId) || ! ctype_digit($userId) || ($metadata['koma_user_id'] ?? null) !== $userId
            || ! is_string($chapterId) || ! ctype_digit($chapterId)
            || ($expectedUser !== null && (string) $expectedUser->getKey() !== $userId)
            || ($expectedChapter !== null && (string) $expectedChapter->getKey() !== $chapterId)) {
            return null;
        }

        $entitlement = DB::transaction(function () use ($sessionId, $paymentIntent, $userId, $chapterId, $revokedReason): Entitlement {
            // One grant at a time per reader, so the return page and the
            // webhook cannot both add a row for the same session. The lock
            // comes before any other read: on MySQL the first plain read fixes
            // what the rest of the transaction sees.
            $user = User::query()->whereKey((int) $userId)->lockForUpdate()->first();
            $chapter = Chapter::query()->find((int) $chapterId);
            $delivered = $user !== null && $chapter !== null;

            $existing = Entitlement::query()->where('stripe_object_id', $sessionId)->first();
            if ($existing !== null) {
                if ($existing->stripe_payment_intent_id === null && $paymentIntent !== null) {
                    $existing->forceFill(['stripe_payment_intent_id' => $paymentIntent])->save();
                }

                return $existing;
            }

            return Entitlement::query()->create([
                'user_id' => $user?->getKey(),
                'kind' => Entitlement::KIND_CHAPTER,
                'chapter_id' => $chapter?->getKey(),
                'source' => 'purchase',
                'stripe_object_id' => $sessionId,
                'stripe_payment_intent_id' => $paymentIntent,
                'granted_at' => now(),
                'revoked_at' => $revokedReason !== null ? now() : null,
                'reason' => $revokedReason ?? ($delivered ? null : Entitlement::UNDELIVERED),
            ]);
        }, self::ATTEMPTS);

        $this->forget();

        return $entitlement;
    }

    private static function isPaymentIntentId(string $id): bool
    {
        return preg_match('/^pi_[A-Za-z0-9_]+$/', $id) === 1;
    }
}
