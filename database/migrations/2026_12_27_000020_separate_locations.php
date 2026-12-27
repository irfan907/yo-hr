<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each location gets its own clock-in rules, Off days and requests.
 */
return new class extends Migration
{
    private const RULES = ['late_after_minutes', 'earliest_clock_in_minutes', 'missed_clock_out_minutes', 'auto_approves_records', 'takes_kiosk_photos'];

    public function up(): void
    {
        Schema::table('locations', $this->addRules(...));

        // Every location starts with the rules the whole business had.
        if ($settings = DB::table('business_settings')->first(self::RULES)) {
            DB::table('locations')->update((array) $settings);
        }

        Schema::table('business_settings', fn (Blueprint $table) => $table->dropColumn(self::RULES));

        $this->separateOffDays();
        $this->separateRequests();
    }

    public function down(): void
    {
        Schema::table('business_settings', $this->addRules(...));

        if ($rules = DB::table('locations')->orderBy('id')->first(self::RULES)) {
            DB::table('business_settings')->update((array) $rules);
        }

        Schema::table('locations', fn (Blueprint $table) => $table->dropColumn(self::RULES));
        Schema::table('staff_requests', fn (Blueprint $table) => $table->dropConstrainedForeignId('location_id'));

        // Someone can be Off at several locations on the same day, which is one Off day again.
        $kept = DB::table('off_days')->groupBy('staff_id', 'day')->selectRaw('min(id) as id')->pluck('id');
        DB::table('off_days')->whereNotIn('id', $kept)->delete();
        Schema::table('off_days', function (Blueprint $table) {
            $table->dropUnique(['location_id', 'staff_id', 'day']);
            $table->dropConstrainedForeignId('location_id');
            $table->unique(['staff_id', 'day']);
        });
    }

    private function addRules(Blueprint $table): void
    {
        $table->unsignedSmallInteger('late_after_minutes')->default(5);
        $table->unsignedSmallInteger('earliest_clock_in_minutes')->default(15);
        $table->unsignedSmallInteger('missed_clock_out_minutes')->default(120);
        $table->boolean('auto_approves_records')->default(false);
        $table->boolean('takes_kiosk_photos')->default(true);
    }

    /**
     * An Off day was for the whole business, so it becomes one at each of the person's locations.
     */
    private function separateOffDays(): void
    {
        $offDays = DB::table('off_days')->get();

        Schema::table('off_days', function (Blueprint $table) {
            $table->dropUnique(['staff_id', 'day']);
            $table->foreignId('location_id')->nullable()->after('id')->constrained();
        });

        DB::table('off_days')->delete();

        foreach ($offDays as $offDay) {
            foreach (DB::table('location_staff')->where('staff_id', $offDay->staff_id)->pluck('location_id') as $locationId) {
                DB::table('off_days')->insert([...array_diff_key((array) $offDay, ['id' => true]), 'location_id' => $locationId]);
            }
        }

        Schema::table('off_days', function (Blueprint $table) {
            $table->foreignId('location_id')->nullable(false)->change();
            $table->unique(['location_id', 'staff_id', 'day']);
        });
    }

    private function separateRequests(): void
    {
        Schema::table('staff_requests', function (Blueprint $table) {
            // Empty when nothing says which one it is about. Then every location the person works at shows it.
            $table->foreignId('location_id')->nullable()->after('staff_id')->constrained();
        });

        foreach (DB::table('staff_requests')->get(['id', 'staff_id', 'attendance_record_id', 'day']) as $request) {
            $places = array_filter([
                DB::table('attendance_records')->where('id', $request->attendance_record_id)->pluck('location_id'),
                DB::table('shifts')->where('staff_id', $request->staff_id)->whereDate('day', $request->day)->distinct()->pluck('location_id'),
                DB::table('location_staff')->where('staff_id', $request->staff_id)->pluck('location_id'),
            ], fn ($ids) => $ids->count() === 1);

            if ($places) {
                DB::table('staff_requests')->where('id', $request->id)->update(['location_id' => array_first($places)->first()]);
            }
        }
    }
};
