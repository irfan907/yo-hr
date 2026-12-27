<?php

use Illuminate\Support\Facades\DB;

/** Two people's requests, each with its own connection to one database file. */
beforeEach(function () {
    $this->file = tempnam(sys_get_temp_dir(), 'test');

    foreach (['first', 'second'] as $name) {
        config(["database.connections.{$name}" => [...config('database.connections.sqlite'), 'database' => $this->file]]);
    }

    DB::connection('first')->statement('create table notes (text varchar)');
});

afterEach(function () {
    DB::purge('first');
    DB::purge('second');
    array_map(unlink(...), glob("{$this->file}*"));
});

test('two people saving at once take turns instead of failing', function () {
    DB::connection('second')->statement('pragma busy_timeout = 0');
    DB::connection('first')->beginTransaction();

    // If the second could start and read now, neither could save, and one would fail straight away.
    expect(fn () => DB::connection('second')->beginTransaction())->toThrow('database is locked');

    DB::connection('first')->table('notes')->insert(['text' => 'First']);
    DB::connection('first')->commit();
    DB::connection('second')->transaction(fn () => DB::connection('second')->table('notes')->insert(['text' => 'Second']));
    expect(DB::connection('first')->table('notes')->pluck('text')->all())->toBe(['First', 'Second']);
});

test('opening a page and saving never wait for each other', function () {
    expect(DB::connection('first')->scalar('pragma journal_mode'))->toBe('wal')
        // A save still waits this long, in milliseconds, for the one before it.
        ->and(DB::connection('first')->scalar('pragma busy_timeout'))->toBeGreaterThanOrEqual(5000);
});
