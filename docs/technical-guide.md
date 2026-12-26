# Staff, rota and attendance: technical guide

26 Dec 2026 · @Irfan

Build one Laravel project, divided into five modules, using Laravel’s own features wherever they exist. The build plan says what to build; this guide says how.

## Stack

| Part | Choice |
| --- | --- |
| Backend | Latest stable Laravel (version 13 at the time of writing) |
| Admin panel | Inertia with React and TypeScript |
| Styling | Tailwind and shadcn/ui |
| Starting point | [Laravel’s official React starter kit](https://laravel.com/starter-kits), which includes all of the above plus login and password reset |
| Staff app, later | React Native with Expo, in its own repo |

Use React rather than Vue, because the staff app will also use React.

Turn off the starter kit’s public registration. Remove any starter pages the project doesn’t use.

## Design pattern

The pattern is a **modular monolith**: one app, one database and one deployment, with the code grouped by business area.

1. **Controller:** checks the input, calls the service or model, returns the page. Keep it thin.
2. **Service:** holds the module’s business rules, such as overlaps or overtime. One per module, and only when there are real rules.
3. **Model:** holds the data, relationships and simple questions about itself, such as “is this shift overnight?”

Simple add, edit and list screens go straight from controller to model. Do not add repositories, interfaces, action classes or data-transfer classes.

## Modules

| Module | Covers | Main models | Plan steps |
| --- | --- | --- | --- |
| Business | Settings, brand name, logo and colour, locations | BusinessSetting, Location | 1–2 |
| Staff | Staff, pay types, pay history, invites | Staff, PayType, PayRate | 3–4 |
| Rota | Shifts, Off days, publishing | Shift, RotaWeek | 5–6 |
| Attendance | Clocking, breaks, flags, Today, requests, approval | AttendanceRecord, AttendanceBreak, StaffRequest | 7–11 |
| Pay | Counted hours, overtime, totals, export | OvertimeApproval | 12–13 |

A module can read any model. To change another module’s data, it calls that module’s service.

## Folder structure

```text
app/
  Models/                  all models, in Laravel's normal place
  Modules/
    Rota/
      NOTES.md             how this module works
      RotaController.php
      RotaService.php      only if the module has real rules
    Staff/
    Attendance/
    ...
resources/js/
  pages/rota/index.tsx     the screens for each module
  components/ui/           shadcn components
routes/web.php             all admin routes, grouped by module
tests/Feature/RotaTest.php one test file per module to start with
.ai/guidelines/project.md  project rules for AI
```

Models, migrations, routes and tests stay in Laravel’s usual places. That way its built-in commands work without extra setup, and any Laravel developer knows where to look.

Keep each module folder flat. Add subfolders only when it grows past about 10 files.

## Coding rules

### Fewer files

1. Before coding, list the files to add or change, with a reason for each new one.
2. Extend an existing file first. Create a new one only when the code has a clearly different job, is used in several places, or the file has become hard to read.
3. A small feature should touch about 5 files or fewer. If it needs more than 8, stop and explain why before continuing.
4. Don’t change unrelated code or reformat files along the way.
5. Generated files, such as shadcn components and lock files, don’t count towards the limit.

### Built-in first

Check Laravel, then the packages already installed, before writing anything new. Ask before adding a package.

| Need | Use |
| --- | --- |
| Owner login and password reset | The starter kit’s login |
| Staff login for the app | Laravel Sanctum tokens, on the separate Staff model |
| Checking input | `$request->validate()` in the controller; a form request class only if the rules are long or reused |
| Fixed lists, such as pay kinds and statuses | PHP enums |
| Dates, night shifts and clock changes | Laravel’s date tools (Carbon) |
| Reminders and missed clock-out checks | Laravel’s scheduler and queues |
| Messages to staff | Laravel notifications |
| Forms and page data | Inertia’s own form and page tools |
| Buttons, tables, dialogs, calendar | shadcn/ui |

### Readable code

- Use the same words as the build plan: `shift`, `countedMinutes`, `paidBreakMinutes`.
- Write short methods that do one thing, with names that explain them.
- Prefer clear code to clever code. Comment on why, not what.
- Keep each business rule in one place. Pages and controllers never recalculate hours or pay.

### Rules that protect the data

- Store times in UTC and show them in UK time. Store money in pence and durations in minutes.
- Keep owner accounts and staff accounts in separate tables. Staff API routes must accept staff tokens only, never an admin session.
- Save corrections, approvals and pay changes in one shared change log.
- Test every rule about time, pay or access, using the build plan’s worked examples.

## Notes for AI and developers

Each module has one `NOTES.md` that explains the whole module in about a page. Read it before working there, and update it in the same change.

### What goes in NOTES.md

```text
# Rota

## What it does
The owner plans shifts and publishes them week by week, per location.

## How it works
1. New shifts are drafts.
2. Publishing a week makes them visible to staff.

## Rules
- A shift belongs to the day it starts, even if it ends the next day.
- Overlaps show a warning but can still be saved.

## Files
- RotaController.php: rota screen and shift actions
- RotaService.php: overlaps, copy last week, publishing
- Models: Shift, RotaWeek
- Page: resources/js/pages/rota/index.tsx
- Tests: tests/Feature/RotaTest.php

## Works with
- Attendance: a shift can't be edited after clock-in.

## Decisions
- Why something unusual was done, in one line each.
```

Describe how the module works now. Git already keeps the history, so don’t add a change log.

### Project rules for AI

Install [Laravel Boost](https://laravel.com/docs/boost), Laravel’s official tool for AI coding. It gives the agent guidance and documentation search for the installed versions. It also includes your own rules from `.ai/guidelines`, so put this in `.ai/guidelines/project.md`:

```text
# Project rules

Before coding
- Read the current step in the build plan. Work on that step only.
- Read NOTES.md in every module you will touch.
- Look for existing code or a Laravel feature that already does the job.
- List the files you will add or change. Over 8: stop and explain why.

While coding
- Follow the technical guide. Keep code simple and readable.
- No new package without approval.
- No repositories, interfaces, action classes or data-transfer classes.

Before finishing
- Run the tests.
- Update NOTES.md if behaviour, rules or files changed.
- Report: files changed, what to test, assumptions, known problems.
- Stop and wait for the owner to say "approved".
```

Save the build plan and this guide in the repo’s `docs` folder, so the agent can always read them.

## Mobile app

Use a **separate repo** for the staff app, and don’t create it yet.

A branch is for changes that will be merged back. The app never would be, so the two would drift apart. The app also has its own tools, tests and app store releases.

### When it starts

- Use React Native with Expo, for iPhone and Android.
- Laravel keeps all the rules. The app shows information and sends actions, and never calculates hours or pay itself.
- Add the app’s routes in `routes/api.php` when the app needs them, not before. They use the same module services as the admin panel.
- List each module’s app routes in its `NOTES.md`, so the mobile developer or agent knows what is available.
- Installed apps update slowly, so don’t remove or rename anything an older version still uses.
- Load the brand name, logo and colour from Laravel when the app opens, and remember the last ones used. Set the colour in one theme file, never inside individual screens.

### Order of work

Some build plan steps can only be tested with the staff app. Work in this order:

1. **Now, admin panel only:** steps 1, 2, 3 and 5
2. **Then create the mobile repo:** step 4, staff invites and login
3. **Then both together:** steps 6 to 15, in order

### Decide before step 4

Each business has its own copy of the system, so the app must know which one to connect to. The simplest choice is one app for every business, with the invite link telling it where to connect. The alternative is a separate app store listing for each business, which means more work for every release.
