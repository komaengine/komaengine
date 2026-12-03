<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_premium_chapters_series_defaults', function (Blueprint $table) {
            $table->foreignId('series_id')->primary()->constrained('series')->cascadeOnDelete();
            // Minor units of `currency`; null leaves the series' chapters free.
            $table->unsignedInteger('price')->nullable();
            $table->char('currency', 3)->nullable();
            // A paid chapter becomes free this many days after it is published;
            // null keeps it paid.
            $table->unsignedSmallInteger('early_access_days')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_premium_chapters_series_defaults');
    }
};
