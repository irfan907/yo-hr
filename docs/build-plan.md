# Staff, rota and attendance: version 1 build plan

26 Dec 2026 · @Irfan

## Scope

Version 1 lets one business add staff, publish a rota, record clock-ins and clock-outs, and approve the hours. The owner uses an admin panel. Staff use a phone app.

### Instructions for the agent

1. Build one step at a time, in the order given under Build order. Stop after each step and wait for the owner to approve it.
2. Do not add features that are not listed here. Put ideas in a separate list.
3. Where this plan is silent, choose the simplest behaviour that never loses or guesses attendance data, and note the choice.
4. Ask the owner before changing any rule about hours, pay, location or access.

### In version 1

- Admin panel with its own login, for the owner only
- Staff app on iPhone and Android for everyone who works shifts, including managers
- Several locations, with staff assigned to one or more
- Pay types: hourly, fixed salary, and salary + overtime
- Weekly rota, including shifts that run past midnight
- Clock-in and clock-out with a location check, plus breaks
- Corrections, approval and export of hours and pay totals

### Not in version 1

- Staff website and manager permissions
- Holiday and sick leave, shift swaps and staff availability
- Daily and per-shift pay
- Tax, pensions, payslips and paying staff
- Documents and contracts
- Several businesses in one system: each business gets its own separate copy

## People and access

The admin panel and the staff app have completely separate logins. A staff login never opens the admin panel, and an admin login never opens the staff app.

| Person | Signs in to | Can do |
| --- | --- | --- |
| Owner | Admin panel | Everything in the admin panel |
| Staff member | Staff app | See and record their own shifts, hours and requests |
| Manager | Staff app | The same as any staff member in version 1 |

- If the owner also works shifts, they have a staff record and a staff login as well.
- The first owner login is created when the system is set up. There is no public sign-up.
- Staff join by an invite link or code, then choose a password. An invite works once and expires after 7 days. The owner can send a new one.
- Both logins have a “Forgot password” option.
- Deactivating a staff member ends their access straight away and keeps their history.

### Words used in this plan

| Word | Meaning |
| --- | --- |
| Shift | Planned work for one person at one location |
| Attendance record | What happened: clock-in, breaks and clock-out |
| Counted hours | Time that counts towards pay, after the rules are applied |
| Contracted hours | Weekly hours a salaried person is expected to work |
| Flag | A note on a record that the owner should look at |
| Request | A message from staff asking the owner to fix or accept a record |
| Week | Monday to Sunday |

## Admin panel

The admin panel has seven screens. Today, Rota and Attendance can each be filtered by location.

### Today

- Shows who is working, on break, late, not arrived and due later today
- Includes night shifts that started yesterday and are still running
- Lists open requests and flagged records, oldest first, each opening the record to fix
- **Empty:** “No shifts today”, with a link to the rota

### Locations

- Add or edit a name, address, point on the map and clock-in distance (starts at 100 metres)
- Deactivate a location; its history stays
- **Blocked:** a location with future shifts or someone clocked in cannot be deactivated. Say what needs moving first.
- **Empty:** “Add your first location”

### Pay types

- Create a pay type with a name and one of three kinds: hourly, fixed salary, or salary + overtime
- Rename or deactivate a pay type; its kind cannot change once it is assigned to someone
- Pay types hold the rules. Each person’s rate, salary and hours are set on their staff record.
- **Blocked:** a pay type in use cannot be deactivated. List who is using it.
- Set the paid break minutes for each shift. 0 means all breaks are unpaid, which is the starting value; 30 means the first 30 minutes are paid and any extra is not.

### Staff

- Add or edit name, phone, email, job role, start date and locations
- Assign a pay type and fill in only the amounts it needs

| Pay type kind | Amounts needed for each person |
| --- | --- |
| Hourly | Hourly rate |
| Fixed salary | Yearly salary |
| Salary + overtime | Yearly salary, contracted weekly hours, hourly overtime rate |

