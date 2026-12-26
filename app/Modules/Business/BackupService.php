<?php

namespace App\Modules\Business;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PDO;
use PDOException;
use RuntimeException;
use ZipArchive;

/**
 * Backs up the database and the uploaded files into one zip, and restores it.
 */
class BackupService
{
    private const FOLDER = 'backups';

    private const DATABASE = 'database.sqlite';

    /**
     * @return string the backup's file name
     */
    public function create(): string
    {
        return $this->inTemporaryFolder(function (string $folder) {
            // SQLite makes a complete copy even while people are using the app.
            DB::statement('VACUUM INTO ?', ["{$folder}/".self::DATABASE]);

            $zip = new ZipArchive;
            $this->check($zip->open("{$folder}/backup.zip", ZipArchive::CREATE) === true, 'Could not create the backup.');
            $this->check($zip->addFile("{$folder}/".self::DATABASE, self::DATABASE), 'Could not add the database.');

            foreach (Storage::disk('public')->allFiles() as $file) {
                $zip->addFromString("files/{$file}", (string) Storage::disk('public')->get($file));
            }

            $this->check($zip->close(), 'Could not save the backup.');

            $name = 'backup-'.now()->utc()->format('Y-m-d-His-v').'.zip';
            $stream = fopen("{$folder}/backup.zip", 'r');
            $this->check($stream !== false && $this->disk()->put(self::FOLDER."/{$name}", $stream), 'Could not store the backup.');

            return $name;
        });
    }

    /**
     * @return list<string> file names, newest first
     */
    public function all(): array
    {
        $names = array_map(basename(...), $this->disk()->files(self::FOLDER));
        $names = array_filter($names, fn (string $name) => preg_match('/^backup-[\d-]+\.zip$/', $name) === 1);
        rsort($names);

        return $names;
    }

    public function deleteOld(int $keep): void
    {
        foreach (array_slice($this->all(), $keep) as $name) {
            $this->disk()->delete(self::FOLDER."/{$name}");
        }
    }

    /**
     * Replace all data with a backup. The current data is backed up first.
     *
     * @return string the backup of the data that was replaced
     */
    public function restore(string $name): string
    {
        $this->check(in_array($name, $this->all(), true), "There is no backup called {$name}.");

        return $this->inTemporaryFolder(function (string $folder) use ($name) {
            File::put("{$folder}/backup.zip", (string) $this->disk()->get(self::FOLDER."/{$name}"));
            $zip = new ZipArchive;
            $this->check($zip->open("{$folder}/backup.zip") === true && $zip->extractTo("{$folder}/restored"), 'The backup file is damaged.');
            $zip->close();

            $restored = "{$folder}/restored/".self::DATABASE;
            $this->check(File::exists($restored) && $this->isHealthy($restored), 'The database in this backup is damaged.');

            $replaced = $this->create();
            $database = (string) DB::connection()->getConfig('database');
            DB::disconnect();
            // Changes SQLite hasn't merged yet belong to the old data.
            File::delete(["{$database}-wal", "{$database}-shm", "{$database}-journal"]);
            // A rename swaps the file in one go, so a full disk can't leave half a database.
            File::copy($restored, "{$database}.restoring");
            File::move("{$database}.restoring", $database);

            foreach (File::isDirectory("{$folder}/restored/files") ? File::allFiles("{$folder}/restored/files") : [] as $file) {
                Storage::disk('public')->put($file->getRelativePathname(), $file->getContents());
            }

            return $replaced;
        });
    }

    private function isHealthy(string $database): bool
    {
        try {
            $result = (new PDO("sqlite:{$database}"))->query('PRAGMA integrity_check');
        } catch (PDOException) {
            return false;
        }

        return $result !== false && $result->fetchColumn() === 'ok';
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('app.backup_disk'));
    }

    /**
     * @param  callable(string): string  $work
     */
    private function inTemporaryFolder(callable $work): string
    {
        $folder = sys_get_temp_dir().'/backup-'.bin2hex(random_bytes(8));
        File::makeDirectory($folder, 0700);

        try {
            return $work($folder);
        } finally {
            File::deleteDirectory($folder);
        }
    }

    private function check(bool $worked, string $problem): void
    {
        if (! $worked) {
            throw new RuntimeException($problem);
        }
    }
}
