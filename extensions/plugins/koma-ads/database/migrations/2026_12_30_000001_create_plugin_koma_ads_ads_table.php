<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_koma_ads_ads', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            // An ad is an ad network's code, or a banner: an image, its link, and its text.
            $table->mediumText('code')->nullable();
            $table->string('image')->nullable();
            $table->unsignedInteger('image_width')->nullable();
            $table->unsignedInteger('image_height')->nullable();
            $table->text('link')->nullable();
            $table->string('alt', 200)->nullable();
            $table->boolean('enabled')->default(true);
            // The names of the spots it may fill.
            $table->json('spots');
            // For the spots between pages: after this page, then after every so many.
            $table->unsignedInteger('after_page')->nullable();
            $table->unsignedInteger('every_pages')->nullable();
            $table->boolean('on_mature')->default(false);
            // Pixels kept free while the ad loads.
            $table->unsignedInteger('height')->nullable();
            // First and last day, in the site's time zone.
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_koma_ads_ads');
    }
};
