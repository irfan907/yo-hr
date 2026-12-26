<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff');
            $table->foreignId('location_id')->constrained();
            // The local day the shift starts. All its hours belong to this day.
            $table->date('day')->index();
            // Saved in UTC.
            $table->dateTime('starts_at')->index();
            $table->dateTime('ends_at');
            $table->unsignedSmallInteger('planned_break_minutes')->default(0);
            $table->string('note', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('off_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff');
            $table->date('day');
            $table->timestamps();
            $table->unique(['staff_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('off_days');
        Schema::dropIfExists('shifts');
    }
};
