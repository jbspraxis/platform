<?php

namespace App\Support\Demos;

use App\Mail\DemoOpenedMail;
use App\Models\Demos\Demo;
use App\Models\Demos\DemoLink;
use App\Models\Demos\DemoVisit;
use App\Models\User;
use App\Support\SignIn\DeviceName;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Personal demo links (docs/DEMO_LINKS.md). A link opens one clickable concept on demo.jbspraxis.com/{slug}
 * through the gate, which asks HQ about every link it is shown. The rules, once:
 *
 * - **The token is the only secret.** 32 random letters and digits, checked for shape before any query, so a
 *   wild string never reaches the database.
 * - **A link is active, stopped or expired.** Stopped is final (re-issue makes a new token); an expired link
 *   comes back when its date is extended. A demo switched off stops every link it has.
 * - **Every opening is recorded** with its time, IP address and device for 90 days (the owner's decision of
 *   1 Dec 2026), and the first opening of each link rings the bell and emails the owners and whoever made it.
 *
 * Dates are chosen as days in Lagos: a link "until 16 Dec" works to the end of 16 Dec, Lagos time.
 */
final class DemoLinks
{
    public const TOKEN_LENGTH = 32;

    public const TIMEZONE = 'Africa/Lagos';

    /** How far ahead a link may be set, in days */
    public const MAX_DAYS = 365;

    // ------------------------------------------------------------------ making and changing links

    /**
     * @param  array{recipient_name: string, recipient_email?: ?string, recipient_phone?: ?string, organization_id?: ?string, expires_on?: ?string}  $attributes
     */
    public static function create(Demo $demo, array $attributes, User $by): DemoLink
    {
        $name = trim((string) ($attributes['recipient_name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Say whom the link is for.');
        }

        $link = DemoLink::create([
            'demo_id' => $demo->id,
            'token' => self::newToken(),
            'recipient_name' => Str::limit($name, 150, ''),
            'recipient_email' => self::blankToNull($attributes['recipient_email'] ?? null, 190),
            'recipient_phone' => self::blankToNull($attributes['recipient_phone'] ?? null, 40),
            'organization_id' => self::blankToNull($attributes['organization_id'] ?? null, 36) ?? $demo->organization_id,
            'expires_at' => self::endOfDay($attributes['expires_on'] ?? self::defaultExpiryDate()),
            'created_by' => $by->id,
        ]);

        self::audit('DEMO_LINK_CREATED', 'Made a ' . $demo->title . ' link for ' . $link->recipient_name
            . ', until ' . self::day($link->expires_at), $link);

        return $link;
    }

    /** Moves the end to the end of $date (Y-m-d, Lagos). Stopped links stay stopped: re-issue them instead. */
    public static function extendTo(DemoLink $link, string $date, User $by): DemoLink
    {
        if ($link->stopped_at !== null) {
            throw new InvalidArgumentException('This link was stopped. Re-issue it to send a new one.');
        }

        $until = self::endOfDay($date);
        if ($until->isPast()) {
            throw new InvalidArgumentException('Choose a date from today on.');
        }

        $link->forceFill(['expires_at' => $until])->save();
        self::audit('DEMO_LINK_EXTENDED', 'Extended the ' . $link->demo->title . ' link for ' . $link->recipient_name
            . ' to ' . self::day($until), $link);

        return $link;
    }

    /** +7 or +15 days: from its current end, or from today when it has already ended */
    public static function extendBy(DemoLink $link, int $days, User $by): DemoLink
    {
        $from = $link->expires_at && $link->expires_at->isFuture() ? $link->expires_at : now();
        $date = $from->copy()->timezone(self::TIMEZONE)->addDays($days)->toDateString();

        return self::extendTo($link, $date, $by);
    }

    public static function stop(DemoLink $link, User $by): DemoLink
    {
        if ($link->stopped_at !== null) {
            return $link;
        }

        $link->forceFill(['stopped_at' => now(), 'stopped_by' => $by->id])->save();
        self::audit('DEMO_LINK_STOPPED', 'Stopped the ' . $link->demo->title . ' link for ' . $link->recipient_name, $link);

        return $link;
    }

    /**
     * A new token for the same person, ending on the later of the old date and the usual 15 days from today; the
     * old link is stopped and points at the new one.
     */
    public static function reissue(DemoLink $link, User $by): DemoLink
    {
        return DB::transaction(function () use ($link, $by) {
            $default = self::endOfDay(self::defaultExpiryDate());
            $until = $link->expires_at && $link->expires_at->gt($default) ? $link->expires_at : $default;

            $new = DemoLink::create([
                'demo_id' => $link->demo_id,
                'token' => self::newToken(),
                'recipient_name' => $link->recipient_name,
                'recipient_email' => $link->recipient_email,
                'recipient_phone' => $link->recipient_phone,
                'organization_id' => $link->organization_id,
                'expires_at' => $until,
                'created_by' => $by->id,
            ]);

            $link->forceFill([
                'stopped_at' => $link->stopped_at ?? now(),
                'stopped_by' => $link->stopped_by ?? $by->id,
                'replaced_by' => $new->id,
            ])->save();

            self::audit('DEMO_LINK_REISSUED', 'Re-issued the ' . $link->demo->title . ' link for ' . $link->recipient_name
                . ' (the old one is stopped), until ' . self::day($until), $new);

            return $new;
        });
    }

    public static function url(DemoLink $link): string
    {
        $slug = $link->relationLoaded('demo') ? $link->demo->slug : Demo::query()->whereKey($link->demo_id)->value('slug');

        return config('demos.gate_url') . '/' . $slug . '/k/' . $link->token;
    }

    /** 32 random letters and digits, and never one that is already out there */
    public static function newToken(): string
    {
        do {
            $token = Str::random(self::TOKEN_LENGTH);
        } while (DemoLink::query()->where('token', $token)->exists());

        return $token;
    }

    public static function defaultExpiryDate(): string
    {
        return now()->timezone(self::TIMEZONE)->addDays((int) config('demos.link_days', 15))->toDateString();
    }

    /** The last second of a Lagos day, as a UTC moment */
    public static function endOfDay(string $date): Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new InvalidArgumentException('Choose a date.');
        }

