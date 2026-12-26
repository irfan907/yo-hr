<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kiosks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained();
            $table->string('token_hash', 64)->unique();
            $table->timestamps();
        });
        Schema::table('staff', function (Blueprint $table) {
            // Null means this person can't use a kiosk.
            $table->string('kiosk_pin_hash', 64)->nullable()->unique();
        });
        Schema::create('attendance_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_record_id')->constrained();
            $table->string('action');
            $table->string('path');
            $table->dateTime('taken_at');
            $table->timestamps();
        });
        Schema::create('finalised_payrolls', function (Blueprint $table) {
            $table->id();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->dateTime('finalised_at');
            $table->timestamps();
            $table->unique(['starts_on', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finalised_payrolls');
        Schema::dropIfExists('attendance_photos');
        Schema::table('staff', function (Blueprint $table) {
            $table->dropUnique(['kiosk_pin_hash']);
            $table->dropColumn('kiosk_pin_hash');
        });
        Schema::dropIfExists('kiosks');
    }
};
