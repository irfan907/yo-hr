<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A kiosk was a browser with a cookie. Now it is a tablet signed in to the staff app, so old ones must be set up again.
     */
    public function up(): void
    {
        Schema::drop('kiosks');
        Schema::create('kiosks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained();
            // The tablet's sign-in. When it ends, so does the kiosk.
            $table->foreignId('personal_access_token_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });
        Schema::table('staff', function (Blueprint $table) {
            $table->boolean('can_use_kiosk_mode')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->dropColumn('can_use_kiosk_mode');
        });
        Schema::drop('kiosks');
        Schema::create('kiosks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained();
            $table->string('token_hash', 64)->unique();
            $table->timestamps();
        });
    }
};
