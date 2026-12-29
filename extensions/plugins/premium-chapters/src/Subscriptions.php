<?php

namespace KomaEngine\PremiumChapters;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\Subscription;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * Site subscriptions, kept as Stripe reports them. Stripe decides: an
 * `active` or `trialing` subscription unlocks every paid chapter for its
 * reader, and any other status locks them again, the moment the module
 * hears of it. Each change reads the subscription from Stripe rather than
 * trusting an event's copy, so events that arrive late or out of order
 * cannot bring back an old status. Only subscriptions this site started
 * (tagged in their metadata, see {@see SiteTag}) are followed.
 */
final class Subscriptions
{
    public const LIVE_STATUSES = ['active', 'trialing'];

    /** Statuses Stripe never leaves, so reconcile stops reading them. */
    public const FINAL_STATUSES = ['canceled', 'incomplete_expired'];

    private const MISSING = 'premium-chapters:missing-subscription:';

    public function __construct(private readonly Entitlements $entitlements) {}

    /** Whether a Stripe subscription, or an event's copy of one, is this site's or already followed. */
    public static function follows(mixed $object): bool
    {
        if (! is_array($object) || ! is_string($object['id'] ?? null)) {
            return false;
        }

        return SiteTag::owns($object['metadata'] ?? null)
            || Subscription::query()->where('stripe_subscription_id', $object['id'])->exists();
    }

    /**
     * Read one subscription from Stripe now, for {@see sync()}; with its
     * latest invoice when the reader is to pay it. One the account does not
     * have is remembered for a day, so its reader is not asked to pay it.
     *
     * @return array<string, mixed>
     *
     * @throws ApiErrorException
     */
    public static function fetch(StripeClient $stripe, string $id, bool $withInvoice = false): array
    {
        try {
            $subscription = $stripe->subscriptions->retrieve($id, $withInvoice ? ['expand' => ['latest_invoice']] : null)->toArray();
        } catch (ApiErrorException $e) {
            if (StripeConnection::isMissing($e)) {
                Cache::put(self::MISSING.$id, true, now()->addDay());
            }

            throw $e;
        }

        Cache::forget(self::MISSING.$id);

        return $subscription;
    }

    /**
     * Record a subscription as Stripe returned it, and unlock or lock the
     * reader's paid chapters to match. Returns what changed.
     *
     * @param  array<string, mixed>  $object
     * @return list<string>
     */
    public function sync(array $object): array
    {
        $id = $object['id'] ?? null;
        $status = $object['status'] ?? null;
        $customer = is_array($object['customer'] ?? null) ? ($object['customer']['id'] ?? null) : ($object['customer'] ?? null);

        if (($object['object'] ?? null) !== 'subscription'
            || ! is_string($id) || preg_match('/^sub_[A-Za-z0-9_]+$/', $id) !== 1
            || ! is_string($status) || preg_match('/^[a-z_]{1,32}$/', $status) !== 1
            || ! is_string($customer) || $customer === '') {
            return [];
        }

        $changes = DB::transaction(function () use ($object, $id, $status, $customer): array {
            $row = Subscription::query()->where('stripe_subscription_id', $id)->lockForUpdate()->first();
            $changes = [];

            if ($row === null) {
                $userId = $object['metadata']['koma_user_id'] ?? null;
                if (! SiteTag::owns($object['metadata'] ?? null)
                    || ! is_string($userId) || ! ctype_digit($userId)) {
                    return [];
                }

                // Paid by an account deleted meanwhile: kept, as Stripe goes
                // on charging for it until staff cancel it there.
                $exists = User::query()->whereKey((int) $userId)->exists();
                $abandoned = ! $exists && ! in_array($status, self::FINAL_STATUSES, true);
                $row = Subscription::query()->create([
                    'user_id' => $exists ? (int) $userId : null,
                    'stripe_customer_id' => $customer,
                    'stripe_subscription_id' => $id,
                    'status' => $status,
                    'current_period_end' => self::periodEnd($object),
                ]);
                $changes[] = 'Recorded subscription '.$id.' for user #'.$userId.' ('.$status.').'
                    .($abandoned ? ' That account no longer exists: cancel the subscription in Stripe.' : '');
                if ($abandoned) {
                    Log::warning('Premium Chapters: '.$changes[0]);
                }
            } else {
                $before = $row->status;
                $row->forceFill([
                    'stripe_customer_id' => $customer,
                    'status' => $status,
                    'current_period_end' => self::periodEnd($object),
                ])->save();

                if ($before !== $status) {
                    $changes[] = 'Subscription '.$id.' for user #'.($row->user_id ?? 'deleted').': '.$before.' → '.$status.'.';
                }
            }

            return [...$changes, ...$this->applyAccess($row)];
        }, Entitlements::ATTEMPTS);

        $this->entitlements->forget();

        return $changes;
    }

