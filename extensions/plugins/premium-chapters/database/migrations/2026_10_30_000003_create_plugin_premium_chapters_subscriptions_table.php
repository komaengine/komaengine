<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_premium_chapters_subscriptions', function (Blueprint $table) {
            $table->id();
            // Kept when the account is deleted: the record matches Stripe's.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stripe_customer_id');
            $table->string('stripe_subscription_id');
            $table->string('status', 32);
            $table->timestamp('current_period_end')->nullable();
            $table->timestamps();

            // Explicit names: generated ones pass MySQL's 64-character limit.
            $table->unique('stripe_subscription_id', 'plugin_premium_chapters_subs_subscription_unique');
            $table->index('stripe_customer_id', 'plugin_premium_chapters_subs_customer_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_premium_chapters_subscriptions');
    }
};
