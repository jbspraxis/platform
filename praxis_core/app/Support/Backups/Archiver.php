<?php

namespace App\Support\Backups;

/**
 * A site's uploaded files to one .tar.gz (owner's decision 2): its folders under the home, at the lowest priority,
 * without caches, logs, sessions and installed packages, resting as it goes so the sites keep disk and CPU for their
 * visitors (config backups.gentle). Paths in the archive start from the home
 * (praxis_core/storage/app/private/...), so a restore puts each file back where it was.
 */
final class Archiver
{
    /**
     * @param  list<string>  $folders  under the home
     * @return array{bytes: int, sha256: string, missing: list<string>, warning: ?string}
     */
    public static function tar(array $folders, array $exclude, string $outPath): array
    {
        $home = rtrim((string) config('backups.home'), '/\\');
        $missing = self::missing($folders);
        $present = array_values(array_diff($folders, $missing));
        if ($present === []) {
            throw new BackupFailed('archive', 'None of the site’s upload folders exist on the server: ' . implode(', ', $folders) . ' (config/backups.php).');
        }

        $tar = (string) config('backups.bin.tar');
        $command = [$tar, '-czf', $outPath];
        $pause = (int) round(config('backups.gentle.pause_ms', 1000) / 1000);
        if ($pause > 0 && Programs::isGnuTar($tar)) {
            // GNU tar counts records of 10 KB, before compression
            array_push($command, '--checkpoint=' . intdiv(max(1, (int) config('backups.gentle.every_mb', 4)) * 1024, 10), '--checkpoint-action=sleep=' . $pause);
        }
        foreach (array_unique($exclude) as $pattern) {
            $command[] = '--exclude=' . $pattern;
        }
        array_push($command, '-C', $home, ...$present);
        [$code, , $stderr] = Programs::run(Programs::niced($command));

        // GNU tar's 1 means a file changed while it was read: the archive is complete, that file may be mid-change
        if ($code > 1 || ! is_file($outPath) || filesize($outPath) === 0) {
            throw new BackupFailed('archive', "tar stopped with code {$code}: " . (Programs::lastLine($stderr) ?: 'no message'));
        }

        return [
            'bytes' => (int) filesize($outPath),
            'sha256' => self::hash($outPath),
            'missing' => $missing,
            'warning' => $code === 1 ? Programs::lastLine($stderr) : null,
        ];
    }

    /**
     * Folders that are not on the server
     *
     * @param  list<string>  $folders  under the home
     * @return list<string>
     */
    public static function missing(array $folders): array
    {
        $home = rtrim((string) config('backups.home'), '/\\');

        return array_values(array_filter($folders, fn ($f) => ! is_dir($home . '/' . $f)));
    }

    /** The archive's SHA-256, read at the same pace */
    private static function hash(string $path): string
    {
        $hash = hash_init('sha256');
        $handle = fopen($path, 'rb');
        while (! feof($handle)) {
            $data = (string) fread($handle, 1 << 20);
            hash_update($hash, $data);
            Programs::rest(strlen($data));
        }
        fclose($handle);

        return hash_final($hash);
    }
}
