# Staff

## What it does

The owner and managers set up pay types and staff records, assign people to locations and keep their pay history. It also covers invites and login for the staff app.

## How it works

1. Staff are one shared list. Pay types belong to one location, and so does each line of a person's pay history.
2. A pay type is hourly, fixed salary, or salary + overtime. It holds the rate or salary and the paid break minutes, for everyone on it.
3. A pay type's amounts are lines in `pay_rates`, and a person's pay types are lines in `staff_pay_types`. A line applies from `starts_on` until the next one.
4. `Staff::payTypeOn($day, $locationId)`, `Staff::payRateOn($day, $locationId)` and `PayType::paidBreakMinutesOn($day)` give the values for a day. The first line at a location also covers earlier days.
5. The owner sends an invite. The email links to a web page that opens the staff app, or the link can be pasted into the app.
6. The person chooses a password in the app and gets a token. The token is sent with every request.

## Rules

- Someone new needs a pay type for each of their locations. If a location is added later, its pay type is chosen on their page, and Hours and pay lists their work there as left out until then.
- Taking someone off a location ends their pay there after today, with a line that has no pay type. Planned pay changes there are removed. Putting them back the same day keeps their pay, but planned changes must be added again.
- Correcting a start date also moves the pay lines that began on it, unless that changes a finalised payroll.
- Pay can't change from a day inside or before a finalised payroll.
- A pay type can be copied from another location, with today's amounts. After that the two are separate. Names are unique within a location.
- Hourly rates start on any day, contracted hours and overtime rates on a Monday, salary on the 1st of a month.
- Someone can change pay type on any day. This clears any part-month salary already entered for the months it affects, so the owner enters it again.
- A pay type needs its amounts before anyone can be given it. Until someone is on it, changing the amounts replaces them.
- Two people with different pay need two pay types.
- Saving pay with a start date already in the history corrects that line. The old value is kept in the change log.
- A change added before a planned one is carried into later lines until that same amount changes again.
- A pay type's kind is fixed once assigned. A pay type in use, now or from a future date, can't be deactivated.
- Staff and pay lines are never deleted. Deactivating sets `left_on` to today.
- Paid break minutes can change from any day.
- An invite works once and expires after 7 days. Sending a new one, or correcting the email before they join, stops the old one working.
- The `staff` guard accepts tokens that belong to staff only. Admin sessions and owner logins are refused.
- Deactivating someone or resetting their password deletes their tokens, so access ends straight away.

## What a manager can do

- They see only people at their locations, and only those locations' names and pay.
- They can add someone new to their own locations. Without "Can manage pay", the pay type is left for someone who has it, and Hours and pay lists the work as left out until then.
- They can't add themselves as staff, because they would be choosing their own pay.
- An email already on the staff list is refused, and only the owner can add that person to another location.
- Details, invites and PINs are the same everywhere. So a manager can change them only when they manage every location the person has, and never on their own record.
- They can take someone shared off their own location, unless it is that person's only one, there are future shifts there or they are clocked in there.
- They can't change the amounts of a pay type they are on, now or before.

## App routes

Public: `GET /api/brand`, `GET /api/invites/{code}`, `POST /api/invites/{code}/accept`, `POST /api/login`, `POST /api/forgot-password`

With a staff token: `GET /api/me`, `POST /api/logout`

## Kiosk PINs

- Someone can clock in on a kiosk only if they have a PIN. Turning a tablet into one also needs `can_use_kiosk_mode`, on the same page. The owner creates or removes it on their page, or when adding them, and it is shown once.
- PINs are six digits, random or chosen by the owner, and different for everyone. Only a hash made with `APP_KEY` is saved, so changing that key means creating every PIN again.
- Deactivating someone removes their PIN.

## Phone notifications

- `POST /api/push-token` saves where to send a phone's notifications. It is kept on that phone's login, so signing out or ending access stops them.
- app/Notifications/StaffAlert.php is the message. PushChannel.php sends it through Expo's push service, from the queue.
- Messages contain times and location names, because they pass through Expo, Apple and Google. They never contain pay, reasons or other people's names.

## Files

- StaffController.php: staff list, record, pay changes and status
- PayTypesController.php: a location's pay types screen
- StaffLoginService.php: invites, sign-in, password reset and ending access
- StaffAppController.php: the app routes above
- StaffPagesController.php: public web pages opened from invite and reset emails
- StaffService.php: pay types, their amounts, pay history rules and who uses a pay type
- Models: Staff, StaffPayType, PayType, PayRate, PaidBreakRule, ChangeLog. Enum: PayKind
- Pages: resources/js/pages/staff
- Tests: tests/Feature/StaffTest.php and StaffLoginTest.php. `makeStaff()` and friends are in tests/Pest.php

## Works with

- Business: staff are assigned to locations.
- Rota: deactivating someone lists their future shifts, then removes them. A location can't be taken off someone with future shifts there, or who is clocked in there.
- Attendance (step 7) must block deactivating someone who is clocked in.
- `ChangeLog::record()` is the one shared log. Every module uses it. `location_id` is set only for what the location's History page shows: the location, its rota and finalised payrolls. Pay is left out.

## Decisions

- One app serves every business. The invite link tells the app which address to connect to.
- Only a hash of the invite code is saved, so the link is shown once, to whoever sent it.
- Someone with an unused invite can't use Forgot password; they need the invite.
- Phone and job role are optional.
- Amounts are typed in pounds and hours, then stored in pence and minutes.
