<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            // How each time was recorded. Empty on records from before this was kept.
            $table->string('clocked_in_with')->nullable();
            $table->string('clocked_out_with')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropColumn(['clocked_in_with', 'clocked_out_with']);
        });
    }
};
