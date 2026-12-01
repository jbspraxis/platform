<?php

namespace App\Console\Commands;

use App\Support\Demos\DemoLinks;
use Illuminate\Console\Command;

/** Demo links (docs/DEMO_LINKS.md): visits are kept 90 days, the owner's decision of 1 Dec 2026. Daily. */
class PruneDemoVisits extends Command
{
    protected $signature = 'demos:prune';

    protected $description = 'Remove demo link visits (time, IP address, device) older than 90 days';

    public function handle(): int
    {
        $removed = DemoLinks::prune();
        $this->info("Removed {$removed} demo visit(s) older than " . config('demos.visit_days', 90) . ' days.');

        return self::SUCCESS;
    }
}
