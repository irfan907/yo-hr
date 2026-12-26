<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('brand_name');
            $table->string('logo_path')->nullable();
            $table->string('brand_colour', 7);
            $table->unsignedSmallInteger('late_after_minutes');
            $table->unsignedSmallInteger('earliest_clock_in_minutes');
            $table->unsignedSmallInteger('missed_clock_out_minutes');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_settings');
    }
};
