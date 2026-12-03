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
 * `past_due`); rows are never deleted.
 */
class Entitlement extends Model
{
    public const KIND_CHAPTER = 'chapter';

    public const KIND_SUBSCRIPTION = 'subscription';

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

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }
}
