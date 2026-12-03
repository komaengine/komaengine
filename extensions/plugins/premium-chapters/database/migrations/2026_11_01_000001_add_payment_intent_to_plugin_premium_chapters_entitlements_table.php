<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plugin_premium_chapters_entitlements', function (Blueprint $table) {
            // The payment behind a chapter unlock: refunds and disputes name it.
            $table->string('stripe_payment_intent_id')->nullable()->after('stripe_object_id');

            $table->index('stripe_payment_intent_id', 'plugin_premium_chapters_ent_payment_intent_index');
        });
    }

    public function down(): void
    {
        Schema::table('plugin_premium_chapters_entitlements', function (Blueprint $table) {
            $table->dropIndex('plugin_premium_chapters_ent_payment_intent_index');
            $table->dropColumn('stripe_payment_intent_id');
        });
    }
};
