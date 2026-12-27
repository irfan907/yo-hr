# Business

## What it does

The owner signs in to the admin panel and sets the brand, the work locations and each location's own settings.

## How it works

1. `php artisan owner:create` creates the only owner login. There is no public sign-up.
2. One `business_settings` row holds what is the same everywhere: the brand and the currency. Until it is saved, `BusinessSetting::current()` returns the starting values. `php artisan db:seed` saves them on a new copy, and never changes settings that are already saved.
3. The brand name and logo are shared with every admin page, including login, by `HandleInertiaRequests`.
4. The sun or moon button at the top right of every admin page switches between light, dark and same as the device. The choice is kept in that browser, not in the database.
5. Every admin page, including login, is under `/admin`, and `/` goes there. Pages staff open from an email are outside it, because the staff app reads the invite link.
6. Each location is managed on its own, under `/admin/locations/{location}`: Today, Rota, Attendance, History and Location settings. The address says which one, so two tabs can have different locations open.
7. After login, `/admin` opens the only active location, or asks which one when there are several. The menu's switcher changes location, and is hidden with only one.
8. The menu has the open location's pages first, then Whole business (Hours and pay, Staff, Locations, Pay types), with Settings at the bottom.

## Rules

- Each location has its own attendance settings. The minutes start as: late after 5, earliest clock-in 15, missed clock-out 120.
- Automatic approval starts off and kiosk photos start on. Attendance's NOTES.md says what they do.
- The brand colour is a six-digit code such as `#1d4ed8`. Text on it is black or white, whichever has more contrast.
- Logos are PNG, JPG or WebP, up to 1 MB. A new logo replaces the old file, and the owner can remove it.
- The currency starts as GBP and can be changed. It only changes how amounts are labelled; nothing is converted.
- The timezone is Laravel's `config('app.timezone')`, not a setting on this screen.
- A location has a name, address, point on the map and clock-in distance (starts at 100 metres, 10 to 5,000 allowed).
- Locations are deactivated, never deleted, and can be activated again. Deactivating one names the staff who work at no other active location.
- A location's History page shows who changed it or its rota, newest first, up to 200 changes.

## Files

- BusinessSettingsController.php: the brand and currency screen
- LocationsController.php: the locations screen, choosing one after login, and each location's settings and history
- BackupService.php: backs up and restores, used by the commands in app/Console/Commands
- TestTools.php, TestToolsController.php: pretend another time or place on a test copy
- Models: BusinessSetting, Location
- Currency list: app/Enums/Currency.php
- Pages: resources/js/pages/business (settings, locations, choose-location, location-settings, location-history)
- Menu: resources/js/components/app-sidebar.tsx and location-switcher.tsx
- Shared card layouts: section-card.tsx and summary-cards.tsx in resources/js/components
- Light and dark switch: resources/js/components/appearance-menu.tsx
- Owner's own email and password: app/Http/Controllers/Settings (from the starter kit)
- Owner creation: routes/console.php
- Tests: tests/Feature/BusinessTest.php, tests/Feature/BackupTest.php, tests/Feature/Auth, tests/Feature/Settings

## Works with

- Rota: a location with future shifts can't be deactivated, and the message lists them. Nor can one with someone clocked in.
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
- A restore also brings back old logins. Check that anyone whose access ended since the backup is still inactive.
- This works with SQLite only. On another database, use its own backup tool.

## Decisions

- A shift, record, photo or request opened under another location's address is not found.
- Currency stays for the whole business until payroll is separate for each location.
- `BusinessSetting::current()` is read once in each request or job (a scoped binding in AppServiceProvider), and again after it is saved.
- Only two-decimal currencies are offered, because money is stored in hundredths.
- The map uses Leaflet with OpenStreetMap, approved by the owner. It needs no API key.
- The place search uses OpenStreetMap's free Nominatim service, straight from the browser. Its rules forbid searching on every key press, so it waits for Search or Enter.
- SVG logos are refused because they can contain scripts.
- The brand colour is not used in the admin panel, only in the preview: the plan gives it to the staff app.
- Links use normal text with a brand-colour underline, so a light brand colour stays readable.
- The password confirmation page stays because Laravel Fortify always registers its route.
