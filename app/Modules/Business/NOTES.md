# Business

## What it does

The owner signs in to the admin panel and sets the brand, attendance settings and work locations.

## How it works

1. `php artisan owner:create` creates the only owner login. There is no public sign-up.
2. One `business_settings` row holds everything. Until it is saved, `BusinessSetting::current()` returns the starting values.
3. The brand name and logo are shared with every admin page, including login, by `HandleInertiaRequests`.

## Rules

- Attendance settings are stored in minutes: late after 5, earliest clock-in 15, missed clock-out 120.
- The brand colour is a six-digit code such as `#1d4ed8`. Text on it is black or white, whichever has more contrast.
- Logos are PNG, JPG or WebP, up to 1 MB. A new logo replaces the old file, and the owner can remove it.
- The currency starts as GBP and can be changed. It only changes how amounts are labelled; nothing is converted.
- The timezone is Laravel's `config('app.timezone')`, not a setting on this screen.
- A location has a name, address, point on the map and clock-in distance (starts at 100 metres, 10 to 5,000 allowed).
- Locations are deactivated, never deleted, and can be activated again.

## Files

- BusinessSettingsController.php: the brand and attendance settings screen
- LocationsController.php: the locations screen
- TestTools.php, TestToolsController.php: pretend another time or place on a test copy
- Models: BusinessSetting, Location
- Currency list: app/Enums/Currency.php
- Pages: resources/js/pages/business/settings.tsx, resources/js/pages/business/locations.tsx
- Owner's own email and password: app/Http/Controllers/Settings (from the starter kit)
- Owner creation: routes/console.php
- Tests: tests/Feature/BusinessTest.php, tests/Feature/Auth, tests/Feature/Settings

## Works with

- Rota: a location with future shifts can't be deactivated, and the message lists them. Nor can one with someone clocked in.
- Staff are assigned to locations.
- Attendance reads the three attendance settings.
- The staff app reads the brand name, logo and colour.

## Test tools

- On by default when `APP_ENV=local`. On another test copy, set `TEST_TOOLS=true`. They are always off in production.
- Pretend time moves the server's clock for every admin page and app request. Logins keep the real time.
- Pretend place replaces where every phone says it is.

## Decisions

- Only two-decimal currencies are offered, because money is stored in hundredths.
- The map uses Leaflet with OpenStreetMap, approved by the owner. It needs no API key.
- SVG logos are refused because they can contain scripts.
- The brand colour is not used in the admin panel, only in the preview: the plan gives it to the staff app.
- Links use normal text with a brand-colour underline, so a light brand colour stays readable.
- The password confirmation page stays because Laravel Fortify always registers its route.
