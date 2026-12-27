# Attendance

## What it does

Staff clock in and out and take breaks from the app. The owner sees planned times beside actual times, with anything unusual flagged. The system never makes up a missing time.

Every admin screen shows one location. “The owner” below also means a manager of that location, but a manager can't add, change, approve, reopen or move their own record, or answer their own request. Approving several skips theirs. “A setting” below means that location's own setting.

## How it works

1. The app's Home screen asks `GET /api/home` what to show. `situation` is `ready`, `too_early`, `working`, `on_break`, `finished` or `no_shift`.
2. The app sends its position with each clock-in and clock-out. The server checks the distance and uses its own clock.
3. Every action answers with the new Home screen.
4. Flags and statuses are worked out from the saved times each time, never stored. Correcting a time clears its flag.

## Rules

- A shift can be started from 15 minutes before it (a setting) until its planned finish. Only published shifts at active locations count.
- When shifts overlap, the one at the nearest location is used.
- Covering: someone with a shift to start who is clearly at another of their locations is recorded there. The record has no shift, so it is Unscheduled. Their own shift stays unstarted.
- Someone with several locations can choose one on Home. It starts on the location of their next shift. Choosing shows only that location's shifts, and clocks in there or not at all. If they don't choose, the server goes by where they are, as above.
- A shift later today stops clocking in without a shift only at its own location, once a location is chosen.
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

### Statuses

- Open: working or on a break. Incomplete: a time is missing. Ready to approve: both times are present.
- Approved: locked and counted. By the owner, or automatically (see below). The owner reopens it with a reason. Rejected: kept, never counted.

### Automatic approval

- Off until the owner turns it on in Location settings. It happens when someone clocks out, in any way.
- Only for a planned shift with no flags and no waiting request.
- A manager's own hours always wait, at every location, unless the owner ticked "Approve their own hours automatically" for them on the Managers page.
- An early clock-in within the allowed time (a setting) is approved as Don't count, so hours start at the planned start. The owner can reopen the record to count it. If the owner already answered, that answer stays.
- Records already waiting, and ones the owner corrects or reopens, still need the owner.

### Corrections and approval

- Every correction, added record and reopening needs a reason. The change log keeps the old and new values, in UTC.
- A record can be approved when it is finished, every break has an end, any early start is answered and any location request is answered.
- Records with an open flag can't be approved from the list. The owner opens them and approves them there.
- Changing the clock-in asks the early start question again.
- Nothing in a finalised payroll can be corrected, added, approved, reopened or moved. The owner undoes the finalising first, in Hours and pay.
- A record can't overlap another one for the same person, or be in the future. One still open counts as lasting until now. After a forgotten clock-out only its clock-in counts, so later records can be added.
- Records that overlap anyway, after a late clock-out, can't be approved until one is corrected.
- A correction or approval is refused if the times, breaks or early start answer changed since the page was opened. Approving several leaves those out. The page sends back the `version` it was given.
- An added record is at the open location, and the person must be assigned there.
- A record at the wrong location can be moved to another of the person's active locations, with a reason, before it is approved. It loses its shift, which belongs to the old location, so it becomes Unscheduled. Its waiting requests move too.

### My hours

- One week of the person's own records, with counted hours, early start answers and corrections. No pay.

### Requests

- Staff report a forgotten clock-in or clock-out, a wrong break or something else, with the day, the correct time and a message.
- When the location check fails, they can send the clock-in or clock-out as a request. The time is saved at once and marked provisional, and they carry on as normal.
- Accepting a time request changes the record. If the owner changes the time first, the request says Changed.
- Accepting a break or other request changes nothing by itself. The owner corrects the record.
- Rejecting a provisional clock-out leaves the record incomplete. Rejecting a provisional clock-in rejects the whole record: it is kept, never counts, and the shift is free again.
- A forgotten clock-in with no record makes one for that day's shift.
- A request belongs to the location of its record or that day's shift. If it could be about several, each of them sees it until one answers.

### Today

- The first screen after login. It refreshes every 30 seconds.
- Working and On break: open records, including last night's shifts that are still running.
- Late: more than 5 minutes past the start (a setting) with no clock-in, while the shift is still running.
- Not arrived: a shift that finished today with no clock-in.
- Due later: everything else today with no clock-in yet.
- To check: every flagged record that is finished or incomplete, oldest first. Absences are only in Attendance.

### Kiosk

- Kiosk mode turns the staff app on a shared tablet into a PIN screen for one location. There is no web version.
- Someone with "Can use kiosk mode" (ticked by the owner on their staff page) and a PIN signs in to the app on the tablet and turns it on, for one of their own active locations.
- The tablet stays signed in as that person. A `kiosks` row belongs to that sign-in, so signing it out ends the kiosk too: after deactivating them, a password reset, or taking the permission away.
- Only that person's PIN turns kiosk mode off. If they forget it, the owner creates a new one.
- Turning it on forgets that sign-in's notification address, so nobody's own notifications appear on the tablet.
- The app hides everything else while the mode is on. It can't stop someone leaving the app: use Guided Access (iPad) or screen pinning (Android).
- The PIN alone says who is clocking in. It is sent with every request. Ten wrong PINs, for clocking or for turning it off, lock that tablet for five minutes.
- The clocking rules are the same as in the app, as if the person chose the tablet's location and is standing there. A shift elsewhere doesn't stop them.
- Every clock-in, clock-out and break needs a photo, unless the owner turns kiosk photos off in that location's settings. Then a photo from an older app is ignored. Checking a PIN without doing anything saves none.
- Photos are private files that only the owner can open, on the record. Finalising payroll deletes them. `photos:delete-old` runs every day and deletes any older than 90 days, finalised or not. They are never in backups.

