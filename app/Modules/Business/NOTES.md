# Business

## What it does

The owner signs in to the admin panel and sets the brand, the work locations and who manages them. Each location has its own settings.

## How it works

1. `php artisan owner:create` creates the only owner login. The owner adds managers. There is no public sign-up.
2. One `business_settings` row holds what is the same everywhere: the brand. Until it is saved, `BusinessSetting::current()` returns the starting values. `php artisan db:seed` saves them on a new copy, and never changes settings that are already saved.
3. The brand name and logo are shared with every admin page, including login, by `HandleInertiaRequests`.
4. The sun or moon button at the top right of every admin page switches between light, dark and same as the device. The choice is kept in that browser, not in the database.
5. Every admin page, including login, is under `/admin`, and `/` goes there. Pages staff open from an email are outside it, because the staff app reads the invite link.
6. Each location is managed on its own, under `/admin/locations/{location}`: Today, Rota, Attendance, Hours and pay, Pay types, History and Location settings. The address says which one, so two tabs can have different locations open.
7. After login, `/admin` opens the only active location someone can open, or asks which one when there are several. The menu's switcher changes location, and is hidden with only one.
8. The menu has the open location's pages first, then Whole business (Staff, Managers and Locations), with Settings at the bottom. A manager sees only Staff there, and only their own profile in Settings.

## Managers

- A manager is an admin login the owner adds on the Managers page, with one or more locations. They get an email to choose a password. The invite works once and expires after 7 days. Correcting the email before they join stops it, so a new one must be sent.
- They run their locations like the owner does: rota, attendance, requests, settings and history. Any other location, or an inactive one, is "not found".
- "Can manage pay" adds Hours and pay, Pay types and changing people's pay. Without it, no pay is shown or sent to the page.
- Only the owner can change the brand, add or deactivate locations, add managers, and deactivate or reactivate staff.
- Nobody but the owner can change their own hours or pay. A manager who also works shifts is linked to their staff record, by the owner or by having the same email. A location's automatic approval leaves their own hours out, unless "Approve their own hours automatically" is ticked for them.
- Taking away every location ends their access straight away. The login stays, so the change log still has their name.

## Rules

- Each location has its own attendance settings. The minutes start as: late after 5, earliest clock-in 15, missed clock-out 120.
- Automatic approval starts off and kiosk photos start on. Attendance's NOTES.md says what they do.
- The brand colour is a six-digit code such as `#1d4ed8`. Text on it is black or white, whichever has more contrast.
- Logos are PNG, JPG or WebP, up to 1 MB. A new logo replaces the old file, and the owner can remove it.
- Each location has its own currency. It starts as GBP and can be changed in its settings. It only changes how amounts are labelled; nothing is converted.
- The timezone is Laravel's `config('app.timezone')`, not a setting on this screen.
- A location has a name, address, point on the map and clock-in distance (starts at 100 metres, 10 to 5,000 allowed).
- Locations are deactivated, never deleted, and can be activated again. Deactivating one names the staff who work at no other active location.
- A location's History page shows who changed it or its rota, or finalised its payroll, newest first, up to 200 changes.

## Files

- BusinessSettingsController.php: the brand screen
- LocationsController.php: the locations screen, choosing one after login, and each location's settings and history
- ManagersController.php, ManagerService.php: the Managers page, and the page an invite opens
- BackupService.php: backs up and restores, used by the commands in app/Console/Commands
- TestTools.php, TestToolsController.php: pretend another time or place on a test copy
- Models: BusinessSetting, Location, and User for admin logins
- What each login can do: `configureAccess()` in app/Providers/AppServiceProvider.php, used in routes/web.php
- Currency list: app/Enums/Currency.php
- Pages: resources/js/pages/business (settings, managers, locations, choose-location, location-settings, location-history)
- Menu: resources/js/components/app-sidebar.tsx and location-switcher.tsx
- Shared card layouts: section-card.tsx and summary-cards.tsx in resources/js/components
- Light and dark switch: resources/js/components/appearance-menu.tsx
- Someone's own admin email and password: app/Http/Controllers/Settings (from the starter kit)
- Owner creation: routes/console.php
- Tests: tests/Feature/BusinessTest.php, tests/Feature/ManagerTest.php, tests/Feature/BackupTest.php, tests/Feature/Auth, tests/Feature/Settings

## Works with

- Rota: a location with future shifts, or a published one running now that nobody has clocked in to, can't be deactivated, and the message lists them. Nor can one with someone clocked in.
- Staff are assigned to locations.
- Rota and Attendance work inside one location and read its settings.
- The staff app reads the brand name, logo and colour.

## Test tools

- On by default when `APP_ENV=local`. On another test copy, set `TEST_TOOLS=true`. They are always off in production.
- Pretend time moves the server's clock for every admin page and app request. Logins keep the real time.
- Notifications are also written to storage/logs/laravel.log, so they can be checked without a phone.
- Pretend place replaces where every phone says it is.
- `php artisan db:seed DemoSeeder` adds made-up locations, staff, rota, attendance and requests around today's date, and prints each person's kiosk PIN. It keeps what is already there, adds the data only once, and refuses in production. Everything is in database/seeders/DemoSeeder.php, tested in tests/Feature/SeederTest.php.

## Backups

- `php artisan backup:create` runs every day at 3:30am. It puts the database and uploaded files in one zip and keeps the newest 30.
- Backups go to the disk named in `BACKUP_DISK`. The starting value, `local`, is on the same server, so the live copy needs another disk.
- To restore: `php artisan down`, `php artisan backup:restore`, `php artisan migrate`, `php artisan up`. The data being replaced is backed up first.
- SQLite runs in WAL mode, so the live database has `-wal` and `-shm` files beside it. Copy it with the backup command, never by hand.
- A restore also brings back old logins. Check that anyone whose access ended since the backup is still inactive.
- This works with SQLite only. On another database, use its own backup tool.

## Decisions

- Every SQLite transaction takes its turn from the start (`IMMEDIATE` in config/database.php). Otherwise two that both read first fail with "database is locked" when they save.
- Hiding a button is only for looks. The gates on the routes, and checks in the controllers, are what refuse.
- A new admin route must go in the owner group, the staff group or the location group in routes/web.php, so it gets the right check.
- A shift, record, photo or request opened under another location's address is not found.
- `BusinessSetting::current()` is read once in each request or job (a scoped binding in AppServiceProvider), and again after it is saved.
- Only two-decimal currencies are offered, because money is stored in hundredths.
- The map uses Leaflet with OpenStreetMap, approved by the owner. It needs no API key.
- The place search uses OpenStreetMap's free Nominatim service, straight from the browser. Its rules forbid searching on every key press, so it waits for Search or Enter.
- SVG logos are refused because they can contain scripts.
- The brand colour is not used in the admin panel, only in the preview: the plan gives it to the staff app.
- Links use normal text with a brand-colour underline, so a light brand colour stays readable.
- The password confirmation page stays because Laravel Fortify always registers its route.
