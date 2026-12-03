<?php

namespace KomaEngine\PremiumChapters\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A reader's site-wide subscription, as Stripe last reported it. */
class Subscription extends Model
{
    protected $table = 'plugin_premium_chapters_subscriptions';

    protected $fillable = ['user_id', 'stripe_customer_id', 'stripe_subscription_id', 'status', 'current_period_end'];

    protected function casts(): array
    {
        return [
            'current_period_end' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
