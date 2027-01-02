<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chapters', function (Blueprint $table) {
            // Beside `status`, not in it: a chapter in review is still a draft
            // to archives and to any code that knows nothing about reviews.
            $table->string('review_state', 20)->nullable();
            $table->timestamp('review_submitted_at')->nullable();
            $table->timestamp('review_publish_at')->nullable();

            $table->index(['review_state', 'review_submitted_at']);
        });
    }

    public function down(): void
    {
        Schema::table('chapters', function (Blueprint $table) {
            $table->dropIndex(['review_state', 'review_submitted_at']);
        });

        Schema::table('chapters', function (Blueprint $table) {
            $table->dropColumn(['review_state', 'review_submitted_at', 'review_publish_at']);
        });
    }
};
