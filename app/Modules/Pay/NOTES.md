# Pay

## What it does

Works out counted hours, weekly overtime and gross pay. The owner sees them under Attendance, Hours and pay.

## Counted hours

- An early start counts only if the owner says so. Until then, hours start at the planned start.
- Hours stop at the real clock-out, even after the planned finish.
- Break time beyond the pay type's paid break minutes is taken off. Paid minutes apply to the whole shift, using the amount in force on the day it started.
- Only breaks inside the counted time are taken off.
- Whole minutes, ignoring seconds, with no rounding.
- A record with a missing time, or a rejected one, has no counted hours.

## Pay

- Only approved records count. Everything left out is listed with the reason.
- Hourly: approved minutes × the rate on the day the shift started.
- Salary: yearly salary ÷ 12, in monthly totals only.
- Someone who started or left partway through a month has no salary worked out. The owner enters the amount.
- One row for each rate. Each amount is rounded to the penny once.

## Overtime

- For salary + overtime only: a week's counted hours above contracted hours, Monday to Sunday.
- It can be approved once the week is over and all its records are approved. The owner approves all, part or none.
- Reopening or adding a record in the week clears the approval, and the log says so.
- It belongs to the month containing that week's Sunday, at the overtime rate in force that week.
- If the pay type changed partway through the week, the owner enters the overtime.

## Files

- PayController.php: the Hours and pay page
- PayService.php: every calculation above
- Models: OvertimeApproval, PartMonthSalary
- Page: resources/js/pages/pay/index.tsx
- Tests: tests/Feature/PayTest.php, with the build plan's eight worked examples

## Works with

- Attendance shows counted hours in its list, on each record and in My hours. My hours also shows overtime, without pay.
- Staff holds the pay history and paid break minutes.

## Decisions

- An approval of 0 minutes means the owner decided none of it counts. No approval means it is still waiting.
- If a later change leaves less overtime than was approved, only the lower amount is paid.
