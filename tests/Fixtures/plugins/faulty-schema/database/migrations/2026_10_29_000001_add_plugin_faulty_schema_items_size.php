<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        throw new RuntimeException('The faulty-schema fixture migration failed on purpose.');
    }

    public function down(): void
    {
        //
    }
};