- Every pay change has a start date, and the history stays visible
- Send or resend the app invite and see its status: not invited, invited, joined or expired
- Search by name and filter by location or active status
- Deactivate someone: show their future shifts and ask before removing them
- **Blocked:** someone who is clocked in cannot be deactivated until their record is closed
- **Errors:** an email already in use, a missing amount, or no location assigned

### Rota

- Weekly view with staff down the side and days across the top
- Add, edit or remove a shift: person, location, start, end, planned break length and an optional note
- Mark a person “Off” for a day
- Copy last week, then publish the week for a location
- Show planned hours for each person beside their contracted hours, if they have any
- **Empty:** “No shifts this week”, with Add shift and Copy last week

### Attendance

- Planned times beside actual times, breaks, counted hours, flags and approval status
- Filter by week or month, person, location, flagged and not approved
- Correct a time, or add a missing record; a reason is required
- Answer staff requests by accepting, changing or rejecting them
- Approve records one at a time or together; records with an open flag must be opened first
- Approve all, part or none of each person’s weekly overtime
- Reopen an approved record, with a reason
- Export a week or a calendar month as a spreadsheet file
- Answer early starts with Count or Don’t count, one at a time or several together

### Settings

- Brand name and logo, shown in both the admin panel and staff app
- Brand colour, used for the staff app’s main buttons, links and highlights. The owner picks a colour or types its code, and sees a preview before saving.
- Text on the brand colour switches between black and white so it stays readable. Warning and error colours never change.
- Brand changes appear the next time someone opens the staff app, with no app update needed
- Late after: 5 minutes
- Earliest clock-in: 15 minutes before the shift
- Missed clock-out flag: 2 hours after the planned finish
- Change the owner’s own email and password

## Staff app

The staff app has four main screens. Staff only ever see their own information.

### Home

- Shows the current or next shift, its location and one large button
- The button follows the person’s situation:

| Situation | What they see |
| --- | --- |
| Too early | Shift details and “You can clock in from 8:45am” |
| Ready to start | Clock in |
| Working | Time worked so far, Start break, Clock out |
| On break | Break time so far, End break |
| Finished | Today’s clock-in, clock-out and break times |
| No shift | Next shift, plus a smaller “Clock in without a shift” |

- Clock out asks for one confirmation, so a mistaken tap doesn’t end the shift
- After every action, show the recorded time and location

### My rota

- Calendar of the current week and the next three
- Each working day shows the shift time and location; tapping it shows the break and note
- A night shift appears on the day it starts, as “10pm – 6am (+1 day)”
- Days with no shift stay empty; days marked Off say “Off”
- A week that isn’t published says “Not published yet”
- Someone with several locations sees which location’s week is still unpublished

### My hours

- Week by week: planned times, actual times, breaks, counted hours and approval status
- Corrections made by the owner, with the original time and reason
- Early starts and overtime shown as waiting, approved or not approved
- Hours only, no pay amounts

### Requests

- Types: forgot to clock in, forgot to clock out, break is wrong, location check failed, and something else
- Each request has a date, the correct time and a short explanation
- Status: waiting, accepted, changed or rejected, with the owner’s note
- **Empty:** “No requests”

### Messages when something goes wrong

| Problem | Message and next step |
| --- | --- |
| Location is switched off | Explain why it’s needed, with a button to phone settings |
| Too far away | Say how far they are from the location, with Try again and Send request |
| Location isn’t accurate enough | Suggest moving near a window or outside, with Try again and Send request |
| No internet | “Nothing has been recorded. Try again when you’re connected.” They can send a request later. |
| Already clocked in | Show the record that is open |

## Rota rules

Staff see a shift only after the owner publishes that week for that location.

### Creating and publishing

1. A new shift is a draft, visible only to the owner.
2. Publishing a week makes its shifts visible and notifies the people on it.
3. After publishing, saving a change updates the staff app straight away and notifies the person affected.
4. A shift can only go to someone active and assigned to that location.
5. Overlapping shifts for the same person show a warning, even across locations. The owner can go back or save anyway.
6. Copy last week adds the shifts as drafts. It skips inactive staff, Off days and anything that would overlap, then lists what was skipped.
7. Once someone has clocked in, the shift can’t be edited or removed. The owner corrects the attendance record instead.