        $end = Carbon::createFromFormat('Y-m-d', $date, self::TIMEZONE)->endOfDay();
        if ($end->gt(now()->addDays(self::MAX_DAYS + 1))) {
            throw new InvalidArgumentException('Choose a date within a year.');
        }

        return $end->utc()->startOfSecond();
    }

    // ------------------------------------------------------------------ what the gate asks

    /**
     * The link a slug and token name, whatever its state, or null when there is none. Both are checked for shape
     * first, so a wild string never reaches the database.
     */
    public static function find(string $slug, string $token): ?DemoLink
    {
        if (! preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $slug) || ! preg_match('/^[A-Za-z0-9]{' . self::TOKEN_LENGTH . '}$/', $token)) {
            return null;
        }

        $link = DemoLink::query()->with('demo')->where('token', $token)->first();

        return $link && $link->demo && $link->demo->slug === $slug ? $link : null;
    }

    /**
     * The gate was handed a link: say whether it opens, and record the opening when it does.
     *
     * @return array<string, mixed>
     */
    public static function open(string $slug, string $token, ?string $ip, ?string $agent): array
    {
        $link = self::find($slug, $token);
        $answer = self::answer($link);
        if (! $answer['ok']) {
            return $answer;
        }

        $now = now();
        $ip = self::cleanIp($ip);
        $agent = self::blankToNull($agent, 400);
        $device = self::device($agent);

        // Only one request can be the first: the row changes once, whoever gets there first
        $first = DemoLink::query()->whereKey($link->id)->whereNull('first_opened_at')->update(['first_opened_at' => $now]) === 1;

        DemoLink::query()->whereKey($link->id)->update([
            'opens' => DB::raw('opens + 1'),
            'last_opened_at' => $now,
            'last_ip' => $ip,
            'last_device' => $device,
            'updated_at' => $now,
        ]);

        DemoVisit::create([
            'demo_link_id' => $link->id,
            'ip' => $ip,
            'device' => $device,
            'user_agent' => $agent,
            'created_at' => $now,
        ]);

        if ($first) {
            self::firstOpen($link->fresh(['demo']), $ip, $device);
        }

        return $answer;
    }

    /**
     * The gate re-checks a link it let in a while ago: the same answer as open(), recording nothing.
     *
     * @return array<string, mixed>
     */
    public static function check(string $slug, string $token): array
    {
        return self::answer(self::find($slug, $token));
    }

    /** @return array<string, mixed> */
    private static function answer(?DemoLink $link): array
    {
        if (! $link) {
            return ['ok' => false, 'reason' => 'unknown'];
        }

        $status = $link->status();
        if ($status !== DemoLink::ACTIVE) {
            return ['ok' => false, 'reason' => $status];
        }

        return [
            'ok' => true,
            'link_id' => $link->id,
            'expires_at' => $link->expires_at->toIso8601String(),
            'label' => $link->demo->title,
        ];
    }

    // ------------------------------------------------------------------ the first opening

    /** The bell and an email for the owners and for whoever made the link; the email goes once the gate has its answer */
    private static function firstOpen(DemoLink $link, ?string $ip, ?string $device): void
    {
        $owners = DB::table('users')->join('staff_roles', 'staff_roles.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'staff_roles.role_id')
            ->where('roles.audience', 'staff')->where('roles.is_protected', 1)->whereNull('roles.deleted_at')
            ->where('users.status', 'Active')->whereNull('users.deleted_at')->pluck('users.id')->all();
        $maker = DB::table('users')->where('id', $link->created_by)->where('status', 'Active')->whereNull('deleted_at')->value('id');

        $people = User::query()->whereIn('id', array_values(array_unique(array_filter([...$owners, $maker]))))->get();
        if ($people->isEmpty()) {
            return;
        }

        $title = Str::limit($link->demo->title . ' opened', 150, '…');
        $message = $link->recipient_name . ' opened their demo link for the first time'
            . ($device ? ', on ' . $device : '') . ($ip ? ' (' . $ip . ')' : '') . '.';

        rescue(fn () => DB::table('notifications')->insert($people->map(fn (User $user) => [
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'title' => $title,
            'message' => Str::limit($message, 500, '…'),
            'link_url' => route('hq.crm.demo-links', ['link' => $link->id], false),
            // notifications.type is an enum (System, Financial, Project, Message, QA_Update)
            'type' => 'System',
            'is_read' => 0,
            'created_at' => now(),
        ])->all()), null, false);

        $at = $link->first_opened_at ?? now();
        // Sent once the gate has its answer, so a slow mail server never holds up the visitor. Guarded, because a
        // long-lived app (tests, a worker) runs every terminating callback again at each later request.
        $sent = false;
        app()->terminating(function () use ($people, $link, $ip, $device, $at, &$sent) {
            if ($sent) {
                return;
            }
            $sent = true;
            foreach ($people as $user) {
                if (! $user->email) {
                    continue;
                }
                try {
                    Mail::to($user->email)->send(DemoOpenedMail::firstOpen(
                        $link->demo->title, $link->recipient_name, $user->first_name, $at, $ip, $device, $link->id,
                    )->locale('en'));
                } catch (Throwable $e) {
                    Log::error('Demo link first-open email failed', ['link' => $link->id, 'message' => $e->getMessage()]);
                }
            }
        });
    }

    // ------------------------------------------------------------------ keeping 90 days

    /** Removes visits older than the 90 days, and the last IP and device of links not opened since. Returns visits removed. */
    public static function prune(): int
    {
        $before = now()->subDays((int) config('demos.visit_days', 90));

        $removed = 0;
        do {
            $batch = DemoVisit::query()->where('created_at', '<', $before)->limit(1000)->delete();
            $removed += $batch;
        } while ($batch > 0);

        DemoLink::query()->where('last_opened_at', '<', $before)
            ->where(fn ($q) => $q->whereNotNull('last_ip')->orWhereNotNull('last_device'))
            ->update(['last_ip' => null, 'last_device' => null]);

        return $removed;
    }

    // ------------------------------------------------------------------ small helpers

    /** "iPhone · Safari", or "Unknown device" for an agent that names neither */
    public static function device(?string $agent): ?string
    {
        if (trim((string) $agent) === '') {
            return null;
        }
        $name = DeviceName::from($agent);

        return $name === 'Passkey' ? 'Unknown device' : $name;
    }

    public static function day(?CarbonInterface $at): string
    {
        return $at ? $at->copy()->timezone(self::TIMEZONE)->format('j M Y') : '—';
    }

    private static function cleanIp(?string $ip): ?string
    {
        $ip = trim((string) $ip);

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    private static function audit(string $action, string $description, DemoLink $link): void
    {
        rescue(fn () => DB::table('system_audit_logs')->insert([
            'user_id' => Auth::id(),
            'action' => $action,
            'description' => Str::limit($description, 1900, ''),
            'target_table' => 'demo_links',
            'target_id' => $link->id,
            'new_values' => null,
            'ip_address' => request()?->ip(),
            'created_at' => now(),
        ]), null, false);
    }

    private static function blankToNull(mixed $value, int $limit): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : Str::limit($value, $limit, '');
    }
}
