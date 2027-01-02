<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chapters', function (Blueprint $table) {
            // Null for every chapter uploaded before this column existed.
            // No foreign key: SQLite adds one by dropping and rebuilding the
            // table, and every page row cascades from its chapter. The User
            // model clears the column instead.
            $table->unsignedBigInteger('uploaded_by')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('chapters', function (Blueprint $table) {
            $table->dropIndex(['uploaded_by']);
            $table->dropColumn('uploaded_by');
        });
    }
};
