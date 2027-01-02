<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How often a banner was seen and clicked on a day in the site's time
        // zone. Nothing about who did.
        Schema::create('plugin_koma_ads_totals', function (Blueprint $table) {
            $table->foreignId('ad_id')->constrained('plugin_koma_ads_ads')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('clicks')->default(0);
            $table->primary(['ad_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_koma_ads_totals');
    }
};
