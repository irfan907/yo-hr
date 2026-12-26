# Rota

## What it does

The owner plans shifts for the week, marks people Off and copies last week.

## How it works

1. The week runs Monday to Sunday. The screen shows staff down the side and days across the top.
2. New shifts are drafts, visible only to the owner. Publishing arrives in step 6.
3. Planned hours next to each name cover every location, less any unpaid part of the planned break.

## Rules

- A shift belongs to the day it starts (`day`), even if it ends the next day.
- An end earlier than the start means the next day. An end equal to the start is refused.
- Shift length is the time that really passes, so 10pm to 6am is 7 hours in spring and 9 in autumn.
- A shift needs an active person assigned to that active location, on a day not marked Off.
- Overlaps for the same person, across all locations, show a warning but can still be saved.
- Copy last week keeps the same local times. It skips inactive staff and locations, Off days and overlaps, and lists them.

## Files

- RotaController.php: rota screen, shift actions, Off days and copying
- RotaService.php: all the rules above
- app/Casts/UtcDateTime.php: saves times in UTC and reads them in the app's timezone
- Models: Shift, OffDay
- Pages: resources/js/pages/rota
- Tests: tests/Feature/RotaTest.php

## Works with

- Business: `futureShifts()` blocks deactivating a location.
- Staff: `removeFutureShifts()` runs when someone is deactivated.
- Attendance (step 7): a shift can't be edited after clock-in.

## Decisions

- Queries on `starts_at` and `ends_at` must use `->utc()` times, because casts don't apply to queries.
- A day can't have both a shift and Off. The owner removes one first.
