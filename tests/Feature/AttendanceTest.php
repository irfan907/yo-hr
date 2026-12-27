<?php

use App\Enums\AttendanceFlag;
use App\Enums\RecordStatus;
use App\Models\AttendanceRecord;
use App\Models\User;
use App\Modules\Attendance\AttendanceService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo('2026-12-30 12:00');
    $this->sam = makeStaff();
    $this->actingAs(User::factory()->create());
});

/** @return list<string> */
function flagsOf(AttendanceRecord $record): array
{
    return array_map(fn (AttendanceFlag $flag) => $flag->value, app(AttendanceService::class)->flags($record->fresh()));
}

test('clock-in and clock-out times are flagged against the plan', function (string $in, string $out, array $flags) {
    $shift = makeShift($this->sam, changes: ['planned_break_minutes' => 0]);

    expect(flagsOf(makeRecord($shift, "2026-12-29 {$in}", "2026-12-29 {$out}")))->toBe($flags);
})->with([
    'on time' => ['09:00:40', '17:00', []],
    'early start' => ['08:59:50', '17:00', ['early_start']],
    '5 minutes late is allowed' => ['09:05:59', '17:00', []],
    '6 minutes is late' => ['09:06', '17:00', ['late']],
    'left early' => ['09:00', '16:59', ['left_early']],
    '15 minutes over is allowed' => ['09:00', '17:15', []],
    'finished late' => ['09:00', '17:16', ['finished_late']],
    'clocked out after the limit' => ['09:00', '19:00', ['finished_late', 'missed_clock_out']],
]);

test('a planned break that was not taken is flagged, never deducted', function () {
    $record = makeRecord(makeShift($this->sam), '2026-12-29 09:00', '2026-12-29 17:00');

    expect(flagsOf($record))->toBe(['break_not_recorded'])->and($record->breakMinutes())->toBe(0);
});

test('a missed clock-out is flagged 2 hours after the planned finish, never at midnight', function () {
    $record = makeRecord(makeShift($this->sam, '2026-12-29 22:00', '2026-12-30 06:00'), '2026-12-29 22:00', null);
    $service = app(AttendanceService::class);

    $this->travelTo('2026-12-30 00:01');
    expect(flagsOf($record))->toBe([])->and($service->status($record))->toBe(RecordStatus::Open);
    $this->travelTo('2026-12-30 07:59');
    expect(flagsOf($record))->toBe([]);
    $this->travelTo('2026-12-30 08:00');
    expect(flagsOf($record))->toBe(['missed_clock_out'])->and($service->status($record))->toBe(RecordStatus::Incomplete);
});

test('a record without a shift is flagged, and again after 12 hours', function () {
    $record = makeRecord($this->sam, '2026-12-30 00:30', null);

    expect(flagsOf($record))->toBe(['unscheduled']);
    $this->travelTo('2026-12-30 12:30');
    expect(flagsOf($record))->toBe(['missed_clock_out', 'unscheduled']);
});

test('the attendance screen shows a week or month with its filters', function () {
    $priya = makeStaff('Priya Patel');
    makeRecord(makeShift($this->sam), '2026-12-29 09:00', '2026-12-29 17:00', [['2026-12-29 12:00', '2026-12-29 12:30']]);
    makeShift($priya);
    makeShift($priya, '2026-12-30 09:00', '2026-12-30 17:00');
    makeShift($priya, '2026-12-28 09:00', '2026-12-28 17:00', ['published_at' => null]);

    $this->get(route('attendance.index'))->assertInertia(fn (Assert $page) => $page
        ->component('attendance/index')
        ->where('period.from', '2026-12-28')
        ->has('records', 2)
        ->where('records.0.staff', 'Priya Patel')->where('records.0.id', null)->where('records.0.flags.0.label', 'Absent')
        ->where('records.1.staff', 'Sam Shaw')->where('records.1.break_minutes', 30)->where('records.1.status.value', 'ready')->has('records.1.flags', 0));

    $this->get(route('attendance.index', ['period' => 'month', 'date' => '2026-12-15', 'show' => 'flagged']))
        ->assertInertia(fn (Assert $page) => $page->where('period.from', '2026-12-01')->where('period.next', '2027-01-01')->has('records', 1));
    $this->get(route('attendance.index', ['staff' => $this->sam->id]))->assertInertia(fn (Assert $page) => $page->has('records', 1));
});

test('guests cannot open attendance', function () {
    auth()->logout();
    $this->get(route('attendance.index'))->assertRedirect(route('login'));
});

