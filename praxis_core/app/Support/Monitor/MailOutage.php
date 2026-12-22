<?php

namespace App\Support\Monitor;

use App\Models\Mail\MailAccount;
use App\Support\Mail\MailSendException;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Throwable;

/**
 * One alert per mail outage (docs/MAIL.md, "When the mail server is down"). In December 2026 mail.jbspraxis.com stopped
 * answering four times and HQ recorded 236 errors about it, plus one for each alert email it could not send.
 *
 * Now a failed connection is only noted here. When a server has not answered for `mail_client.outage_after` minutes,
 * HQ records one error and sends one bell and phone notification (never an email: that is what is broken). When it
 * answers again the error is marked fixed by itself. A shorter gap leaves no trace.
 *
 *   down('imap'|'smtp', $host, $error)   it did not answer (MailSync, MonitorAlerts, probe)
 *   up('imap'|'smtp', $host)             it answered, whatever it said
 *   mailboxDown($account) / mailboxUp()  one mailbox that keeps failing while its server answers the others
 *   sendingFailed($e) / sendingWorked()  an email of HQ's own (MonitorAlerts)
 *   explains($group)                     this "… email failed" error is the outage's doing: no alert of its own
 *   probe()                              every 5 minutes (monitor:run): is the outgoing server back?
 *   open()                               the servers not answering now, for System health
 *
 * A refused password is never an outage: the mailbox still turns "needs its password" at once.
 * Nothing here throws: mail and the monitor must keep working when it fails.
 */
final class MailOutage
{
    private const STATE = 'mail_outage';

    /** Two servers that stopped within this many minutes of each other are one outage (the same machine, two names) */
    private const SAME_OUTAGE = 15;

    public static function down(string $service, string $host, string $error): void
    {
        self::change(function (array &$state) use ($service, $host, $error) {
            $server = &$state['servers'][self::host($host)];
            $server['since'] ??= now()->toIso8601String();
            $server['services'][$service] ??= now()->toIso8601String();
            $server['error'] = mb_substr($error, 0, 300);
            $server['group'] ??= null;
            unset($server);
            self::tell($state);
        });
    }

    public static function up(string $service, string $host): void
    {
        $host = self::host($host);
        if (! isset(self::state()['servers'][$host]['services'][$service])) {
            return; // the usual case, every minute: nothing to write
        }
        self::change(function (array &$state) use ($service, $host) {
            unset($state['servers'][$host]['services'][$service]);
            if (empty($state['servers'][$host]['services'])) {
                self::close($state, $host);
            }
        });
    }

    /**
     * This mailbox could not be read. True once, when it has kept failing for as long as an outage takes to be told
     * and its server is not down: the trouble is this mailbox's own, so the caller logs it.
     */
    public static function mailboxDown(MailAccount $account): bool
    {
        return (bool) self::change(function (array &$state) use ($account) {
            $host = self::host((string) $account->imap_host);
            $box = $state['mailboxes'][$account->id] ?? ['since' => now()->toIso8601String(), 'told' => false];
            // While another mailbox still gets an answer, the server's own count starts again every minute
            $serverSince = $state['servers'][$host]['since'] ?? null;
            $serverDown = $serverSince !== null && Carbon::parse($serverSince)->lte(Carbon::parse($box['since']));
            $tell = ! $box['told'] && ! $serverDown && self::longEnough($box['since']);
            $state['mailboxes'][$account->id] = ['host' => $host, 'since' => $box['since'], 'told' => $box['told'] || $tell];

            return $tell;
        });
    }

    public static function mailboxUp(MailAccount $account): void
    {
        self::up('imap', (string) $account->imap_host);
        if (isset(self::state()['mailboxes'][$account->id])) {
            self::change(function (array &$state) use ($account) {
                unset($state['mailboxes'][$account->id]);
            });
        }
    }

    /** HQ's own outgoing mail server (config/mail.php), or null when the mailer has none (log, array) */
    public static function outgoingHost(): ?string
    {
        $mailer = config('mail.mailers.' . config('mail.default'));

        return ($mailer['transport'] ?? null) === 'smtp' && ! empty($mailer['host']) ? (string) $mailer['host'] : null;
    }

