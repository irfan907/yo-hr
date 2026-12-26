# Attendance

## What it does

Staff clock in and out from the app. The system records what happened and never makes up a missing time.

## How it works

1. The app's Home screen asks `GET /api/home` what to show. `situation` is `ready`, `too_early`, `working`, `finished` or `no_shift`.
2. The app sends its position with each clock-in and clock-out. The server checks the distance and uses its own clock.
3. Every action answers with the new Home screen.

## Rules

- A shift can be started from 15 minutes before it (a setting) until its planned finish. Only published shifts count.
- When shifts overlap, the one at the nearest location is used.
- The phone must be within the location's clock-in distance, for clocking in and out.
- Each person has one open record at most, and each shift has one record at most. Unique indexes enforce both.
- Repeating an action does nothing, so a double tap is safe.
- Without a shift, the person confirms and must be at one of their locations. `shift_id` stays empty.
- A record belongs to the day its shift started, or the day of clock-in when there is no shift.

## Files

- ClockAppController.php: Home, clock in and clock out for the app
- ClockService.php: the rules above
- Models: AttendanceRecord
- Tests: tests/Feature/ClockTest.php

## App routes

- `GET /api/home`
- `POST /api/clock-in`: `latitude`, `longitude`, `accuracy`, `without_shift`
- `POST /api/clock-out`: `latitude`, `longitude`, `accuracy`
- A refusal is a 422 whose error key says why: `too_early`, `too_far`, `inaccurate` or `no_shift`.

## Works with

- Rota: a shift with a record can't be edited or removed.
- Staff and Business: a person who is clocked in, or a location with someone clocked in, can't be deactivated.

## Decisions

- `is_open` is true or empty, never false, so the unique index allows one open record per person.
- Someone with a shift later today, or within 2 hours, can't clock in without a shift. Otherwise the 15-minute limit could be avoided. The owner can add an extra shift instead.
- Only the distance is saved, never where the phone was.
- A phone unsure of its place by more than 100 metres, or the clock-in distance if larger, is asked to try again.
