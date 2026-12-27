<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Until now every admin login was the owner's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_owner')->default(false);
            $table->boolean('can_manage_pay')->default(false);
            // Their own staff record, if they also work shifts.
            $table->foreignId('staff_id')->nullable()->constrained('staff');
            $table->string('invite_token_hash', 64)->nullable()->unique();
            $table->dateTime('invite_expires_at')->nullable();
            $table->dateTime('joined_at')->nullable();
        });
        DB::table('users')->update(['is_owner' => true, 'joined_at' => now()]);

        Schema::create('location_user', function (Blueprint $table) {
            $table->foreignId('location_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->primary(['location_id', 'user_id']);
        });
    }

    public function down(): void
    {
        // Without the columns below, a manager's login would become an owner's.
        if (DB::table('users')->where('is_owner', false)->exists()) {
            throw new RuntimeException('There are manager logins, so this can’t be undone. Restore a backup from before it instead.');
        }

        Schema::dropIfExists('location_user');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['invite_token_hash']);
            $table->dropConstrainedForeignId('staff_id');
            $table->dropColumn(['is_owner', 'can_manage_pay', 'invite_token_hash', 'invite_expires_at', 'joined_at']);
        });
    }
};
