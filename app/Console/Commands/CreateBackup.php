<?php

namespace App\Console\Commands;

use App\Modules\Business\BackupService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('backup:create')]
#[Description('Back up the database and uploaded files, and delete backups past the newest 30')]
class CreateBackup extends Command
{
    private const KEEP = 30;

    public function handle(BackupService $backupService): void
    {
        $this->info("Saved {$backupService->create()}");
        $backupService->deleteOld(self::KEEP);
    }
}
