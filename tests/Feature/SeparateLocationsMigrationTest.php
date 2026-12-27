<?php

use App\Enums\RequestType;
use App\Models\Location;
use App\Models\OffDay;
use App\Models\StaffRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('each location starts with the rules, Off days and requests the whole business had', function () {
    $migration = require database_path('migrations/2026_12_27_000020_separate_locations.php');
    [$high, $station] = [makeLocation(), makeLocation('Station Road')];
    $sam = makeStaff(location: $high);
    $sam->locations()->attach($station);
    $priya = makeStaff('Priya Patel', location: $station);
    $record = makeRecord(makeShift($sam, changes: ['location_id' => $station->id]), '2026-12-29 09:00', null);
    $ask = fn (int $staffId, ?int $recordId = null, string $day = '2026-12-30') => StaffRequest::query()
        ->create(['staff_id' => $staffId, 'attendance_record_id' => $recordId, 'type' => RequestType::Other, 'day' => $day, 'message' => 'Hello'])->id;
    $requests = [$ask($sam->id, $record->id), $ask($sam->id, day: '2026-12-29'), $ask($priya->id), $ask($sam->id)];
    OffDay::create(['location_id' => $high->id, 'staff_id' => $sam->id, 'day' => '2026-12-31']);
    OffDay::create(['location_id' => $station->id, 'staff_id' => $sam->id, 'day' => '2026-12-31']);
    DB::table('business_settings')->insert(['brand_name' => 'Corner Cafe', 'brand_colour' => '#fde047', 'currency' => 'GBP']);

    $migration->down();
    expect(DB::table('off_days')->count())->toBe(1);
    DB::table('business_settings')->update(['late_after_minutes' => 9, 'auto_approves_records' => true]);
    $migration->up();

    expect(Location::query()->pluck('late_after_minutes')->all())->toBe([9, 9])
        ->and(Location::query()->pluck('auto_approves_records')->all())->toBe([true, true])
        ->and(Schema::hasColumn('business_settings', 'late_after_minutes'))->toBeFalse()
        ->and(OffDay::query()->orderBy('location_id')->pluck('location_id')->all())->toBe([$high->id, $station->id])
        // By the record, the only shift that day, the only location, and nothing.
        ->and(array_map(fn (int $id) => StaffRequest::query()->findOrFail($id)->location_id, $requests))->toBe([$station->id, $station->id, $station->id, null]);
});
