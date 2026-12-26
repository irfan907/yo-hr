<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rota_weeks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained();
            $table->date('starts_on');
            $table->timestamp('published_at');
            $table->timestamps();

            $table->unique(['location_id', 'starts_on']);
        });

        Schema::table('shifts', function (Blueprint $table) {
            $table->timestamp('published_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn('published_at');
        });

        Schema::dropIfExists('rota_weeks');
    }
};