### Shifts past midnight

- If the end time is earlier than the start time, the shift finishes the next day. Show “+1 day” before the owner saves.
- It stays one shift and one attendance record.
- All its hours belong to the day it started, even at the end of a week or month.
- An end time equal to the start time is refused.
- When the clocks change, count the time that really passed. A 10pm to 6am shift is 7 hours in spring and 9 hours in autumn.

## Attendance rules

The system records what happened and flags anything unusual. It never makes up a missing time.

### Clocking in

1. The button opens 15 minutes before the shift and stays open until the planned finish.
2. The phone must be within the clock-in distance of the shift’s location.
3. The time comes from the system, not the phone, so changing the phone’s clock has no effect.
4. A person can have only one open record. A double tap creates one clock-in.
5. If shifts overlap, use the shift at the location where the person is standing.
6. Someone with no shift can clock in at one of their locations after confirming. The record is flagged “Unscheduled”.

### Breaks and clocking out

- Breaks are unpaid unless the person’s pay type includes paid break minutes. A shift can have more than one break.
- Starting or ending a break needs no location check.
- Clocking out needs the same location check as clocking in.
- Clocking out during a break ends the break at that moment.
- If a break was planned and none was recorded, flag it. Do not deduct it automatically.

### When the location check fails

1. The person taps Send request and can add a note.
2. The system saves the time of the request as a provisional clock-in or clock-out.
3. The person carries on using the app as normal. The record says “Waiting for approval”.
4. The owner accepts, changes or rejects the time.

### Missed clock-outs

- Flag an open record 2 hours after the planned finish, never at midnight.
- Flag an unscheduled record after 12 hours.
- The person can still clock out late. Save the real time and keep the flag for review.
- If they start their next shift first, the old record stays incomplete and the new clock-in works normally.
- An incomplete record has no counted hours and can’t be approved until the owner adds a time.

### Flags

| Flag | When it appears |
| --- | --- |
| Late | Clock-in is more than 5 minutes after the start |
| Left early | Clock-out is before the planned finish |
| Finished late | Clock-out is more than 15 minutes after the planned finish |
| Absent | No clock-in by the planned finish |
| Missed clock-out | The time limit above has passed |
| Break not recorded | A break was planned but none was taken |
| Unscheduled | There was no planned shift |
| Location not confirmed | The location check failed and a request was sent |
| Early start | Clock-in is before the planned start. Show the extra minutes and ask the owner to choose Count or Don’t count. |

### Status of a record

| Status | Meaning | What can happen next |
| --- | --- | --- |
| Open | The person is working or on a break | Clock out, or become incomplete |
| Incomplete | A time is missing | Owner corrects it |
| Ready to approve | Both times are present | Owner approves or corrects it |
| Approved | Locked and included in exports | Owner reopens it with a reason |

## Hours and pay

Pay totals are gross amounts before tax, and only approved records count towards them.

### Counted hours

1. If the person clocked in early, start from the planned start unless the owner chooses to count the early time. Otherwise, start from the actual clock-in.
2. Stop at the actual clock-out, even if it is after the planned finish.
3. Take off recorded break time beyond the paid break minutes in the person’s pay type. Paid break minutes apply to the whole shift, not to each break.
4. Every early start needs the owner’s answer, Count or Don’t count, before that record can be approved.
5. An unscheduled record counts from clock-in to clock-out, less unpaid break time.
6. Use whole minutes, ignoring seconds. Do not round to the nearest 5 or 15 minutes.

### Pay by type

| Pay type kind | Calculation |
| --- | --- |
| Hourly | Approved counted hours × hourly rate |
| Fixed salary | Yearly salary ÷ 12 each month, whatever hours were worked |
| Salary + overtime | Yearly salary ÷ 12, plus approved overtime × overtime rate |

### Overtime

