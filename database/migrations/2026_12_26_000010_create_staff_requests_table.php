<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff');
            $table->foreignId('attendance_record_id')->nullable()->constrained();
            $table->string('type');
            $table->date('day');
            // The correct local time, such as 17:30.
            $table->string('time', 5)->nullable();
            $table->string('message', 500)->nullable();
            $table->string('status')->default('waiting')->index();
            $table->string('owner_note', 500)->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            // The time was sent as a request because the location check failed.
            $table->boolean('is_clock_in_provisional')->default(false);
            $table->boolean('is_clock_out_provisional')->default(false);
            $table->timestamp('rejected_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropColumn(['is_clock_in_provisional', 'is_clock_out_provisional', 'rejected_at']);
        });

        Schema::dropIfExists('staff_requests');
    }
};
