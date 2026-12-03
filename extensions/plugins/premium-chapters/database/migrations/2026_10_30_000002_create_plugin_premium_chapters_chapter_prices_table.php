<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_premium_chapters_chapter_prices', function (Blueprint $table) {
            $table->foreignId('chapter_id')->primary()->constrained()->cascadeOnDelete();
            // Minor units of `currency`: null uses the series price, 0 is free.
            $table->unsignedInteger('price')->nullable();
            $table->char('currency', 3)->nullable();
            // Null uses the series' early-access days.
            $table->timestamp('free_from')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_premium_chapters_chapter_prices');
    }
};