    /** The reader's subscription to show them: a live one first, else the latest. */
    public static function latestFor(User $user): ?Subscription
    {
        return Subscription::query()
            ->where('user_id', $user->getKey())
            ->orderByRaw('case when status in (?, ?) then 0 else 1 end', self::LIVE_STATUSES)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The reader's subscriptions that unlock nothing but have not ended, such
     * as one whose renewal failed, newest first: Stripe still tries to
     * collect them, so the reader pays instead of starting another.
     *
     * @return Collection<int, Subscription>
     */
    public static function unpaidFor(User $user): Collection
    {
        return Subscription::query()
            ->where('user_id', $user->getKey())
            ->whereNotIn('status', [...self::LIVE_STATUSES, ...self::FINAL_STATUSES])
            ->orderByDesc('id')
            ->get();
    }

    /** Whether the Stripe account in use had no such subscription when last asked. */
    public static function isMissing(Subscription $subscription): bool
    {
        return Cache::has(self::MISSING.$subscription->stripe_subscription_id);
    }

    /** The Stripe customer to reuse for the reader's next subscription. */
    public static function customerFor(User $user): ?string
    {
        return Subscription::query()->where('user_id', $user->getKey())->orderByDesc('id')->value('stripe_customer_id');
    }

    /** @return list<string> */
    private function applyAccess(Subscription $row): array
    {
        $active = Entitlement::query()->active()
            ->where('kind', Entitlement::KIND_SUBSCRIPTION)
            ->where('subscription_id', $row->getKey())
            ->get();
        $who = 'user #'.($row->user_id ?? 'deleted');

        if (in_array($row->status, self::LIVE_STATUSES, true)) {
            if ($active->isNotEmpty() || $row->user_id === null) {
                return [];
            }

            Entitlement::query()->create([
                'user_id' => $row->user_id,
                'kind' => Entitlement::KIND_SUBSCRIPTION,
                'subscription_id' => $row->getKey(),
                'source' => 'subscription',
                'stripe_object_id' => $row->stripe_subscription_id,
                'granted_at' => now(),
            ]);

            return ['Unlocked every paid chapter for '.$who.' (subscription '.$row->stripe_subscription_id.').'];
        }

        if ($active->isEmpty()) {
            return [];
        }

        foreach ($active as $entitlement) {
            $entitlement->forceFill(['revoked_at' => now(), 'reason' => $row->status])->save();
        }

        return ['Locked paid chapters again for '.$who.': subscription '.$row->stripe_subscription_id.' is '.$row->status.'.'];
    }

    /**
     * Stripe moved the period end from the subscription to its items in
     * 2025; read either. Dates are stored as the site's own clock time, so
     * Stripe's timestamp is read in the site's timezone.
     *
     * @param  array<string, mixed>  $object
     */
    private static function periodEnd(array $object): ?CarbonImmutable
    {
        $ends = [$object['current_period_end'] ?? null];
        foreach ($object['items']['data'] ?? [] as $item) {
            $ends[] = is_array($item) ? ($item['current_period_end'] ?? null) : null;
        }

        $ends = array_filter($ends, 'is_int');

        return $ends === [] ? null : CarbonImmutable::createFromTimestamp(max($ends), config('app.timezone'));
    }
}
