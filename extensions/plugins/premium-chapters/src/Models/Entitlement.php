<?php

namespace KomaEngine\PremiumChapters\Models;

use App\Models\Chapter;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reader's right to a chapter or, through a subscription, to every paid
 * chapter. Revoking sets `revoked_at` and a reason (`refunded`, `disputed`,
 * or the Stripe status that ended a subscription, such as `canceled` or
 * `past_due`); rows are never deleted. A payment that arrived after its
 * chapter or account was deleted unlocks nothing: its reason is
 * `undelivered` until it is refunded.
 */
class Entitlement extends Model
{
    public const KIND_CHAPTER = 'chapter';

    public const KIND_SUBSCRIPTION = 'subscription';

    public const UNDELIVERED = 'undelivered';

    protected $table = 'plugin_premium_chapters_entitlements';

    protected $fillable = [
        'user_id', 'kind', 'chapter_id', 'subscription_id', 'source',
        'stripe_object_id', 'stripe_payment_intent_id', 'granted_at', 'revoked_at', 'reason',
    ];

    protected function casts(): array
    {
        return [
            'granted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** Paid for, but the chapter or account was gone before the payment arrived. */
    public function isUndelivered(): bool
    {
        return $this->revoked_at === null && $this->reason === self::UNDELIVERED;
    }

    /** What the reader's own lists of purchases say about it. */
    public function readerStatus(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'Refunded or revoked',
            $this->isUndelivered() => 'Paid '.$this->granted_at->format('j M Y').', but the chapter had been removed. Contact this site for a refund.',
            default => 'Unlocked '.$this->granted_at->format('j M Y'),
        };
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }
}
