<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff');
            $table->foreignId('location_id')->constrained();
            // Empty when the person clocked in without a shift.
            $table->foreignId('shift_id')->nullable()->unique()->constrained();
            $table->date('day')->index();
            // True while the person can clock out, otherwise null, so the unique index allows one open record each.
            $table->boolean('is_open')->nullable();
            $table->timestamp('clocked_in_at');
            $table->timestamp('clocked_out_at')->nullable();
            $table->unsignedInteger('clock_in_distance_metres')->nullable();
            $table->unsignedInteger('clock_out_distance_metres')->nullable();
            $table->timestamps();

            $table->unique(['staff_id', 'is_open']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_records');
    }
};
