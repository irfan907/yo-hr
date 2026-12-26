<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pay_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('kind');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('paid_break_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pay_type_id')->constrained();
            $table->unsignedSmallInteger('paid_break_minutes');
            $table->date('starts_on');
            $table->timestamps();
            $table->unique(['pay_type_id', 'starts_on']);
        });

        Schema::create('staff', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('job_role')->nullable();
            $table->date('start_date');
            $table->date('left_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('location_staff', function (Blueprint $table) {
            $table->foreignId('location_id')->constrained();
            $table->foreignId('staff_id')->constrained('staff');
            $table->primary(['location_id', 'staff_id']);
        });

        Schema::create('pay_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff');
            $table->foreignId('pay_type_id')->constrained();
            $table->date('starts_on');
            $table->unsignedInteger('hourly_rate_pence')->nullable();
            $table->unsignedInteger('yearly_salary_pence')->nullable();
            $table->unsignedSmallInteger('contracted_weekly_minutes')->nullable();
            $table->unsignedInteger('overtime_rate_pence')->nullable();
            $table->timestamps();
            $table->unique(['staff_id', 'starts_on']);
        });

        Schema::create('change_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained();
            $table->morphs('subject');
            $table->string('action');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('change_logs');
        Schema::dropIfExists('pay_rates');
        Schema::dropIfExists('location_staff');
        Schema::dropIfExists('staff');
        Schema::dropIfExists('paid_break_rules');
        Schema::dropIfExists('pay_types');
    }
};
