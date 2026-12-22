<?php

namespace App\Support\Backups;

use Generator;

/**
 * A site's uploaded files as one .tar.gz (owner's decision 2): its folders under the home, at the lowest priority,
 * without caches, logs, sessions and installed packages. Paths in the archive start from the home
 * (praxis_core/storage/app/private/...), so a restore puts each file back where it was.
 *
 * The archive is handed on in pieces as tar makes it, never written to the disk: Envelope::seal() encrypts each piece.
 * tar waits while nobody takes the next piece, so the pace of the whole is tar's pace too.
 */
final class Archiver
{
    /**
     * @param  list<string>  $folders  under the home; those missing() are left out
     * @return Generator<int, string, void, ?string> pieces of the .tar.gz; returns tar's warning, if any
     */
    public static function stream(array $folders, array $exclude, ?Pace $pace = null): Generator
    {
        $present = array_values(array_diff($folders, self::missing($folders)));
        if ($present === []) {
            throw new BackupFailed('archive', 'None of the site’s upload folders exist on the server: ' . implode(', ', $folders) . ' (config/backups.php).');
        }

        $command = [(string) config('backups.bin.tar'), '-cf', '-'];
        foreach (array_unique($exclude) as $pattern) {
            $command[] = '--exclude=' . $pattern;
        }
        array_push($command, '-C', rtrim((string) config('backups.home'), '/\\'), ...$present);

        $errors = tempnam(sys_get_temp_dir(), 'bka');
        $process = proc_open(Programs::niced($command), [0 => ['file', Programs::nullDevice(), 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']], $pipes);
        if (! is_resource($process)) {
            @unlink($errors);
            throw new BackupFailed('archive', 'Could not start tar.');
        }

        // Compressed here rather than by tar, so the pace knows how much was read from the disk
        $gzip = deflate_init(ZLIB_ENCODING_GZIP);
        $stderr = '';
        try {
            while (! feof($pipes[1])) {
                $data = (string) fread($pipes[1], 256 * 1024);
                if ($data !== '') {
                    $pace?->used(strlen($data));
                    yield deflate_add($gzip, $data, ZLIB_NO_FLUSH);
                }
            }
        } finally {
            // Also when whoever takes the pieces stops early (a full disk): tar then ends by itself
            fclose($pipes[1]);
            $code = proc_close($process);
            $stderr = Programs::tail($errors);
            @unlink($errors);
        }

        // GNU tar's 1 means a file changed while it was read: the archive is complete, that file may be mid-change.
        // Anything else is an archive cut short: 2, 9 when tar was killed, -1 when PHP couldn't tell how it ended.
        if ($code !== 0 && $code !== 1) {
            throw new BackupFailed('archive', "tar stopped with code {$code}: " . (Programs::lastLine($stderr) ?: 'no message'));
        }
        yield deflate_add($gzip, '', ZLIB_FINISH);

        return $code === 1 ? Programs::lastLine($stderr) : null;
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
}
