<?php

namespace App\Console\Commands;

use App\Modules\Business\BackupService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;

#[Signature('backup:restore {name? : The backup file name} {--force : Do not ask first}')]
#[Description('Replace all data with a backup')]
class RestoreBackup extends Command
{
    public function handle(BackupService $backupService): int
    {
        $names = $backupService->all();

        if ($names === []) {
            $this->error('There are no backups.');

            return self::FAILURE;
        }

        $name = $this->argument('name') ?? (string) select('Which backup?', $names);

        if (! $this->option('force') && ! confirm("Replace all current data with {$name}?", default: false)) {
            return self::FAILURE;
        }

        $replaced = $backupService->restore($name);
        $this->info("Restored {$name}. The data it replaced is in {$replaced}. Now run php artisan migrate.");

        return self::SUCCESS;
    }
}
