<?php

use App\Enums\AttendanceFlag;
use App\Enums\RecordStatus;
use App\Models\AttendanceRecord;
use App\Models\User;
use App\Modules\Attendance\AttendanceService;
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
