<?php

namespace App\Support\Backups;

use Illuminate\Support\Sleep;

/**
 * Running mysqldump, mysql and tar without a shell (no quoting, no password on a command line), at the lowest CPU and
 * disk priority the server allows, so the shared server's other sites don't feel the backups. Priority alone is not
 * enough: the cPanel account's sites share one CPU and disk allowance, so the large files also go at a pace (rest()).
 */
final class Programs
{
    private static int $sinceRest = 0;

    /** @var array<string, bool> */
    private static array $gnuTar = [];

    /** The command behind `nice -n 19` (and `ionice -c3`, idle disk priority) where they exist; as is on Windows */
    public static function niced(array $command): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return $command;
        }
        $prefix = [];
        if ($nice = self::find('nice')) {
            array_push($prefix, $nice, '-n', '19');
        }
        if ($ionice = self::find('ionice')) {
            array_push($prefix, $ionice, '-c3');
        }

        return [...$prefix, ...$command];
    }

    /** Lower this PHP process's own CPU and disk priority too (the encryption and the uploads run in it) */
    public static function lowerOwnPriority(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        if (function_exists('proc_nice')) {
            @proc_nice(19);
        }
        if ($ionice = self::find('ionice')) {
            try {
                self::run([$ionice, '-c3', '-p', (string) getmypid()]);
            } catch (BackupFailed) {
                // As it was: the pace still holds
            }
        }
    }

    /** Pauses once every so many megabytes of a large file (config backups.gentle), counted across calls */
    public static function rest(int $bytes): void
    {
        self::$sinceRest += $bytes;
        if (self::$sinceRest >= max(1, (int) config('backups.gentle.every_mb', 4)) << 20) {
            self::$sinceRest = 0;
            Sleep::for((int) config('backups.gentle.pause_ms', 1000))->milliseconds();
        }
    }

    /** Whether this tar is GNU tar (the server's), which can pause as it goes; Windows' and macOS' can't */
    public static function isGnuTar(string $tar): bool
    {
        return self::$gnuTar[$tar] ??= str_contains(self::run([$tar, '--version'])[1], 'GNU tar');
    }

    /**
     * Runs a command to the end. Its output goes to temporary files, not memory, and only the last part is kept.
     *
     * @return array{0: int, 1: string, 2: string} exit code, end of stdout, end of stderr
     */
    public static function run(array $command, ?string $cwd = null): array
    {
        $out = tempnam(sys_get_temp_dir(), 'bko');
        $err = tempnam(sys_get_temp_dir(), 'bke');
        try {
            $process = proc_open($command, [0 => ['file', self::nullDevice(), 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, $cwd);
            if (! is_resource($process)) {
                throw new BackupFailed('run', 'Could not start ' . basename((string) $command[0]) . '.');
            }
            $code = proc_close($process);

            return [$code, self::tail($out), self::tail($err)];
        } finally {
            @unlink($out);
            @unlink($err);
        }
    }

    public static function nullDevice(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }

    /** The last few lines of a file, for an error message */
    public static function tail(string $path, int $bytes = 1500): string
    {
        clearstatcache(true, $path);
        $size = @filesize($path) ?: 0;
        if ($size === 0) {
            return '';
        }
        $handle = fopen($path, 'rb');
        fseek($handle, max(0, $size - $bytes));
        $text = (string) fread($handle, $bytes);
        fclose($handle);

        return trim($text);
    }

    /** The last meaningful line of a program's error output */
    public static function lastLine(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: [])));

        return mb_substr((string) end($lines), 0, 300);
    }

    private static function find(string $name): ?string
    {
        foreach (['/usr/bin/', '/bin/', '/usr/local/bin/'] as $dir) {
            if (is_executable($dir . $name)) {
                return $dir . $name;
            }
        }

        return null;
    }
}
