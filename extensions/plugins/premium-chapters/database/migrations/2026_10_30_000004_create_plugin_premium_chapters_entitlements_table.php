<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_premium_chapters_entitlements', function (Blueprint $table) {
            $table->id();
            // Kept when the account or chapter is deleted: they are sales records.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // `chapter` grants one chapter; `subscription` grants every paid chapter.
            $table->string('kind', 16);
            $table->foreignId('chapter_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subscription_id')->nullable()
                ->constrained('plugin_premium_chapters_subscriptions')->nullOnDelete();
            // How it was granted: `purchase`, `subscription`, or `staff`.
            $table->string('source', 16);
            // The Checkout Session, Payment Intent, or Subscription behind it.
            $table->string('stripe_object_id')->nullable();
            $table->timestamp('granted_at');
            $table->timestamp('revoked_at')->nullable();
            // Why it was revoked: `refunded`, `disputed`, `canceled`, or `staff`.
            $table->string('reason', 32)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'chapter_id'], 'plugin_premium_chapters_ent_user_chapter_index');
            $table->index('stripe_object_id', 'plugin_premium_chapters_ent_stripe_object_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_premium_chapters_entitlements');
    }
};
