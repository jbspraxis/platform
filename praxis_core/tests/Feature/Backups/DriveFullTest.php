<?php

namespace Tests\Feature\Backups;

use App\Support\Backups\Backups;
use App\Support\Backups\DriveSpace;
use App\Support\Backups\Status;
use App\Support\Google\GoogleUnavailable;
use App\Support\Google\GoogleWorkspace;
use App\Support\Monitor\ErrorMonitor;
use App\Support\Monitor\HealthChecks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Feature\UsesThrowawayDatabase;
use Tests\Support\Google\FakeDrive;
use Tests\TestCase;

/**
 * 22 Dec 2026: the shared Google Drive was full, all five database uploads failed, and HQ only said "Google didn't
 * answer as expected". Now it says the Drive is full, warns from 80%, rings once, and sends the waiting files again.
 */
class DriveFullTest extends TestCase
{
    use BackupFixtures;
    use UsesThrowawayDatabase;

    private const GB = 1 << 30;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackups();
        Sleep::fake();
        $this->staff('owner', ['owner']);
        $this->drive = FakeDrive::install();
        $this->at('2026-12-22 02:00');
    }

    protected function tearDown(): void
    {
        $this->tearDownBackups();
        parent::tearDown();
    }

    private function at(string $lagos): void
    {
        $this->travelTo(CarbonImmutable::parse($lagos, 'Africa/Lagos'));
    }

    private function space(): array
    {
        return collect(HealthChecks::all())->firstWhere('key', 'drive');
    }

    private function bells(): array
    {
        return DB::table('notifications')->orderBy('created_at')->pluck('title')->all();
    }

    public function test_a_full_drive_says_so_rings_once_and_the_waiting_files_go_up_by_themselves_when_there_is_room(): void
    {
        $this->drive->limit = 15 * self::GB;
        $this->drive->usedElsewhere = 15 * self::GB;

        foreach (['praxis', 'hodlc'] as $site) {
            $this->artisan("backups:run --site={$site}")->assertSuccessful();
        }

        $row = DB::table('server_backups')->where('site', 'praxis')->first();
        $this->assertSame(['failed', 'upload'], [$row->status, $row->stage], (string) $row->error);
        $this->assertStringStartsWith('Google Drive is full', $row->error);
        $this->assertSame(['Google Drive is full'], $this->bells(), 'one bell, not one per site');
        $this->assertSame(0, DB::table('monitor_error_groups')->count());
        $space = $this->space();
        $this->assertSame('bad', $space['state']);
        $this->assertStringContainsString('Google has refused backups since Tue 22 Dec, 02:00 (Lagos time). 15.0 GB of 15.0 GB used (100%).', $space['detail']);
        $this->assertStringContainsString('praxisjbs@gmail.com’s Google storage', $space['fix']);
        $this->assertStringContainsString('HQ sends the file again by itself every hour.', collect(Status::sites())->keyBy('site')['praxis']['notes'][0]);

        // Still full an hour later: nothing is sent, no try is used up, nobody is rung again
        $this->at('2026-12-22 03:17');
        $calls = count($this->drive->calls);
        $this->artisan('backups:check')->expectsOutputToContain('Google Drive is still full')->assertSuccessful();
        $this->assertCount($calls + 1, $this->drive->calls, 'only the space is read');
        $this->assertSame(0, (int) DB::table('server_backups')->max('upload_tries'));
        $this->assertCount(1, $this->bells());

        // Room again: the files on the server go up, nothing is dumped again, and everything is green
        $this->drive->usedElsewhere = 5 * self::GB;
        $this->at('2026-12-22 04:17');
        $this->artisan('backups:check')->assertSuccessful();

        $rows = DB::table('server_backups')->orderBy('id')->get();
        $this->assertSame(['ok', 'ok'], $rows->pluck('status')->all());
        $this->assertSame([null, null], $rows->pluck('error')->all());
        $this->assertSame([1, 1], $rows->pluck('upload_tries')->map(fn ($n) => (int) $n)->all());
        $this->assertStringStartsWith('2026-12-22 01:00', $rows[0]->finished_at, 'its age still counts from the dump (UTC)');
        $this->assertNotNull($rows[0]->monthly_file_id);
        $bytes = $this->drive->bytes('JBS Praxis – Server backups/praxis/daily/praxis_db_2026-12-22.sql.gz.enc');
        $this->assertSame($rows[0]->md5, md5((string) $bytes));
        $this->assertSame('ok', $this->space()['state']);
        $this->assertNotSame('bad', collect(Status::sites())->keyBy('site')['hodlc']['state']);
        $this->assertCount(1, $this->bells());

        // Nothing left to send
        $this->at('2026-12-22 05:17');
        $uploads = fn () => count(array_filter($this->drive->calls, fn ($c) => str_starts_with($c, 'POST https://www.googleapis.com/upload')));
        $before = $uploads();
        $this->artisan('backups:check')->assertSuccessful();
        $this->assertSame($before, $uploads());
    }

    public function test_a_day_of_a_full_drive_rings_once_for_all_the_sites_waiting_for_it(): void
    {
        foreach (['praxis', 'lpc'] as $site) {
            $this->artisan("backups:run --site={$site}")->assertSuccessful();
        }
        DB::table('notifications')->delete();
        $this->drive->limit = $this->drive->usedElsewhere = 15 * self::GB;
        $this->at('2026-12-23 02:00');
        foreach (['praxis', 'lpc'] as $site) {
            $this->artisan("backups:run --site={$site}")->assertSuccessful();
        }

        foreach (['2026-12-23 05:17', '2026-12-23 06:17', '2026-12-23 07:17'] as $hour) {
            $this->at($hour);
            $this->artisan('backups:check')->assertSuccessful();
        }

        $this->assertSame(['Google Drive is full', 'Google Drive is still full'], $this->bells());
        $this->assertStringContainsString('praxis, lpc', DB::table('notifications')->where('title', 'Google Drive is still full')->value('message'));
    }

    public function test_another_upload_failure_is_retried_hourly_up_to_the_limit(): void
    {
        config(['backups.retry.tries' => 2]);
        $this->drive->failOnly = 'hodlc_db';
        $this->drive->failChunks = 1000;
        $this->artisan('backups:run --site=hodlc')->assertSuccessful();
        $this->assertSame('upload', DB::table('server_backups')->value('stage'));

        foreach ([1, 2, 2] as $hour => $tries) {
            $this->at('2026-12-22 0' . ($hour + 3) . ':17');
            $this->artisan('backups:check')->assertSuccessful();
            $this->assertSame($tries, (int) DB::table('server_backups')->value('upload_tries'));
        }
        $this->assertStringNotContainsString('sends the file again', collect(Status::sites())->keyBy('site')['hodlc']['notes'][0]);
    }

    public function test_with_no_file_waiting_a_reading_with_room_ends_a_full_drive(): void
    {
        $this->drive->limit = $this->drive->usedElsewhere = 15 * self::GB;
        $this->artisan('backups:run --site=hodlc')->assertSuccessful();
        DB::table('server_backups')->delete();

        $this->artisan('backups:check')->assertSuccessful();
        $this->assertSame('bad', $this->space()['state']);
        $this->drive->usedElsewhere = 5 * self::GB;
        $this->artisan('backups:check')->assertSuccessful();
        $this->assertSame('ok', $this->space()['state']);
    }

    public function test_a_file_changed_or_gone_on_the_server_is_never_sent(): void
    {
        $this->drive->limit = $this->drive->usedElsewhere = self::GB;
        $this->artisan('backups:run --site=hodlc')->assertSuccessful();
        $this->drive->usedElsewhere = 0;
        $file = $this->home . '/backups/hodlc/hodlc_db_2026-12-22.sql.gz.enc';
        file_put_contents($file, 'damaged');
        $this->at('2026-12-22 03:17');

        $this->artisan('backups:check')->assertSuccessful();

        $this->assertSame([], array_filter($this->drive->paths(), fn ($p) => str_contains($p, 'hodlc_db')));
        $row = DB::table('server_backups')->first();
        $this->assertStringContainsString('changed since it was made', $row->error);
        $this->assertFalse(Backups::willRetry($row));

        unlink($file);
        DB::table('server_backups')->update(['upload_tries' => 0]);
        $this->assertSame([], app(Backups::class)->retryUploads());
    }

    public function test_a_failed_weekly_test_stays_failed_after_its_file_is_sent(): void
    {
        $this->drive->limit = $this->drive->usedElsewhere = self::GB;
        $this->artisan('backups:run --site=hodlc')->assertSuccessful();
        DB::table('server_backups')->update(['restore_test' => json_encode(['ok' => false, 'mode' => 'import', 'tables' => 1, 'views' => 0, 'rows' => 0, 'mismatches' => ['things: 2 rows live but none in the dump'], 'seconds' => 1])]);
        $this->drive->usedElsewhere = 0;
        $this->at('2026-12-22 03:17');

        $this->artisan('backups:check')->assertSuccessful();

        $row = DB::table('server_backups')->first();
        $this->assertNotNull($row->drive_file_id);
        $this->assertSame(['failed', 'restore_test'], [$row->status, $row->stage]);
    }

    public function test_the_space_check_is_amber_from_80_percent_and_red_from_95(): void
    {
        $this->drive->limit = 100 * self::GB;
        foreach ([[79, 'ok'], [80, 'warn'], [94, 'warn'], [95, 'bad']] as [$used, $state]) {
            $this->drive->usedElsewhere = $used * self::GB;
            $this->assertNotNull(DriveSpace::refresh());
            $check = $this->space();
            $this->assertSame($state, $check['state'], "{$used}%");
            $this->assertStringStartsWith("{$used}.0 GB of 100.0 GB used ({$used}%).", $check['detail']);
        }
        DriveSpace::refresh();
        $this->assertSame(['Google Drive is almost full'], $this->bells(), 'once, at 95%');
    }

    public function test_no_limit_a_failed_read_and_no_reading_never_turn_the_page_red(): void
    {
        $this->assertSame('unknown', $this->space()['state']);

        $this->drive->usedElsewhere = 40 * self::GB;
        DriveSpace::refresh();
        $this->assertSame('ok', $this->space()['state']);
        $this->assertStringStartsWith('40.0 GB used; this plan has no limit.', $this->space()['detail']);

        $this->drive->spaceFails = true;
        $this->travel(3)->hours();
        $calls = count($this->drive->calls);
        $this->assertNull(DriveSpace::refresh());
        $this->assertSame('ok', $this->space()['state']);
        $this->assertStringContainsString('Read 3 hours ago.', $this->space()['detail']);
        $this->assertCount($calls + 1, $this->drive->calls, 'the page never asks Google');

        $this->drive->allowDrive(false);
        ErrorMonitor::setState('backups.drive_space', '');
        $this->assertSame('ok', $this->space()['state']);
    }

    public function test_the_reason_has_its_own_words_in_both_languages(): void
    {
        $this->drive->limit = 1;
        $path = tempnam(sys_get_temp_dir(), 'bkt');
        file_put_contents($path, 'more than one byte');
        try {
            app(GoogleWorkspace::class)->driveUpload($path, 'x.enc', 'root');
            $this->fail('A full Drive must refuse the file');
        } catch (GoogleUnavailable $e) {
            $this->assertSame('storage_full', $e->reason);
        } finally {
            unlink($path);
        }
        foreach (['en' => 'Google Drive is full', 'fr' => 'Google Drive est plein'] as $locale => $words) {
            $this->assertStringStartsWith($words, __('integrations.google.errors.storage_full', [], $locale));
        }
    }

    public function test_the_files_backup_rests_between_sites_and_while_it_reads(): void
    {
        config(['backups.gentle' => ['every_mb' => 1, 'pause_ms' => 1000, 'between_sites' => 60]]);
        file_put_contents($this->home . '/uploads/large.bin', random_bytes(3 << 20));

        $this->artisan('backups:files')->assertSuccessful();

        // Three sites have folders here: two pauses of a minute; at least three rests to hash and three to encrypt 3 MB
        Sleep::assertSlept(fn ($d) => (int) $d->totalSeconds === 60, 2);
        $rests = 0;
        Sleep::assertSlept(function ($d) use (&$rests) {
            $rests += (int) ((int) $d->totalMilliseconds === 1000);

            return false;
        }, 0);
        $this->assertGreaterThanOrEqual(6, $rests);
        $this->assertSame(3, DB::table('server_backups')->where('kind', 'files')->where('status', 'ok')->count());
    }
}