- Overtime is a week’s counted hours above contracted hours, Monday to Sunday.
- It can be approved once every record in that week is approved.
- Unapproved overtime is shown but never included in pay.
- Working fewer than the contracted hours does not reduce salary. Show the shortfall for information.
- In a monthly export, a week’s overtime belongs to the month containing that week’s Sunday.

### Changes and part months

- An hourly rate change can start on any day. Each shift uses the rate on the day it started.
- Contracted hours and overtime rates change on a Monday.
- Yearly salary and pay type change on the 1st of a month.
- If a pay type changes partway through a week, flag that week for the owner to enter any overtime.
- If a salaried person starts or leaves partway through a month, flag it. The owner enters the salary amount for that month.
- Round to the penny once, on each person’s total for each pay line.
- Paid break minutes can change from any day. Earlier shifts keep the old amount.

### Worked examples

| Case | What happened | Counted | Pay |
| --- | --- | --- | --- |
| Early in, late out | 9am–5pm at £12.75. In 8:52 (early time not counted), out 17:06, 30-minute break | 7h 36m | £96.90 |
| Late in | 9am–5pm at £14.50. In 9:12, out 17:00, 30-minute break | 7h 18m | £105.85 |
| Night shift | Friday 10pm–6am at £14.50. In 21:55 (early time not counted), out 06:00, 30-minute break | 7h 30m, all on Friday | £108.75 |
| Clocks go forward | Saturday 27 March 2027, 10pm–6am. On time, 30-minute break | 6h 30m | Rate × 6.5 |
| Manager overtime | 46 hours against 40 contracted, at £18 overtime | 6h overtime | £108.00 once approved |
| Manager salary | £32,000 a year | One month | £2,666.67 |
| Early start counted | 9am–5pm at £14.00. In 8:45 (owner chose Count), out 17:00, 30-minute unpaid break | 7h 45m | £108.50 |
| Paid break | 9am–5pm at £14.00. On time, 45-minute break, 30 paid break minutes | 7h 45m | £108.50 |

### Export

The export has one row per person: name, pay type, counted hours, approved overtime hours, rate or salary, overtime pay and total. If a rate changed during the period, use one row per rate. A second sheet lists every record with its times, breaks, location and corrections.

- A weekly export shows salaried people’s hours and overtime, but not their monthly salary.
- Before exporting, warn about anything still incomplete or not approved, and leave it out of the totals.

## Notifications, privacy and records

Staff get phone notifications about their own work. The owner sees everything that needs attention on Today.

| Event | Who is told |
| --- | --- |
| Week published | Each person with a shift that week |
| Published shift added, changed or removed | The person affected |
| Shift starts in 1 hour | The person on the shift |
| Still clocked in 15 minutes after the planned finish | The person on the shift |
| Request answered | The person who sent it |
| Attendance record corrected | The person whose record it is |

The app works fully if someone turns notifications off.

### Privacy

- Check location only when someone clocks in or out. Never track it in the background.
- Save whether the check passed and the distance from the workplace, not a history of where the person was.
- Explain this in the app before asking for location permission.
- Staff cannot see other people’s rota, hours or details. Pay is visible only in the admin panel.

### Records

- Staff, shifts that were worked, attendance, pay changes and approvals are never deleted from the screens.
- Every correction, approval, reopening and pay change saves who did it, when, the old value, the new value and any reason.
- Back up the data every day, and test restoring a backup before launch.

## Build order

Build 15 small steps. The owner tests and approves each one before the agent starts the next.

### How each step works

1. The agent builds only that step and checks it.
2. The agent stops and tells the owner how to open it, what to test, what was assumed and any known problems.
3. The owner runs the tests and replies “approved” or lists what is wrong.
4. The agent fixes problems within the same step and asks for another test.
5. The next step starts only after the owner says “approved”. Silence is not approval.
6. Before each handover, the agent repeats the tests from earlier steps to make sure nothing has broken.

Use a separate test copy with made-up staff. It should let the owner pretend it is another time or place, so night shifts and location checks can be tested quickly. The live copy must never have this ability.

If a rule depends on something built later, add the rule in that later step. New ideas go on a list for after version 1.

### Step 1: Owner login and settings

