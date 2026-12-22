<?php

namespace Tests\Feature\Mail;

use App\Http\Middleware\MonitorWatchdog;
use App\Models\Mail\MailAccount;
use App\Support\Mail\MailSendException;
use App\Support\Monitor\ErrorMonitor;
use App\Support\Monitor\HealthChecks;
use App\Support\Monitor\MailOutage;
use App\Support\Monitor\MonitorAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

/**
 * December 2026: mail.jbspraxis.com stopped answering on the 2nd, 9th, 11th and 15th, and HQ recorded 236 errors about
 * it and one more for each alert email it could not send. Owner's rule: after 10 minutes, one error and one phone
 * notification, closed by itself when mail is back.
 */
class MailOutageTest extends TestCase
{
    use MailTestKit;

    private const HOST = 'mail.jbspraxis.com';

    /** @var list<string> warnings and errors written to the log */
    private array $logged = [];

    private object $smtp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMail();
        $this->staff('owner', ['owner']);
        Event::listen(MessageLogged::class, function (MessageLogged $m) {
            if (in_array($m->level, ['warning', 'error', 'critical'], true)) {
                $this->logged[] = $m->message;
            }
        });

        // HQ's own outgoing server, answering until ->fails is set
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => self::HOST, 'services.monitor.alert_email' => 'alerts@jbspraxis.test']);
        $this->smtp = new class extends SmtpTransport
        {
            public ?TransportException $fails = null;

            public int $tries = 0;

            public array $sent = [];

            public function start(): void
            {
                $this->tries++;
                if ($this->fails) {
                    throw $this->fails;
                }
            }

            public function stop(): void {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                $this->start();
                $this->sent[] = $message->getSubject();

                return new SentMessage($message, $envelope ?? Envelope::create($message));
            }
        };
        Mail::mailer('smtp')->setSymfonyTransport($this->smtp);
        // The checks a test machine can't pass (cron, keys, live settings) have had their alert
        foreach (['scheduler', 'ai', 'integrations', 'config', 'leads'] as $check) {
            ErrorMonitor::setState('health_alert:' . $check, '2026-12-16 00:00:00');
        }
        $this->at('14:00');
    }

    private function at(string $lagos): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-12-15 {$lagos}", 'Africa/Lagos'));
    }

    private function sync(): void
    {
        $this->artisan('mail:sync')->assertSuccessful();
    }

    /** What the scheduler runs between two times: mail:sync every minute, the monitor's mail part every five */
    private function minutes(int $from, int $to): void
    {
        for ($m = $from; $m <= $to; $m++) {
            $this->at(sprintf('14:%02d', $m));
            $this->sync();
            if ($m % 5 === 0) {
                $this->monitor();
            }
        }
    }

    private function monitor(): void
    {
        MailOutage::probe();
        MonitorAlerts::newErrors();
        MonitorAlerts::health();
    }

    private function noAnswer(): TransportException
    {
        return new TransportException('Connection could not be established with host "ssl://' . self::HOST . ':465": stream_socket_client(): Unable to connect to ssl://' . self::HOST . ':465 (Connection timed out)');
    }

    private function bells(): array
    {
        return DB::table('notifications')->orderBy('created_at')->pluck('title')->all();
    }

    private function email(): array
    {
        return collect(HealthChecks::all())->firstWhere('key', 'email');
    }

    private function errors(): \Illuminate\Support\Collection
    {
        return DB::table('monitor_error_groups')->orderBy('id')->get();
    }

    public function test_an_outage_is_one_error_and_one_notification_and_closes_itself(): void
    {
        foreach (['tom', 'sales', 'leads'] as $name) {
            $this->mailbox("{$name}@jbspraxis.com");
        }
        $this->sync();
        $this->server->down = fn () => true;
        $this->smtp->fails = $this->noAnswer();

        $this->minutes(1, 10);
        $this->assertSame([], $this->bells(), '9 minutes: nobody is told');
        $this->assertCount(0, $this->errors());
        $this->assertSame('warn', $this->email()['state']);
        $this->assertStringContainsString(self::HOST . ' has not answered since Tue 15 Dec, 14:01 (Lagos time).', $this->email()['detail']);

        $this->minutes(11, 40);
        $this->assertSame(['Email is down'], $this->bells());
        $this->assertStringContainsString('has not answered since 14:01 (Lagos time), so HQ cannot', DB::table('notifications')->value('message'));
        $error = $this->errors()->sole();
        $this->assertSame(['new', 1], [$error->status, (int) $error->occurrences]);
        $this->assertStringContainsString('did not answer for 10 minutes', ErrorMonitor::explain($error));
        $this->assertSame('bad', $this->email()['state']);
        $this->assertSame(['active'], MailAccount::distinct()->pluck('status')->all(), 'no mailbox asks for its password');

        $this->server->down = null;
        $this->smtp->fails = null;
        $this->minutes(41, 45);
        $error = $this->errors()->sole();
        $this->assertSame('fixed', $error->status);
        $this->assertStringContainsString(self::HOST . ' answered again after 40 minutes. Closed by itself.', $error->notes);
        $this->assertSame('ok', $this->email()['state']);
        $this->assertSame([], MailOutage::open());
        $this->assertSame(['Email is down'], $this->bells());
        $this->assertSame([], $this->logged);
        $this->assertSame([], $this->smtp->sent, 'no alert email about it, during or after');

        // Another day's outage is told again, on the same entry
        $this->server->down = fn () => true;
        $this->minutes(46, 57);
        $this->assertSame(['Email is down', 'Email is down'], $this->bells());
        $this->assertSame(['new', 2], [$this->errors()->sole()->status, (int) $this->errors()->sole()->occurrences]);
    }

    public function test_a_gap_shorter_than_ten_minutes_leaves_no_trace(): void
    {
        $this->mailbox('tom@jbspraxis.com');
        $this->server->down = fn () => true;
        $this->minutes(1, 9);
        $this->server->down = null;
        $this->minutes(10, 10);
        $this->server->down = fn () => true;
        $this->minutes(11, 19);

        $this->assertSame([], $this->bells());
        $this->assertCount(0, $this->errors());
        $this->assertSame([], $this->logged);
    }

    public function test_a_wrong_password_on_one_mailbox_is_not_an_outage_and_shows_at_once(): void
    {
        $tom = $this->mailbox('tom@jbspraxis.com');
        $sales = $this->mailbox('sales@jbspraxis.com');
        $this->server->setPassword('sales@jbspraxis.com', 'changed');

        $this->sync();

        $this->assertSame(['active', 'needs_reconnect'], [$tom->refresh()->status, $sales->refresh()->status]);
        $this->assertSame([], MailOutage::open());
        $this->assertSame('ok', $this->email()['state']);
    }

    public function test_one_mailbox_that_keeps_failing_alone_is_logged_once_as_its_own_trouble(): void
    {
        $this->mailbox('tom@jbspraxis.com');
        $this->mailbox('sales@jbspraxis.com');
        $this->server->down = fn (string $username) => $username === 'sales@jbspraxis.com';

        $this->minutes(1, 9);
        $this->assertSame([], $this->logged);
        $this->minutes(10, 30);
        $this->assertSame(['Mail sync: server problem'], $this->logged);
        $this->assertNotContains('Email is down', $this->bells());

        // Fine again, then failing again: told again
        $this->server->down = null;
        $this->minutes(31, 31);
        $this->server->down = fn (string $username) => $username === 'sales@jbspraxis.com';
        $this->minutes(32, 45);
        $this->assertCount(2, $this->logged);
    }

    public function test_a_mailbox_failing_just_after_an_outage_starts_its_own_count(): void
    {
        $this->mailbox('tom@jbspraxis.com');
        $this->mailbox('sales@jbspraxis.com');
        $this->server->down = fn () => true;
        $this->minutes(1, 20);
        $this->server->down = fn (string $username) => $username === 'sales@jbspraxis.com';
        $this->minutes(21, 25);

        $this->assertSame([], $this->logged);
        $this->assertSame('fixed', $this->errors()->sole()->status);
    }

    public function test_two_server_names_that_stop_together_are_one_outage(): void
    {
        $this->mailbox('tom@jbspraxis.com');
        $other = $this->mailbox('team@jbspraxis.com');
        $other->forceFill(['imap_host' => 'mail.lpc.test'])->save();
        $this->server->down = fn () => true;
        $this->minutes(1, 20);
        $this->assertSame(['Email is down'], $this->bells());
        $this->assertCount(1, $this->errors());

        $this->server->down = fn (string $username, array $settings) => $settings['imap_host'] === 'mail.lpc.test';
        $this->minutes(21, 22);
        $this->assertSame('new', $this->errors()->sole()->status, 'one of the two is still down');
        $this->assertStringStartsWith('mail.lpc.test has not answered', $this->email()['detail']);
        $this->server->down = null;
        $this->minutes(23, 23);
        $this->assertSame('fixed', $this->errors()->sole()->status);
    }

    public function test_when_only_sending_fails_the_alert_goes_to_phones_and_no_error_is_recorded_about_the_email(): void
    {
        $this->smtp->fails = $this->noAnswer();
        ErrorMonitor::record(['source' => 'exception', 'level' => 'error', 'message' => 'Undefined index: total']);

        $this->monitor();
        $this->assertSame(['New errors in HQ'], $this->bells());
        $this->assertSame([], $this->logged);
        $this->assertSame([self::HOST], array_column(MailOutage::open(), 'host'));

        // While it is down HQ only looks whether it is back; it does not try to email again
        ErrorMonitor::record(['source' => 'exception', 'level' => 'error', 'message' => 'Undefined index: name']);
        $tries = $this->smtp->tries;
        $this->at('14:05');
        $this->monitor();
        $this->assertSame($tries + 1, $this->smtp->tries);
        $this->at('14:10');
        $this->monitor();
        $this->assertSame(['New errors in HQ', 'New errors in HQ', 'Email is down'], $this->bells());
        $this->assertSame(1, $this->errors()->where('source', 'monitor')->count());

        $this->smtp->fails = null;
        $this->at('14:15');
        $this->monitor();
        $this->assertSame('fixed', $this->errors()->firstWhere('source', 'monitor')->status);
        $this->assertSame([], $this->logged);
    }

    public function test_an_alert_email_the_server_refuses_is_still_recorded(): void
    {
        foreach (['Expected response code "235" but got code "535", with message "535 Incorrect authentication data".', 'Expected response code "250" but got code "550", with message "550 Sender refused".'] as $answer) {
            $this->smtp->fails = new TransportException($answer);
            ErrorMonitor::record(['source' => 'exception', 'level' => 'error', 'message' => 'Error about ' . md5($answer) . 'x']);
            MonitorAlerts::newErrors();
        }

        $this->assertSame(['Monitor: alert email failed', 'Monitor: alert email failed'], $this->logged);
        $this->assertSame([], MailOutage::open());
    }

    public function test_an_invoice_email_lost_to_the_outage_waits_for_the_server_before_it_is_alerted(): void
    {
        $this->smtp->fails = $this->noAnswer();
        ErrorMonitor::record(['source' => 'log', 'level' => 'error', 'message' => 'Invoice email failed', 'context' => ['message' => $this->noAnswer()->getMessage()]]);

        foreach (['14:00', '14:05', '14:10', '14:15'] as $time) {
            $this->at($time);
            $this->monitor();
        }
        $this->assertSame(['Email is down'], $this->bells());

        $this->smtp->fails = null;
        $this->at('14:20');
        $this->monitor();
        $this->assertContains('New errors in HQ', $this->bells(), 'the invoice never left: someone must send it again');
        $this->assertCount(1, array_keys($this->bells(), 'Email is down', true));
        $this->assertNotNull($this->errors()->firstWhere('message', 'Invoice email failed')->alerted_at);
    }

    public function test_many_emails_lost_to_an_outage_do_not_hide_a_new_error_behind_them(): void
    {
        $this->smtp->fails = $this->noAnswer();
        ErrorMonitor::record(['source' => 'log', 'level' => 'error', 'message' => 'A new error in the invoices']);
        $this->at('14:01');
        foreach (['Invoice', 'Receipt', 'Welcome', 'Reminder', 'Letter', 'Quote', 'Report', 'Booking', 'Contract', 'Invite', 'Statement', 'Notice'] as $kind) {
            ErrorMonitor::record(['source' => 'log', 'level' => 'error', 'message' => "{$kind} email failed", 'context' => ['message' => $this->noAnswer()->getMessage()]]);
        }

        // The error is the oldest of 13
        $this->assertSame(1, MonitorAlerts::newErrors());
        $this->assertSame(['A new error in the invoices'], $this->errors()->whereNotNull('alerted_at')->pluck('message')->all());
    }

    public function test_the_daily_report_and_the_cron_alarm_reach_phones_when_they_cannot_be_emailed(): void
    {
        $this->smtp->fails = $this->noAnswer();
        $this->at('08:00');
        $this->assertFalse(MonitorAlerts::digest());
        $this->assertSame(['Today’s HQ report could not be emailed'], $this->bells());

        $files = Cache::store('file');
        $files->forget('monitor_watchdog_checked');
        $files->forget('monitor_watchdog_alerted');
        try {
            ErrorMonitor::setState('heartbeat', now()->subHour()->toDateTimeString());
            (new MonitorWatchdog())->terminate(Request::create('/'), new Response());
        } finally {
            $files->forget('monitor_watchdog_checked');
            $files->forget('monitor_watchdog_alerted');
        }
        $this->assertContains('Scheduled jobs have stopped', $this->bells());
        $this->assertSame([], $this->logged);
    }

    public function test_an_ignored_outage_stays_quiet_and_a_disconnected_mailbox_is_forgotten(): void
    {
        $tom = $this->mailbox('tom@jbspraxis.com');
        $this->server->down = fn () => true;
        $this->minutes(1, 11);
        DB::table('monitor_error_groups')->update(['status' => 'ignored']);
        DB::table('notifications')->delete();
        $this->server->down = null;
        $this->minutes(12, 12);
        $this->server->down = fn () => true;
        $this->minutes(13, 30);
        $this->assertSame([], $this->bells());
        $this->assertSame('ignored', $this->errors()->sole()->status);

        $tom->delete();
        MailOutage::probe();
        $this->assertSame([], MailOutage::open());
    }

    public function test_the_servers_own_trouble_is_not_read_as_a_wrong_password(): void
    {
        $reason = fn (string $text) => MailSendException::from(new TransportException($text))->reason;

        $this->assertSame('temporary', $reason('Expected response code "235" but got code "454", with message "454 4.7.0 Temporary authentication failure".'));
        $this->assertSame('auth', $reason('Expected response code "235" but got code "535", with message "535 Incorrect authentication data".'));
        $this->assertSame('rejected', $reason('Expected response code "250" but got code "550", with message "550 Relaying refused".'));
        $this->assertSame('unreachable', $reason($this->noAnswer()->getMessage()));
    }
}
