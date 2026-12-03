<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_premium_chapters_webhook_events', function (Blueprint $table) {
            $table->id();
            // Stripe retries and may deliver an event twice; each is handled once.
            $table->string('stripe_event_id');
            $table->string('type');
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();

            $table->unique('stripe_event_id', 'plugin_premium_chapters_events_event_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_premium_chapters_webhook_events');
    }
};