**Build:** admin login, forgot password, brand name, logo, brand colour and attendance settings.

- [ ] Sign in, sign out and reset the password
- [ ] A wrong password is refused
- [ ] Change the brand name and logo, and see them in the admin panel
- [ ] Pick a light and a dark brand colour, and see readable text in the preview for both
- [ ] **Step 1 approved**

### Step 2: Locations

**Build:** add, edit and deactivate locations, with a map point and clock-in distance.

- [ ] Add two locations and change one distance
- [ ] Deactivate a location and see that it is kept, not deleted
- [ ] **Step 2 approved**

### Step 3: Pay types and staff

**Build:** the three kinds of pay type, paid break minutes, staff records, location assignment and pay history.

- [ ] Create one pay type with unpaid breaks and one with 30 paid break minutes
- [ ] Add two hourly staff with different rates
- [ ] Add a manager on salary + overtime, with contracted hours and an overtime rate
- [ ] Change a rate from a future date and see both rates in the history
- [ ] **Step 3 approved**

### Step 4: Invites and staff login

**Build:** the staff app with invites, login and an empty home screen showing the brand name, logo and brand colour.

- [ ] Change the brand name, logo and colour in the admin panel, reopen the app and see all three update
- [ ] Invite yourself as a staff member, then sign in on a real phone
- [ ] The staff login is refused by the admin panel, and the admin login is refused by the app
- [ ] Deactivate the person and see their access end
- [ ] **Step 4 approved**

### Step 5: Build the rota

**Build:** the weekly view, draft shifts, night shifts, Off days, overlap warnings and copy last week.

- [ ] Add a day shift and a 10pm–6am shift, which shows “+1 day”
- [ ] Give someone overlapping shifts and see the warning
- [ ] Copy last week and check what was skipped
- [ ] **Step 5 approved**

### Step 6: Publish the rota

**Build:** publishing, and the 4-week calendar in the staff app.

- [ ] Before publishing, the app says “Not published yet”
- [ ] After publishing, the right shifts appear and other days are empty
- [ ] Change a published shift and see it update in the app
- [ ] **Step 6 approved**

### Step 7: Clock in and out

**Build:** the main button, location check, early clock-in limit and unscheduled clock-in.

- [ ] Clock in and out at the real workplace
- [ ] Clock-in is refused when you are too far away or too early
- [ ] With no internet, the app says nothing was recorded
- [ ] **Step 7 approved**

### Step 8: Breaks, night shifts and missed clock-outs

**Build:** breaks, shifts past midnight, clock changes and flags.

- [ ] Clock in 15 minutes before a shift and see the Early start flag
- [ ] Take two breaks in one shift
- [ ] Finish a night shift after midnight and see one record on the day it started
- [ ] Miss a clock-out, see the flag 2 hours after the planned finish, then clock in to the next shift
- [ ] **Step 8 approved**

### Step 9: Today screen

**Build:** who is working, on break, late, not arrived and due later, by location.

- [ ] Clock in and out on the phone and watch Today change
- [ ] A night shift from yesterday is still shown after midnight
- [ ] **Step 9 approved**

### Step 10: Requests

**Build:** staff requests, provisional times when the location check fails, and the owner’s answers.

- [ ] Report a forgotten clock-out and answer it from the admin panel
- [ ] Fail the location check, send a request and carry on with the shift
- [ ] **Step 10 approved**

### Step 11: Corrections and approval

**Build:** the Attendance screen, corrections with a reason, approving, reopening, and My hours.

- [ ] Answer one early start with Count and another with Don’t count, then approve both records
- [ ] Correct a time and see the original, the reason and who changed it
- [ ] An incomplete record cannot be approved
- [ ] Approve a week and see the status change in the app
- [ ] **Step 11 approved**

### Step 12: Hours, overtime and pay totals

**Build:** counted hours, weekly overtime approval and gross pay.

- [ ] All eight worked examples give the results shown under Hours and pay
- [ ] Approve part of the manager’s overtime and see only that part added to pay
- [ ] **Step 12 approved**

### Step 13: Export