## Notifications

- `reminders:send` runs every minute. It reminds people an hour before a published shift, and 15 minutes after the planned finish if they are still clocked in.
- Each reminder is sent once. A new or changed shift that starts within the hour gets no extra reminder.
- Answering a request tells the person who sent it. The owner's own correction or added record tells the person it belongs to.

## Files

- ReminderService.php: finds who to remind
- ClockAppController.php: Home, clock in and clock out for the app
- ClockService.php: the rules for the app
- AttendanceController.php: the owner's Today and Attendance screens
- AttendanceService.php: everything shown, including flags, statuses, Today, the list and My hours
- RecordsController.php, RecordService.php: correcting, approving, reopening and adding records
- HoursAppController.php: My hours in the app
- KioskController.php, KioskService.php: kiosk mode in the app, and its photos
- app/Enums: AttendanceFlag, RecordStatus, KioskAction, ClockMethod
- Models: AttendanceRecord, AttendanceBreak, StaffRequest, Kiosk, AttendancePhoto
- Pages: resources/js/pages/attendance (today, index, record, create)
- Tests: tests/Feature/ClockTest.php (app), tests/Feature/AttendanceTest.php (owner), tests/Feature/RequestTest.php, tests/Feature/RecordTest.php, tests/Feature/KioskTest.php
- RequestAppController.php, RequestsController.php, RequestService.php: staff requests and the owner's answers

## App routes

- `GET /api/home`: `location_id` if they chose one
- `POST /api/clock-in`: `latitude`, `longitude`, `accuracy`, `without_shift`, `location_id` if they chose one
- `POST /api/clock-out`: `latitude`, `longitude`, `accuracy`
- `POST /api/break/start` and `POST /api/break/end`: no input
- `GET /api/hours`: `week` (any day in it, or empty for this week). `locations` has the hours and overtime of each location worked at that week
- `GET /api/requests`, `POST /api/requests`: `type`, `day`, `time`, `message`
- `POST /api/requests/location`: `action` (`clock-in` or `clock-out`), the position if known, `without_shift`, `location_id`, `message`
- `GET /api/kiosk`: whether they can use kiosk mode, their locations with `needs_photo` for each, and one `needs_photo` for older apps, true if any of them takes photos
- `POST /api/kiosk/on`: `location_id`. `POST /api/kiosk/off`: `pin`
- `POST /api/kiosk/pin`: `pin`. `POST /api/kiosk/clock`: `pin`, `action`, `without_shift`, `photo` (a JPEG as base64). Both answer with the person's name, `needs_photo` and Home. `photo` is only needed when `needs_photo` is true
- A refusal is a 422 whose error key says why: `too_early`, `too_far`, `inaccurate`, `no_shift` or `location_id` (choose a location).

## Adding another way to clock in

ClockService has the rules for every way: which shift, double taps, the clock-in distance, flags and automatic approval. A new way only finds out who the person is and where they are, then calls it.

1. Add a case to `ClockMethod`. It is saved on the record as `clocked_in_with` and `clocked_out_with`, and shown on the record's page.
2. Add its own controller, and a service only if it has real rules. KioskService is the example to copy.
3. Work out the person and the position, then call `clockIn()`, `clockOut()`, `startBreak()` or `endBreak()`. Something fixed at a location uses that location's position, as the kiosk does.

What each planned way still needs:

- NFC card or tag: a table of cards, each belonging to one person, and what reads them (the kiosk tablet, or a tag on the wall read by the person's phone). A lost card must be easy to turn off.
- Fingerprint or face device: a table of devices, each with a location and its own secret key, and each device's number for a person. Devices send clock-ins late after losing internet, so ClockService must accept the device's time and ignore repeats. Keep fingerprints and faces on the device, never here.
- Web browser: staff sign-in on the web, and a decision about location, because a computer often doesn't know where it is.

## Works with

- Rota: a shift with a record can't be edited or removed.
- Staff and Business: a person who is clocked in, or a location with someone clocked in, can't be deactivated.

## Decisions

- Covering needs no confirmation, because installed apps can't ask for one. If the phone could still be at the shift's location, it doesn't happen.
- Records from before `ClockMethod` was added show “Not known”.
- Four services because there are four jobs: ClockService (the app's clock), RequestService, RecordService (owner changes) and AttendanceService (reading).
- An early start of even one minute needs an answer, unless automatic approval answers it.
- Changing the late or missed clock-out setting also changes the flags on older records.
- Without a shift there is no planned finish, so an unscheduled record must be clocked out before starting a shift.
- `is_open` is true or empty, never false, so the unique index allows one open record per person.
- Someone with a shift later today, or within 2 hours, can't clock in without a shift. Otherwise the 15-minute limit could be avoided. The owner can add an extra shift instead.
- Only the distance is saved, never where the phone was.
- A phone unsure of its place by more than 100 metres, or the clock-in distance if larger, is asked to try again.
- The kiosk is a screen in the staff app, signed in as the person who turned it on. Each clock-in is checked with the PIN of the person clocking in.