    /**
     * An email of HQ's own could not be sent. True when that is the server not answering (noted here); false when it
     * answered and refused, which is an error of its own.
     */
    public static function sendingFailed(Throwable $e): bool
    {
        $host = self::outgoingHost();
        if ($host === null || ! $e instanceof TransportExceptionInterface) {
            return false;
        }
        if (! in_array(MailSendException::from($e)->reason, ['unreachable', 'temporary'], true)) {
            self::up('smtp', $host);

            return false;
        }
        self::down('smtp', $host, $e->getMessage());

        return true;
    }

    public static function sendingWorked(): void
    {
        if ($host = self::outgoingHost()) {
            self::up('smtp', $host);
        }
    }

    /** HQ's outgoing server is marked down (probe() has just looked, in monitor:run): an email would only wait and fail */
    public static function sendingIsDown(): bool
    {
        $host = self::outgoingHost();

        return $host !== null && isset(self::state()['servers'][self::host($host)]['services']['smtp']);
    }

    /**
     * An error like "Invoice email failed" that only says the mail server did not answer. True while it still does not:
     * the outage has its own alert. When the server answers, the error is alerted like any other, since that email is lost.
     */
    public static function explains(object $group): bool
    {
        if (self::outgoingHost() === null || ! str_contains((string) $group->message, 'email failed')) {
            return false;
        }
        $context = json_decode((string) DB::table('monitor_error_events')->where('group_id', $group->id)->orderByDesc('id')->value('context'), true);
        if (MailSendException::from(new \RuntimeException((string) ($context['message'] ?? '')))->reason !== 'unreachable') {
            return false;
        }
        if (! self::sendingIsDown()) {
            self::tryOutgoing();
        }

        return self::sendingIsDown();
    }

