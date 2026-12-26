# Attendance

## What it does

Staff clock in and out and take breaks from the app. The owner sees planned times beside actual times, with anything unusual flagged. The system never makes up a missing time.

## How it works

1. The app's Home screen asks `GET /api/home` what to show. `situation` is `ready`, `too_early`, `working`, `on_break`, `finished` or `no_shift`.
2. The app sends its position with each clock-in and clock-out. The server checks the distance and uses its own clock.
3. Every action answers with the new Home screen.
4. Flags and statuses are worked out from the saved times each time, never stored. Correcting a time clears its flag.

## Rules

- A shift can be started from 15 minutes before it (a setting) until its planned finish. Only published shifts count.
- When shifts overlap, the one at the nearest location is used.
- The phone must be within the location's clock-in distance, for clocking in and out.
- Each person has one open record at most, and each shift has one record at most. Unique indexes enforce both.
- Repeating an action does nothing, so a double tap is safe.
- Without a shift, the person confirms and must be at one of their locations. `shift_id` stays empty.
- A record belongs to the day its shift started, or the day of clock-in when there is no shift.

### Breaks

- A shift can have several breaks, one at a time. Breaks need no location check.
- Clocking out ends an open break at the same moment.

### Missed clock-outs

- Flagged 2 hours after the planned finish (a setting), or 12 hours after clock-in without a shift. The record becomes Incomplete.
- The person can still clock out late. The real time is saved and the flag stays.
- Once the planned finish has passed, they can start their next shift instead. The old record closes without a clock-out.

### Flags

- Late: more than 5 minutes after the start (a setting). Finished late: more than 15 minutes after the finish.
- Early start, Left early, Break not recorded, Unscheduled, Missed clock-out.
- Absent: a published shift finished with no clock-in. It has no record, only a row in the list.
- Seconds are ignored everywhere.

### Today

- The first screen after login. It refreshes every 30 seconds.
- Working and On break: open records, including last night's shifts that are still running.
- Late: more than 5 minutes past the start (a setting) with no clock-in, while the shift is still running.
- Not arrived: a shift that finished today with no clock-in.
- Due later: everything else today with no clock-in yet.
- To check: every flagged record that is finished or incomplete, oldest first. Absences are only in Attendance.

## Files

- ClockAppController.php: Home, clock in and clock out for the app
- ClockService.php: the rules for the app
- AttendanceController.php: the owner's Today and Attendance screens
- AttendanceService.php: flags, statuses, Today and the list
- app/Enums: AttendanceFlag, RecordStatus
- Models: AttendanceRecord, AttendanceBreak
- Pages: resources/js/pages/attendance (today, index)
- Tests: tests/Feature/ClockTest.php (app), tests/Feature/AttendanceTest.php (owner)

## App routes

- `GET /api/home`
- `POST /api/clock-in`: `latitude`, `longitude`, `accuracy`, `without_shift`
- `POST /api/clock-out`: `latitude`, `longitude`, `accuracy`
- `POST /api/break/start` and `POST /api/break/end`: no input
- A refusal is a 422 whose error key says why: `too_early`, `too_far`, `inaccurate` or `no_shift`.

## Works with

- Rota: a shift with a record can't be edited or removed.
- Staff and Business: a person who is clocked in, or a location with someone clocked in, can't be deactivated.

## Decisions

- Changing the late or missed clock-out setting also changes the flags on older records.
- Without a shift there is no planned finish, so an unscheduled record must be clocked out before starting a shift.
- `is_open` is true or empty, never false, so the unique index allows one open record per person.
- Someone with a shift later today, or within 2 hours, can't clock in without a shift. Otherwise the 15-minute limit could be avoided. The owner can add an extra shift instead.
- Only the distance is saved, never where the phone was.
- A phone unsure of its place by more than 100 metres, or the clock-in distance if larger, is asked to try again.
