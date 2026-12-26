<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overtime_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff');
            $table->date('week_starts_on');
            // 0 means the owner decided that none of it counts.
            $table->unsignedInteger('minutes');
            $table->timestamps();

            $table->unique(['staff_id', 'week_starts_on']);
        });

        // Only for months someone started or left partway through.
        Schema::create('part_month_salaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff');
            $table->date('month_starts_on');
            $table->unsignedInteger('amount_pence');
            $table->timestamps();

            $table->unique(['staff_id', 'month_starts_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('part_month_salaries');
        Schema::dropIfExists('overtime_approvals');
    }
};
