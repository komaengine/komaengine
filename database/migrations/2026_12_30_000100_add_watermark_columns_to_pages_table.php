<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            // Set only while a page carries a watermark: the original file and
            // its size, and which mark `image_path` was drawn with.
            $table->string('clean_path')->nullable();
            $table->unsignedBigInteger('clean_size')->nullable();
            $table->string('mark', 32)->nullable();
        });
    }

    public function down(): void
    {
        // Without these columns nothing would know where the originals are.
        DB::table('pages')->whereNotNull('clean_path')->update([
            'image_path' => DB::raw('clean_path'),
            'file_size' => DB::raw('clean_size'),
        ]);

        Schema::table('pages', function (Blueprint $table) {
            $table->dropColumn(['clean_path', 'clean_size', 'mark']);
        });
    }
};
