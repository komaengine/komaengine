<?php

namespace KomaEngine\PremiumChapters\Models;

use Illuminate\Database\Eloquent\Model;

/** A Stripe event the webhook has received, recorded so it is handled once. */
class WebhookEvent extends Model
{
    public $timestamps = false;

    protected $table = 'plugin_premium_chapters_webhook_events';

    protected $fillable = ['stripe_event_id', 'type', 'received_at', 'processed_at'];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
