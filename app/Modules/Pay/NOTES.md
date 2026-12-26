# Pay

## What it does

Works out the hours that count towards pay.

## Rules

- An early start counts only if the owner says so. Until then, hours start at the planned start.
- Hours stop at the real clock-out, even after the planned finish.
- Break time beyond the pay type's paid break minutes is taken off. Paid minutes apply to the whole shift, using the amount in force on the day it started.
- Only breaks inside the counted time are taken off.
- Whole minutes, ignoring seconds, with no rounding.
- A record with a missing time, or a rejected one, has no counted hours.

## Files

- PayService.php: all the rules above
- Tests: tests/Feature/RecordTest.php

## Works with

- Attendance shows counted hours in its list, on each record and in My hours.
