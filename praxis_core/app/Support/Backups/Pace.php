<?php

namespace App\Support\Backups;

use Illuminate\Support\Sleep;

/**
 * Holds a large backup to a number of bytes of disk a second (config backups.files_disk_kb). The cPanel account's sites
 * share one small disk allowance, whatever each program's priority, so a backup that takes all of it makes them slow.
 * Whatever reads or writes says how much; after each slice this sleeps for the rest of the time the slice was due.
 * A slow spell is never made up for with a fast one.
 */
final class Pace
{
    /** Small, so a visitor's request never waits long behind one */
    private const SLICE = 256 * 1024;

    private int $used = 0;

    private float $since;

    /** @param  int  $bytesPerSecond  0: no limit */
    public function __construct(private readonly int $bytesPerSecond)
    {
        $this->since = microtime(true);
    }

    /** The files backups' pace; null for the database backups, which are small */
    public static function for(string $kind): ?self
    {
        return $kind === 'files' ? new self((int) config('backups.files_disk_kb', 350) * 1024) : null;
    }

    /** So many bytes were just read from the disk or written to it */
    public function used(int $bytes): void
    {
        $this->used += $bytes;
        if ($this->bytesPerSecond <= 0 || $this->used < self::SLICE) {
            return;
        }
        $rest = $this->used / $this->bytesPerSecond - max(0, microtime(true) - $this->since);
        if ($rest > 0) {
            Sleep::for((int) round($rest * 1_000_000))->microseconds();
        }
        $this->used = 0;
        $this->since = microtime(true);
    }
}
