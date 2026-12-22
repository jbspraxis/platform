<?php

namespace Tests\Feature\Backups;

use App\Support\Backups\Archiver;
use App\Support\Backups\BackupFailed;
use App\Support\Backups\Envelope;
use App\Support\Backups\Status;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Feature\UsesThrowawayDatabase;
use Tests\Support\Google\FakeDrive;
use Tests\TestCase;

/**
 * Sundays in December 2026: the files backup used all the disk the cPanel plan gives the account's sites, for over 40
 * minutes, mostly by going over the same archive eight times. Now tar's output is encrypted as it is made (three passes
 * with the upload) and the whole keeps to a pace.
 */
class FilesBackupDiskTest extends TestCase
{
    use BackupFixtures;
    use UsesThrowawayDatabase;

    private const LPC = 'JBS Praxis – Server backups/lpc/files/lpc_files_2026-12-27.tar.gz.enc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackups();
        Sleep::fake();
        $this->staff('owner', ['owner']);
        $this->drive = FakeDrive::install();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 03:00', 'Africa/Lagos'));
    }

    protected function tearDown(): void
    {
        $this->tearDownBackups();
        parent::tearDown();
    }

    private function row(): object
    {
        return DB::table('server_backups')->where('kind', 'files')->orderByDesc('id')->first();
    }

    public function test_the_archive_is_never_plain_on_the_disk_and_every_file_comes_back_byte_for_byte(): void
    {
        $uploads = $this->home . '/public_html/bureau.lpc.cm/uploads';
        $files = ['photo.jpg' => random_bytes((3 << 20) + 7), 'long.txt' => str_repeat("The same line again and again.\n", 60000), 'empty.txt' => '', 'reçu n° 1.pdf' => '%PDF-1.4 fictional'];
        foreach ($files as $name => $bytes) {
            file_put_contents("{$uploads}/{$name}", $bytes);
        }
        // The moment Drive has the whole file, the server holds the encrypted one and nothing else
        $during = null;
        $this->drive->corrupt = function (string $name) use (&$during) {
            if (! str_starts_with($name, 'lpc_files')) {
                return false;
            }
            $during ??= [$this->serverFiles('tmp'), array_values(array_filter($this->serverFiles(), fn ($f) => str_contains($f, '.tar.gz')))];

            return false;
        };

        $this->artisan('backups:files --site=lpc')->assertSuccessful();

        $row = $this->row();
        $this->assertSame(['ok', null], [$row->status, $row->error]);
        $this->assertSame([], $during[0]);
        $this->assertCount(1, $during[1]);
        $this->assertStringEndsWith('.tar.gz.enc', $during[1][0]);
        $this->assertSame($row->md5, md5((string) $this->drive->bytes(self::LPC)));

        $archive = $this->home . '/opened.tar.gz';
        $header = Envelope::decrypt($this->home . '/backups/lpc/lpc_files_2026-12-27.tar.gz.enc', $archive, self::testKey()[0]);
        $this->assertSame(['lpc', 'files', '2026-12-27', 'lpc_files_2026-12-27.tar.gz'], [$header['site'], $header['kind'], $header['date'], $header['name']]);
        $this->assertSame([hash_file('sha256', $archive), filesize($archive)], [$row->plain_sha256, (int) $row->plain_bytes]);
        mkdir($this->home . '/restored');
        exec(escapeshellarg((string) config('backups.bin.tar')) . ' -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($this->home . '/restored'), $out, $code);
        $this->assertSame(0, $code);
        foreach ($files as $name => $bytes) {
            $this->assertSame(md5($bytes), md5_file("{$this->home}/restored/public_html/bureau.lpc.cm/uploads/{$name}"), $name);
        }
        $this->assertLessThan(3.5 * (1 << 20), $row->plain_bytes, 'still compressed: the text takes next to nothing');
    }

    public function test_reading_encrypting_and_uploading_keep_to_the_pace(): void
    {
        file_put_contents($this->home . '/public_html/bureau.lpc.cm/uploads/photo.jpg', random_bytes(4 << 20));
        config(['backups.files_disk_kb' => 1024]);

        $began = microtime(true);
        $this->artisan('backups:files --site=lpc')->assertSuccessful();
        $took = microtime(true) - $began;

        // 4 MB read, 4 MB written and 4 MB read again to send, at 1 MB a second (less a last slice each, and what was
        // under way anyway)
        $slept = $this->slept();
        $this->assertGreaterThan(11, $slept + $took);
        $this->assertLessThan(13, $slept);
        $this->assertSame('ok', $this->row()->status);
        $this->assertCount((int) ceil($this->row()->size_bytes / (256 * 1024)), preg_grep('#bytes \d+-\d+/' . $this->row()->size_bytes . '$#', $this->drive->calls), 'each piece is sent once');
    }

    public function test_a_waiting_files_backup_is_checked_and_sent_again_at_the_same_pace(): void
    {
        file_put_contents($this->home . '/public_html/bureau.lpc.cm/uploads/photo.jpg', random_bytes(4 << 20));
        $this->drive->failChunks = 100;
        $this->drive->failOnly = 'lpc_files';
        $this->artisan('backups:files --site=lpc')->assertSuccessful();
        $this->assertSame(['failed', 'upload'], [$this->row()->status, $this->row()->stage]);

        $this->drive->failChunks = 0;
        config(['backups.files_disk_kb' => 1024]);
        Sleep::fake();
        $began = microtime(true);
        $this->artisan('backups:check')->assertSuccessful();

        // 4 MB read to check the file, 4 MB to send it
        $this->assertGreaterThan(7, $this->slept() + microtime(true) - $began);
        $this->assertSame('ok', $this->row()->status);
    }

    public function test_a_tar_that_stops_half_way_fails_the_backup_and_keeps_the_last_good_file(): void
    {
        $this->artisan('backups:files --site=lpc')->assertSuccessful();
        $good = $this->home . '/backups/lpc/lpc_files_2026-12-27.tar.gz.enc';
        $md5 = md5_file($good);

        // A tar that writes something and stops with an error, then (not on Windows) one the server kills
        foreach (PHP_OS_FAMILY === 'Windows' ? ['2'] : ['2', 'killed'] as $end) {
            $tar = $this->home . '/broken-tar' . (PHP_OS_FAMILY === 'Windows' ? '.cmd' : '');
            file_put_contents($tar, PHP_OS_FAMILY === 'Windows'
                ? "@echo half an archive\r\n@echo tar: no space left (fictional) 1>&2\r\n@exit /b 2\r\n"
                : "#!/bin/sh\necho half an archive\necho 'tar: no space left (fictional)' >&2\n" . ($end === 'killed' ? 'kill -9 $$' : 'exit 2') . "\n");
            chmod($tar, 0700);
            config(['backups.bin.tar' => $tar]);

            $this->artisan('backups:files --site=lpc')->assertSuccessful();

            $row = $this->row();
            $this->assertSame(['failed', 'archive', null], [$row->status, $row->stage, $row->size_bytes], $end);
            $this->assertStringContainsString('no space left (fictional)', $row->error);
            $this->assertSame($md5, md5_file($good), 'the good file of the same day is untouched');
            $this->assertSame([], $this->serverFiles('tmp'));
        }
        $this->assertDatabaseHas('notifications', ['title' => 'Files backup failed: lpc']);
        $this->assertSame($md5, md5((string) $this->drive->bytes(self::LPC)));
    }

    public function test_a_disk_that_fills_up_half_way_stops_the_backup_and_says_so(): void
    {
        file_put_contents($this->home . '/public_html/bureau.lpc.cm/uploads/photo.jpg', random_bytes(4 << 20));
        stream_wrapper_register('smalldisk', SmallDisk::class);
        try {
            // Linux has a disk that is always full, for the real error
            foreach (array_filter(['smalldisk://backup.enc', file_exists('/dev/full') ? '/dev/full' : null]) as $disk) {
                $tar = Archiver::stream(['public_html/bureau.lpc.cm/uploads'], []);
                try {
                    Envelope::seal($tar, $disk, self::testKey()[1], ['site' => 'lpc', 'kind' => 'files', 'name' => 'x.tar.gz', 'date' => '2026-12-27']);
                    $this->fail('A file that could not be written whole must fail');
                } catch (BackupFailed $e) {
                    $this->assertSame('encrypt', $e->stage);
                    $this->assertStringContainsString('disk quota full', $e->getMessage());
                }
            }
        } finally {
            stream_wrapper_unregister('smalldisk');
        }
    }

    public function test_a_run_that_was_killed_half_way_is_never_sent_and_the_next_run_clears_it(): void
    {
        // What a killed process leaves: a cut file in tmp/ and a row that still says it is running
        $this->artisan('backups:files --site=lpc --no-upload')->assertSuccessful();
        $name = 'lpc_files_2026-12-27.tar.gz.enc';
        rename("{$this->home}/backups/lpc/{$name}", "{$this->home}/backups/tmp/{$name}");
        file_put_contents("{$this->home}/backups/tmp/{$name}", substr((string) file_get_contents("{$this->home}/backups/tmp/{$name}"), 0, -200));
        DB::table('server_backups')->update(['status' => 'running', 'stage' => null, 'finished_at' => null, 'size_bytes' => null, 'md5' => null, 'plain_bytes' => null, 'plain_sha256' => null]);

        $this->travel(7)->hours();
        $this->artisan('backups:check')->assertSuccessful();

        $this->assertNull($this->drive->bytes(self::LPC));
        $this->assertSame('running', $this->row()->status, 'never turned into a good one');
        $this->assertSame('bad', collect(Status::sites())->firstWhere('site', 'lpc')['state'], 'and after 6 hours it counts as failed');

        $this->artisan('backups:files --site=lpc')->assertSuccessful();
        $this->assertSame([], $this->serverFiles('tmp'));
        $this->assertSame('ok', $this->row()->status);
        $this->assertSame($this->row()->md5, md5((string) $this->drive->bytes(self::LPC)));
    }

    /** All the seconds slept so far (Sleep is faked) */
    private function slept(): float
    {
        $seconds = 0.0;
        Sleep::assertSlept(function ($d) use (&$seconds) {
            $seconds += $d->totalSeconds;

            return false;
        }, 0);

        return $seconds;
    }
}

/** A disk with room for 1 MB: beyond it, writes come back short */
class SmallDisk
{
    public $context;

    private int $room = 1 << 20;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $written = min(strlen($data), $this->room);
        $this->room -= $written;

        return $written;
    }

    public function stream_close(): void {}
}
