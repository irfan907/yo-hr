# Staff

## What it does

The owner sets up pay types and staff records, assigns people to locations and keeps their pay history.

## How it works

1. A pay type is hourly, fixed salary, or salary + overtime. It holds the rules, such as paid break minutes.
2. Each person's own amounts are lines in `pay_rates`. A line holds everything that applies from `starts_on`.
3. `Staff::payRateOn($day)` and `PayType::paidBreakMinutesOn($day)` give the values for a day. The first line also covers earlier days.

## Rules

- Hourly rates start on any day, contracted hours and overtime rates on a Monday, salary and pay type on the 1st of a month.
- Saving pay with a start date already in the history corrects that line. The old value is kept in the change log.
- A change added before a planned one is carried into later lines until that same amount changes again.
- A pay type's kind is fixed once assigned. A pay type in use, now or from a future date, can't be deactivated.
- Staff and pay lines are never deleted. Deactivating sets `left_on` to today.
- Paid break minutes can change from any day.

## Files

- StaffController.php: staff list, record, pay changes and status
- PayTypesController.php: the pay types screen
- StaffService.php: pay history rules and who uses a pay type
- Models: Staff, PayType, PayRate, PaidBreakRule, ChangeLog. Enum: PayKind
- Pages: resources/js/pages/staff
- Tests: tests/Feature/StaffTest.php. `makeStaff()` and friends are in tests/Pest.php

## Works with

- Business: staff are assigned to locations.
- Rota: deactivating someone lists their future shifts, then removes them. A location can't be taken off someone with future shifts there.
- Attendance (step 7) must block deactivating someone who is clocked in.
- `ChangeLog::record()` is the one shared log. Attendance and Pay use it too.

## Decisions

- Phone and job role are optional.
- Amounts are typed in pounds and hours, then stored in pence and minutes.
