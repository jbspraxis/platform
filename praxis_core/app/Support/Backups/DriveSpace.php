<?php

namespace App\Support\Backups;

use App\Support\Google\GoogleUnavailable;
use App\Support\Google\GoogleWorkspace;
use App\Support\Monitor\ErrorMonitor;
use App\Support\Monitor\HealthChecks;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * How full the Google Drive the backups go to is (owner's decision, 22 Dec 2026): System health turns amber from 80%
 * used and red from 95%, and says plainly when Google refuses a backup because the Drive is full.
 *
 * Google is asked after each backup and once an hour (backups:check), never when a page opens: the last reading is
 * kept in monitor_state, and a reading that fails leaves it as it was. The Drive counts as full from the moment
 * Google refuses an upload for lack of space until the next upload that works (or, with no file waiting, until a
 * reading under the red level).
 */
final class DriveSpace
{
    private const READING = 'backups.drive_space';

    private const FULL = 'backups.drive_full_since';

    /** Asks Google and keeps the answer; null when it could not be read (the last reading stays) */
    public static function refresh(): ?array
    {
        try {
            $google = app(GoogleWorkspace::class);
            if (! $google->canUseDrive()) {
                return null;
            }
            $reading = $google->driveStorage() + ['at' => now()->toDateTimeString()];
            ErrorMonitor::setState(self::READING, json_encode($reading));
        } catch (Throwable) {
            return null;
        }

        $percent = self::percent($reading);
        if ($percent !== null && $percent >= self::badFrom() && self::fullSince() === null) {
            Bells::once('drive-nearly-full', 24 * 7, 'Google Drive is almost full', self::used($reading)
                . ' When it is full, backups stay on the server only. ' . self::advice($reading));
        }

        return $reading;
    }

    /** @return ?array{limit: ?int, used: int, trash: int, at: string} */
    public static function last(): ?array
    {
        $reading = json_decode((string) ErrorMonitor::state(self::READING), true);

        return is_array($reading) && isset($reading['used'], $reading['at']) ? $reading + ['limit' => null, 'trash' => 0] : null;
    }

    public static function percent(array $reading): ?float
    {
        return empty($reading['limit']) ? null : 100 * $reading['used'] / $reading['limit'];
    }

    /** The last reading is under the red level */
    public static function hasRoom(): bool
    {
        $reading = self::last();

        return $reading !== null && (self::percent($reading) ?? 0) < self::badFrom();
    }

    /** Whether the last reading leaves room for a file of this size (true when there is no limit, or no reading) */
    public static function hasRoomFor(int $bytes): bool
    {
        $reading = self::last();

        return $reading === null || empty($reading['limit']) || $reading['limit'] - $reading['used'] > $bytes;
    }

    // ---- Full -----------------------------------------------------------------------------------------------------

    public static function fullSince(): ?Carbon
    {
        $since = ErrorMonitor::state(self::FULL);

        return $since ? Carbon::parse($since) : null;
    }

    /** Google refused an upload for lack of space: one bell when it starts, whatever the number of sites */
    public static function markFull(): void
    {
        if (self::fullSince() !== null) {
            return;
        }
        ErrorMonitor::setState(self::FULL, now()->toDateTimeString());
        $reading = self::refresh() ?? self::last() ?? [];
        Bells::owners('Google Drive is full', 'Google refused a backup because the Drive has no room left, so new backups stay on the server only. '
            . self::advice($reading) . ' HQ sends the waiting files again by itself, within the hour.');
    }

    /** An upload worked: the Drive has room again */
    public static function markWorking(): void
    {
        if (self::fullSince() !== null) {
            ErrorMonitor::setState(self::FULL, '');
        }
    }

    /** Runs an upload or a copy and notes what it says about the space. The failure goes on to the caller. */
    public static function noting(callable $upload): mixed
    {
        try {
            $result = $upload();
        } catch (GoogleUnavailable $e) {
            if ($e->reason === 'storage_full') {
                self::markFull();
            }

            throw $e;
        }
        self::markWorking();

        return $result;
    }

    // ---- System health --------------------------------------------------------------------------------------------

    /** The "Google Drive space" check */
    public static function check(): array
    {
        $label = 'Google Drive space';
        $reading = self::last();
        $full = self::fullSince();
        $percent = $reading ? self::percent($reading) : null;

        if ($full !== null) {
            return ['label' => $label, 'state' => 'bad',
                'detail' => 'Google Drive is full: Google has refused backups since ' . $full->timezone('Africa/Lagos')->format('D j M, H:i') . ' (Lagos time).'
                    . ($reading ? ' ' . self::used($reading) . ' Read ' . HealthChecks::ago($reading['at']) . '.' : ''),
                'fix' => self::advice($reading ?? []) . ' HQ sends the waiting files again by itself, within the hour.'];
        }
        if ($reading === null) {
            // The backups check says so when Drive isn't connected: this one has nothing to measure then
            return app(GoogleWorkspace::class)->canUseDrive()
                ? ['label' => $label, 'state' => 'unknown', 'detail' => 'Not read yet. HQ asks Google once an hour.', 'fix' => null]
                : ['label' => $label, 'state' => 'ok', 'detail' => 'Nothing to measure: Google Drive isn’t connected for backups.', 'fix' => null];
        }

        $state = match (true) {
            $percent !== null && $percent >= self::badFrom() => 'bad',
            $percent !== null && $percent >= (float) config('backups.drive.warn_percent', 80) => 'warn',
            default => 'ok',
        };

        return ['label' => $label, 'state' => $state,
            'detail' => self::used($reading) . ' Read ' . HealthChecks::ago($reading['at']) . '.',
            'fix' => $state === 'ok' ? null : self::advice($reading) . ' When it is full, backups stay on the server only.'];
    }

    /** "12.4 GB of 15.0 GB used (83%), 1.1 GB of it in the bin." */
    private static function used(array $reading): string
    {
        $percent = self::percent($reading);

        return Backups::size($reading['used']) . ($percent === null
            ? ' used; this plan has no limit'
            : ' of ' . Backups::size($reading['limit']) . ' used (' . floor($percent) . '%)')
            . (($reading['trash'] ?? 0) > 0 ? ', ' . Backups::size($reading['trash']) . ' of it in the bin' : '') . '.';
    }

    private static function advice(array $reading): string
    {
        $account = app(GoogleWorkspace::class)->accountEmail();

        return 'Free some space in ' . ($account ? $account . '’s Google storage' : 'the account’s Google storage') . ' (Drive, Gmail and Photos share it)'
            . (($reading['trash'] ?? 0) > 0 ? ': empty Drive’s bin first' : '') . ', or buy more.';
    }

    private static function badFrom(): float
    {
        return (float) config('backups.drive.bad_percent', 95);
    }
}