**Build:** weekly and monthly spreadsheet exports, with warnings about anything left out.

- [ ] Export a month and match the totals to the screen
- [ ] Leave one record unapproved and see the warning
- [ ] Show the file to whoever runs payroll and confirm they can use it
- [ ] **Step 13 approved**

### Step 14: Notifications and backups

**Build:** every notification listed in this plan, plus daily backups.

- [ ] Publish a rota, change a shift and answer a request, and get each notification on the phone
- [ ] The agent restores a backup and shows that the data is complete
- [ ] **Step 14 approved**

### Step 15: One-week trial

**Build:** the live copy, set up for one real location. Keep the current way of recording hours running alongside it.

- [ ] Every test under Acceptance tests passes
- [ ] Compare the week’s hours with your current records and explain every difference
- [ ] **Step 15 approved: version 1 is live**

## Acceptance tests

Version 1 is ready when every test below passes.

### Access

- [ ] A staff login is refused by the admin panel, and an admin login is refused by the staff app
- [ ] A staff member cannot open another person’s rota or hours by any route
- [ ] A deactivated person loses access immediately and their past hours remain
- [ ] A used or expired invite is refused

### Rota

- [ ] A draft shift is not visible in the staff app, and its week says “Not published yet”
- [ ] A person with no shifts in a published week sees empty days
- [ ] A change to a published shift reaches the app and notifies only the person affected
- [ ] Overlapping shifts at two locations show a warning
- [ ] Copy last week skips inactive staff and lists what it skipped

### Clocking

- [ ] Clock-in works inside the allowed distance and is refused outside it
- [ ] Clock-in is refused 16 minutes before a shift and accepted 15 minutes before
- [ ] Clock-in 5 minutes after the start is not late; 6 minutes after is late
- [ ] Two quick taps create one clock-in
- [ ] Changing the phone’s clock does not change the recorded time
- [ ] With no internet, nothing is recorded and the person is told so
- [ ] A failed location check can be sent as a request, and the person can still clock out later

### Night shifts and missed clock-outs

- [ ] A 10pm–6am shift stays on Today after midnight and is not flagged at midnight
- [ ] A Sunday night shift counts entirely in the week that includes that Sunday
- [ ] A night shift on the last day of a month counts entirely in that month
- [ ] A 10pm–6am shift is 7 hours when the clocks go forward and 9 hours when they go back, before breaks
- [ ] A missed clock-out is flagged 2 hours after the planned finish and does not block the next clock-in

### Approval and pay

- [ ] An early start is flagged, and its record cannot be approved until the owner answers it
- [ ] Paid break minutes count towards hours, and extra break time does not
- [ ] All eight worked examples give the results shown
- [ ] An incomplete record cannot be approved
- [ ] A correction needs a reason and shows the original time
- [ ] Overtime is left out of pay until approved, and part of it can be approved
- [ ] A rate change does not alter pay for earlier shifts
- [ ] The export total matches the approved records on screen and lists what was left out

## After version 1

Add these one at a time, in this order. Do not build them early.

1. **Staff website:** managers use their existing staff login. Permissions for rota and attendance are switched on per person and limited to chosen locations. Managers can’t approve or correct their own hours, change pay or give permissions.
2. **Pay permissions:** View pay and Export payroll, switched on separately.
3. **Holiday and sick leave**
4. **Shift swaps and availability**
5. **Daily and per-shift pay**
6. **Payslips and full payroll**
7. **Documents and contracts**

## Assumptions to confirm

The owner should confirm these before the step shown. If there is no answer, use the assumption and record it.

| Assumption | Confirm before |
| --- | --- |
| The business is in the UK, using pounds and UK time | Step 1 |
| Staff sign in with their email address | Step 4 |
| Everyone has a phone they can use for work | Step 4 |
| Overtime is worked out weekly, not monthly | Step 12 |
| Records are kept for as long as the business’s accountant advises | Step 15 |

Version 1 does not check minimum wage, rest breaks or working-time limits. The owner should check the early-arrival, break and overtime rules with their accountant or an employment adviser before using the totals to pay people.
