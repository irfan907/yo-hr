<?php

use App\Models\ChangeLog;
use App\Models\Staff;
use App\Modules\Business\BackupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    // A real file of its own, because the other tests' database is only in memory.
    $this->database = sys_get_temp_dir().'/restore-test-'.uniqid().'.sqlite';
    File::put($this->database, '');
    config(['database.connections.copy' => [...config('database.connections.sqlite'), 'database' => $this->database]]);
    $this->normalConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('copy');
    $this->artisan('migrate', ['--force' => true]);
});

afterEach(function () {
    DB::purge('copy');
    DB::setDefaultConnection($this->normalConnection);
    File::delete($this->database);
});

/** @return array<string, mixed> every row of every table */
function allRows(): array
{
    return collect(DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name"))
        ->mapWithKeys(fn ($table) => [$table->name => DB::table($table->name)->get()->map(fn ($row) => (array) $row)->all()])
        ->all();
}

test('a restored backup has every row and file', function () {
    $sam = makeStaff();
    ChangeLog::record(makeRecord(makeShift($sam), '2026-12-29 09:00', '2026-12-29 17:00', [['2026-12-29 12:00', '2026-12-29 12:30']]), 'record approved', null, null, null);
    Storage::disk('public')->put('logos/logo.png', 'picture');
    $before = allRows();
    $this->artisan('backup:create')->assertSuccessful();
    [$name] = app(BackupService::class)->all();

    makeStaff('Added Later');
    DB::table('attendance_records')->delete();
    Storage::disk('public')->delete('logos/logo.png');
    expect(allRows())->not->toBe($before);

    $this->artisan('backup:restore', ['name' => $name, '--force' => true])->assertSuccessful();
    expect(allRows())->toBe($before)
        ->and(Storage::disk('public')->get('logos/logo.png'))->toBe('picture')
        ->and(app(BackupService::class)->all())->toHaveCount(2);

    // The data that was replaced can be brought back too.
    $this->artisan('backup:restore', ['name' => app(BackupService::class)->all()[0], '--force' => true])->assertSuccessful();
    expect(Staff::query()->where('name', 'Added Later')->exists())->toBeTrue();
});

test('a damaged or unknown backup changes nothing', function () {
    makeStaff();
    $before = allRows();
    Storage::disk('local')->put('backups/backup-2026-01-01.zip', 'not a zip');

    expect(fn () => app(BackupService::class)->restore('backup-2026-01-01.zip'))->toThrow(RuntimeException::class)
        ->and(fn () => app(BackupService::class)->restore('../secret.zip'))->toThrow(RuntimeException::class)
        ->and(allRows())->toBe($before);
});

test('the newest 30 backups are kept', function () {
    foreach (range(10, 41) as $day) {
        Storage::disk('local')->put("backups/backup-2026-01-{$day}.zip", '');
    }

    app(BackupService::class)->deleteOld(30);
    expect(app(BackupService::class)->all())->toHaveCount(30)->not->toContain('backup-2026-01-11.zip');
});
