<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chapter_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chapter_id')->constrained('chapters')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Kept as it was, so the entry still names a deleted user.
            $table->string('user_name')->nullable();
            $table->string('action', 40);
            $table->text('note')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['chapter_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chapter_history');
    }
};
