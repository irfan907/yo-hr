# Rota

## What it does

Each location has its own rota. The owner, or a manager of that location, plans its shifts for the week, marks people Off, copies last week, and publishes it. Staff see their own published shifts in the app.

## How it works

1. The week runs Monday to Sunday. The screen has three views:
   - Week: staff down the side and days across the top. Copying and publishing are here.
   - Day: staff down the side and hours across the top, with night shifts still running from the day before.
   - Person: one person's month in whole weeks, at this location.
2. New shifts are drafts, visible only to the owner. Publishing a location's week makes its shifts visible.
3. In a week that is already published, a new or changed shift is visible straight away. Copied shifts stay drafts until the owner publishes again.
4. Planned hours next to each name are for this location only, less any unpaid part of the planned break.

## Rules

- A shift belongs to the day it starts (`day`), even if it ends the next day.
- An end earlier than the start means the next day. An end equal to the start is refused.
- Shift length is the time that really passes, so 10pm to 6am is 7 hours in spring and 9 in autumn.
- A shift needs an active person assigned to that active location, on a day not marked Off.
- Overlaps for the same person, across all locations, show a warning but can still be saved. For another location the warning only says they are working elsewhere.
- Off is for one location. Another location can still plan a shift that day.
- Copy last week keeps the same local times. It skips inactive staff and locations, Off days and overlaps, and lists them.

## History

- Adding, changing, removing and copying shifts, marking Off, and publishing, are saved in the change log with the location. Business shows them on the location's History page.

## Notifications

- Publishing tells each person with a newly visible shift, once. Publishing again tells only people with new shifts.
- Adding, changing or removing a visible shift tells the person affected. Giving it to someone else tells both people.
- Copied drafts tell nobody until they are published.

## Files

- RotaController.php: rota screen, shift actions, Off days and copying
- RotaAppController.php: the staff app's calendar
- RotaService.php: all the rules above
- app/Casts/UtcDateTime.php: saves times in UTC and reads them in the app's timezone
- Models: Shift, OffDay, RotaWeek (a row exists only once the week is published)
- Pages: resources/js/pages/rota (index, with days-table for Week and Person, and day-timeline for Day)
- Tests: tests/Feature/RotaTest.php

## App routes

- `GET /api/rota`: the signed-in person's current week and next three. Each week has `is_published`, `unpublished_locations` and seven days with `is_off` and `shifts`.

## Works with

- Business: `futureShifts()` blocks deactivating a location.
- Staff: `removeFutureShifts()` runs when someone is deactivated.
- Attendance: a shift can't be edited or removed after clock-in. Correct the attendance record instead.

## Decisions

- Queries on `starts_at` and `ends_at` must use `->utc()` times, because casts don't apply to queries.
- Staff see a day as Off only when every one of their locations published for that week marked it.
- A published shift moved to a week that isn't published becomes a draft again.
- A shift can't move to another location. Remove it and add one there.
- A week can't be unpublished. The plan doesn't ask for it.
- A day can't have both a shift and Off. The owner removes one first.
