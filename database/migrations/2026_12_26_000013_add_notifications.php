<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // On the login, so signing out or ending access also stops that phone's notifications.
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('push_token')->nullable()->index();
        });
        Schema::table('shifts', function (Blueprint $table) {
            $table->dateTime('start_reminded_at')->nullable();
        });
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dateTime('clock_out_reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(['push_token']);
            $table->dropColumn('push_token');
        });
        Schema::table('shifts', fn (Blueprint $table) => $table->dropColumn('start_reminded_at'));
        Schema::table('attendance_records', fn (Blueprint $table) => $table->dropColumn('clock_out_reminded_at'));
    }
};
