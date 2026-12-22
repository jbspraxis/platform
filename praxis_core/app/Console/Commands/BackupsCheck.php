<?php

namespace App\Console\Commands;

use App\Support\Backups\Backups;
use App\Support\Backups\DriveSpace;
use App\Support\Backups\Status;
use Illuminate\Console\Command;

/**
 * Hourly (docs/BACKUPS.md 5 and 8): reads how full the Google Drive is, sends the uploads that failed again (from the
 * files still on the server), then rings the owner when a site's last good backup is older than 26 hours (once a day),
 * or its last files backup older than 8 days (once a week).
 */
class BackupsCheck extends Command
{
    protected $signature = 'backups:check';

    protected $description = 'Read the Drive\'s space, send failed uploads again, and ring the owner about sites whose last good backup is too old';

    public function handle(Backups $backups): int
    {
        if ($backups->setUp()) {
            DriveSpace::refresh();
        }
        // First, so an upload that works now doesn't ring as too old
        foreach ($backups->retryUploads() as $line) {
            $this->line(now('Africa/Lagos')->format('Y-m-d H:i') . ' (Lagos) backups:check: ' . $line);
        }
        foreach (Status::ringStale() as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