    /**
     * Receiving is tried every minute by mail:sync, but HQ may send nothing for hours: while the outgoing server is
     * marked down, connect to it (no email is sent). Servers and mailboxes HQ no longer reads are forgotten.
     */
    public static function probe(): void
    {
        $state = self::state();
        if (! $state['servers'] && ! $state['mailboxes']) {
            return;
        }

        try {
            $outgoing = self::outgoingHost();
            foreach ($state['servers'] as $host => $server) {
                if (isset($server['services']['smtp'])) {
                    if ($outgoing === null || self::host($outgoing) !== $host) {
                        self::up('smtp', $host);
                    } else {
                        self::tryOutgoing();
                    }
                }
                if (isset($server['services']['imap']) && ! MailAccount::where('status', 'active')->where('imap_host', $host)->exists()) {
                    self::up('imap', $host);
                }
            }
            $active = MailAccount::where('status', 'active')->whereIn('id', array_keys($state['mailboxes']))->pluck('id')->all();
            if ($gone = array_diff(array_keys($state['mailboxes']), $active)) {
                self::change(function (array &$state) use ($gone) {
                    $state['mailboxes'] = array_diff_key($state['mailboxes'], array_flip($gone));
                });
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return list<array{host: string, since: CarbonInterface, services: list<string>, told: bool, group: ?int}> */
    public static function open(): array
    {
        $open = [];
        foreach (self::state()['servers'] as $host => $s) {
            $open[] = ['host' => (string) $host, 'since' => Carbon::parse($s['since']), 'services' => array_keys($s['services'] ?? []),
                'told' => ! empty($s['group']), 'group' => $s['group'] ?? null];
        }

        return $open;
    }

    /** "mail.jbspraxis.com has not answered since Mon 15 Dec, 14:05 (Lagos time)." */
    public static function describe(array $outage): string
    {
        return "{$outage['host']} has not answered since " . $outage['since']->copy()->tz('Africa/Lagos')->format('D j M, H:i') . ' (Lagos time).';
    }

    // ------------------------------------------------------------------------------------------------------------

    /** Records and announces every outage old enough that nobody has been told about */
    private static function tell(array &$state): void
    {
        foreach ($state['servers'] as $host => &$server) {
            if (! empty($server['group']) || ! self::longEnough($server['since'])) {
                continue;
            }
            foreach ($state['servers'] as $other) {
                if (! empty($other['group']) && abs(Carbon::parse($other['since'])->diffInMinutes(Carbon::parse($server['since']))) <= self::SAME_OUTAGE) {
                    $server['group'] = $other['group'];

                    continue 2;
                }
            }

            $what = match (array_keys($server['services'])) {
                ['smtp'] => 'send',
                ['imap'] => 'receive',
                default => 'send or receive',
            };
            // Announced here, so newErrors() must not send a second alert (or an email that cannot leave)
            $server['group'] = DB::transaction(function () use ($host, $server) {
                $id = ErrorMonitor::record([
                    'source' => 'monitor', 'level' => 'error', 'occurred_at' => now(),
                    'message' => "Mail outage: {$host} stopped answering, so HQ cannot send or receive email through it.",
                    'context' => ['since' => $server['since'], 'services' => array_keys($server['services']), 'error' => $server['error']],
                ]);
                DB::table('monitor_error_groups')->where('id', $id)->update(['alerted_at' => now()]);

                return $id;
            });
            if (DB::table('monitor_error_groups')->where('id', $server['group'])->value('status') === 'ignored') {
                continue; // someone chose not to hear about this server
            }
            $told = MonitorAlerts::notifyStaff('Email is down', "{$host} has not answered since "
                . Carbon::parse($server['since'])->tz('Africa/Lagos')->format('H:i') . " (Lagos time), so HQ cannot {$what} email there. HQ keeps trying, and closes this by itself when it answers.");
            if (! $told) {
                DB::table('monitor_error_groups')->where('id', $server['group'])->update(['alerted_at' => null]); // newErrors() tries
            }
        }
    }

    /** The server answers again: forget it, and mark the outage's error fixed unless another server still shares it */
    private static function close(array &$state, string $host): void
    {
        $server = $state['servers'][$host];
        unset($state['servers'][$host]);
        foreach ($state['mailboxes'] as &$box) {
            // Its failures were the server's: count its own from now
            if (($box['host'] ?? null) === $host && Carbon::parse($box['since'])->gte(Carbon::parse($server['since']))) {
                $box['since'] = now()->toIso8601String();
            }
        }
        unset($box);

        $group = $server['group'] ?? null;
        if (! $group || in_array($group, array_column($state['servers'], 'group'), true)) {
            return;
        }

        $row = DB::table('monitor_error_groups')->where('id', $group)->first(['id', 'status', 'notes']);
        if ($row && in_array($row->status, ['new', 'investigating'], true)) {
            $lasted = Carbon::parse($server['since'])->diffForHumans(now(), ['syntax' => CarbonInterface::DIFF_ABSOLUTE, 'parts' => 2]);
            DB::table('monitor_error_groups')->where('id', $group)->update([
                'status' => 'fixed',
                'notes' => trim(($row->notes ?? '') . "\n[" . now()->format('Y-m-d H:i') . "] {$host} answered again after {$lasted}. Closed by itself."),
                'updated_at' => now(),
            ]);
        }
    }

    private static function tryOutgoing(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        if (! $transport instanceof SmtpTransport) {
            self::sendingWorked();

            return;
        }
        $stream = $transport->getStream();
        $timeout = $stream instanceof SocketStream ? $stream->getTimeout() : null;
        try {
            $timeout === null ?: $stream->setTimeout((float) config('mail_client.timeout', 20));
            $transport->start();
            self::sendingWorked();
        } catch (Throwable $e) {
            self::sendingFailed($e);
        } finally {
            rescue(fn () => $transport->stop(), null, false);
            $timeout === null ?: $stream->setTimeout($timeout);
        }
    }

    private static function longEnough(string $since): bool
    {
        return Carbon::parse($since)->lte(now()->subMinutes((int) config('mail_client.outage_after', 10)));
    }

    private static function host(string $host): string
    {
        return mb_substr(strtolower(trim($host)), 0, 190);
    }

    /** @return array{servers: array<string, array>, mailboxes: array<string, array>} */
    private static function state(): array
    {
        $state = rescue(fn () => json_decode((string) ErrorMonitor::state(self::STATE, ''), true), null, false);

        return ['servers' => $state['servers'] ?? [], 'mailboxes' => $state['mailboxes'] ?? []];
    }

    /** mail:sync, monitor:run and "Refresh" may all report at once: one change at a time */
    private static function change(callable $work): mixed
    {
        try {
            return Cache::lock('mail-outage', 30)->block(5, function () use ($work) {
                $state = self::state();
                $before = $state;
                $answer = $work($state);
                if ($state !== $before) {
                    ErrorMonitor::setState(self::STATE, json_encode($state));
                }

                return $answer;
            });
        } catch (LockTimeoutException) {
            return null; // the next try, a minute later, tells it
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
