# Project rules

Before coding

- Read the current step in the build plan (docs/build-plan.md). Work on that step only.
- Read NOTES.md in every module you will touch.
- Look for existing code or a Laravel feature that already does the job.
- List the files you will add or change. Over 8: stop and explain why.

While coding

- Follow the technical guide (docs/technical-guide.md). Keep code simple and readable.
- No new package without approval.
- No repositories, interfaces, action classes or data-transfer classes.

Before finishing

- Run the tests.
- Update NOTES.md if behaviour, rules or files changed.
- Report: files changed, what to test, assumptions, known problems.
- Stop and wait for the owner to say "approved".

Owner decisions that replace the docs
- Currency: starts as pounds but is a setting. Use BusinessSetting::current()->currency, never a fixed "£".
- Timezone: show times in config('app.timezone'), never a fixed "UK time".
- Saving times: config('app.timezone') is Europe/London, and Eloquent saves in that timezone by default. Rota and attendance times must be converted and saved in UTC, or the repeated hour in autumn is ambiguous.
- Pay: amounts are on the pay type, never on the person. A person only has a pay type from a day.
- Early starts: with automatic approval on, an early clock-in within the allowed time is approved without counting the early minutes.
- Pay type changes: someone can change pay type on any day. The owner enters the salary for a month where it changes partway.