test('today groups everyone by what they are doing', function () {
    [$onTime, $onBreak, $late, $absent, $later, $draft, $missed] = array_map(fn (string $name) => makeStaff($name), ['On Time', 'On Break', 'Is Late', 'Not Here', 'Due Later', 'Draft Only', 'Forgot It']);
    $day = '2026-12-30';
    makeRecord(makeShift($onTime, "{$day} 09:00", "{$day} 17:00"), "{$day} 09:00", null);
    makeRecord(makeShift($onBreak, "{$day} 09:00", "{$day} 17:00"), "{$day} 09:00", null)->breaks()->create(['is_open' => true, 'started_at' => "{$day} 11:50"]);
    makeShift($late, "{$day} 11:54", "{$day} 17:00");
    makeShift($absent, "{$day} 06:00", "{$day} 11:00");
    makeShift($later, "{$day} 11:55", "{$day} 17:00");
    makeShift($draft, "{$day} 13:00", "{$day} 17:00", ['published_at' => null]);
    makeShift($later, '2026-12-31 09:00', '2026-12-31 17:00');
    makeRecord(makeShift($missed), '2026-12-29 09:00', null);

    $this->get(route('attendance.today'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('attendance/today')
        ->has('groups.working', 1)->where('groups.working.0.staff', 'On Time')
        ->has('groups.on_break', 1)->where('groups.on_break.0.staff', 'On Break')
        ->has('groups.late', 1)->where('groups.late.0.staff', 'Is Late')
        ->has('groups.not_arrived', 1)->where('groups.not_arrived.0.staff', 'Not Here')
        ->has('groups.due_later', 1)->where('groups.due_later.0.staff', 'Due Later')
        ->has('toCheck', 1)->where('toCheck.0.staff', 'Forgot It'));
});

test('a night shift from yesterday stays on today after midnight', function () {
    $shift = makeShift($this->sam, '2026-12-30 22:00', '2026-12-31 06:00');
    $other = makeLocation('Station Road');
    $this->travelTo('2026-12-31 00:30');
    $this->get(route('attendance.today'))->assertInertia(fn (Assert $page) => $page->has('groups.late', 1));

    makeRecord($shift, '2026-12-30 22:00', null);
    $this->travelTo('2026-12-31 05:00');
    $this->get(route('attendance.today'))->assertInertia(fn (Assert $page) => $page->has('groups.working', 1)->has('toCheck', 0));
    $this->get(route('attendance.today', $other))->assertInertia(fn (Assert $page) => $page->has('groups.working', 0));
});

test('more people do not mean more database queries', function (string $route) {
    $countQueries = function () use ($route) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route($route, ['date' => '2026-12-29']))->assertOk();

        return count(DB::getQueryLog());
    };
    $addPeople = fn (int $from, int $to) => array_map(fn (int $number) => makeRecord(makeShift(makeStaff("Person {$number}")), '2026-12-29 09:00', '2026-12-29 17:00'), range($from, $to));

    $addPeople(1, 2);
    // The first request also reads the settings.
    $countQueries();
    $withFew = $countQueries();
    $addPeople(3, 10);

    expect($countQueries())->toBe($withFew);
})->with(['Today' => 'attendance.today', 'Attendance' => 'attendance.index']);

test('each location decides what is late and when a clock-out is missed', function () {
    $relaxed = makeLocation('Station Road');
    $relaxed->update(['late_after_minutes' => 30, 'missed_clock_out_minutes' => 240]);
    $times = ['2026-12-29 09:20', '2026-12-29 19:30'];

    expect(flagsOf(makeRecord(makeShift($this->sam, changes: ['planned_break_minutes' => 0]), ...$times)))->toBe(['late', 'finished_late', 'missed_clock_out'])
        ->and(flagsOf(makeRecord(makeShift(makeStaff('Priya Patel', location: $relaxed), changes: ['planned_break_minutes' => 0]), ...$times)))->toBe(['finished_late']);

    // Nobody has arrived, 10 minutes after the start.
    makeShift($this->sam, '2026-12-30 11:50', '2026-12-30 17:00');
    makeShift(makeStaff('Alex Reed', location: $relaxed), '2026-12-30 11:50', '2026-12-30 17:00');
    $this->get(route('attendance.today'))->assertInertia(fn (Assert $page) => $page->has('groups.late', 1));
    $this->get(route('attendance.today', $relaxed))->assertInertia(fn (Assert $page) => $page->has('groups.late', 0)->has('groups.due_later', 1));
});

test('attendance has only its own location’s records and people', function () {
    $station = makeLocation('Station Road');
    makeStaff('Priya Patel', location: $station);
    $this->sam->locations()->attach($station);
    makeRecord(makeShift($this->sam), '2026-12-29 09:00', '2026-12-29 17:00');

    $this->get(route('attendance.index'))->assertInertia(fn (Assert $page) => $page->has('records', 1)->has('staff', 1));
    $this->get(route('attendance.index', $station))->assertInertia(fn (Assert $page) => $page->has('records', 0)->has('staff', 2));
    $this->get(route('attendance.today', $station))->assertInertia(fn (Assert $page) => $page->has('toCheck', 0));
});
