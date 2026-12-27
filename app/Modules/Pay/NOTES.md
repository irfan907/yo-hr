# Pay

## What it does

Works out counted hours, weekly overtime and gross pay, separately for each location. The owner sees them on each location's Hours and pay page.

Someone who works at two locations has two payrolls. Their hours, overtime, contracted hours and salary at one never affect the other.

“The owner” below also means a manager of that location with "Can manage pay", but not for their own overtime or part-month salary.

## Counted hours

- An early start counts only if the owner says so. Until then, hours start at the planned start.
- Hours stop at the real clock-out, even after the planned finish.
- Break time beyond the pay type's paid break minutes is taken off. Paid minutes apply to the whole shift, using the amount in force on the day it started.
- Only breaks inside the counted time are taken off.
- Whole minutes, ignoring seconds, with no rounding.
- A record with a missing time, or a rejected one, has no counted hours.

## Pay

- Only approved records count. Everything left out is listed with the reason, including work by someone with no pay type at that location.
- Hourly: approved minutes × the rate on the day the shift started.
- Salary: yearly salary ÷ 12, in monthly totals only.
- Someone who started or stopped at this location, left, or changed to a pay type with a different salary (or none) partway through a month has no salary worked out. The owner enters one amount for the month, shown on the last salaried pay type.
- One row for each rate. Each amount is rounded to the penny once.

## Overtime

- For salary + overtime only: a week's counted hours above contracted hours, Monday to Sunday.
- It can be approved once the week is over and all its records are approved. The owner approves all, part or none.
- Reopening or adding a record in the week clears the approval, and the log says so.
- It belongs to the month containing that week's Sunday, at the overtime rate in force that week.
- If the pay type changed partway through the week, the owner enters the overtime.

## Finalising

- The owner finalises a week or month once it is over and nothing is left out of its totals.
- It saves the totals as they were paid, with their currency. The page and export show those from then on.
- It locks the period at that location: its records and overtime can't change, and pay can't change from a day inside or before it. Nor can a start date change that moves someone's first day there within, into or out of it.
- Part-month salaries are locked by finalising that month, not by a week in it. A record can't be added or moved in either.
- It deletes the kiosk photos of that location's records in those days, for good.
- The owner can undo it with a reason, change what is wrong and finalise again. The photos don't come back.
- Finalising and undoing are in the location's History, without amounts.

## Export

- An Excel file for the week or month on screen, using the same totals.
- Totals sheet: one row per person and rate. Hours are decimals, so 7h 36m is 7.6.
- Records sheet: every record in the period, approved or not, with its status and corrections.
- Left out sheet: only when something is missing from the totals. The page warns before exporting.
- A weekly export has no monthly salary.

## Files

- PayController.php: the Hours and pay page and its export
- Spreadsheet.php: writes the Excel file
- PayService.php: every calculation above
- Models: OvertimeApproval, PartMonthSalary, FinalisedPayroll
- Page: resources/js/pages/pay/index.tsx
- Tests: tests/Feature/PayTest.php, with the build plan's eight worked examples

## Works with

- Attendance shows counted hours in its list, on each record and in My hours. My hours also shows overtime, without pay.
- Attendance deletes the photos (`KioskService::deletePhotos()`).
- Staff refuses a pay change that `payChangeProblem()` says would alter a finalised payroll. RecordService asks `finalisedProblem()` before any change to a record.
- Staff holds the pay types, their amounts and paid break minutes, and who is on which.

## Decisions

- Payrolls finalised before the currency was saved show the location's current one.
- Payrolls finalised before totals were saved have none, so theirs are still worked out each time. Their periods are locked like any other.
- Clocking in and out is never refused by a finalised payroll.
- The app's My hours sends each location's hours and overtime, and still the two totals, which older installed apps show.
- The Excel file is written by hand because it needs only text, numbers and bold headings. It uses PHP's zip extension.
- An approval of 0 minutes means the owner decided none of it counts. No approval means it is still waiting.
- If a later change leaves less overtime than was approved, only the lower amount is paid.
