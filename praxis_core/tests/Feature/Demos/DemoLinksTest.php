<?php

namespace Tests\Feature\Demos;

use App\Livewire\Hq\Demos\DemoLinks as DemoLinksScreen;
use App\Mail\DemoOpenedMail;
use App\Models\Demos\Demo;
use App\Models\Demos\DemoLink;
use App\Models\Demos\DemoVisit;
use App\Models\User;
use App\Support\Demos\DemoLinks;
use App\Support\Hosts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\UsesThrowawayDatabase;
use Tests\TestCase;

/**
 * Demo links (docs/DEMO_LINKS.md): personal links to concepts on demo.jbspraxis.com, asked about by the gate.
 *
 * What matters: only the gate (holding DEMO_GATE_KEY) may ask; a stopped, expired or unknown link never opens and
 * records nothing; every opening is recorded with its time, IP address and device, and the first one rings the bell
 * and emails the owners and the maker, once; extend, stop and re-issue do what they say; visits go after 90 days.
 */
class DemoLinksTest extends TestCase
{
    use UsesThrowawayDatabase;

    private const KEY = 'test-demo-gate-key-0123456789abcdef';

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['demos.gate_key' => self::KEY, 'demos.gate_url' => 'https://demo.jbspraxis.com']);
        RateLimiter::clear('demo-gate:127.0.0.1');
    }

    private function btg(): Demo
    {
        return Demo::query()->where('slug', 'btg')->firstOrFail();
    }

    private function link(?User $by = null, array $attributes = []): DemoLink
    {
        $by ??= $this->staff('owner', ['owner']);

        return DemoLinks::create($this->btg(), $attributes + ['recipient_name' => 'Deji Adeyemi'], $by);
    }

    private function gate(string $action, array $body, ?string $key = self::KEY)
    {
        return $this->postJson('https://' . Hosts::hq() . '/api/demo-gate/' . $action, $body,
            $key === null ? [] : ['X-Demo-Gate-Key' => $key]);
    }

    private function open(DemoLink $link, string $ip = '203.0.113.5', string $agent = self::IPHONE)
    {
        return $this->gate('open', ['slug' => 'btg', 'token' => $link->token, 'ip' => $ip, 'user_agent' => $agent]);
    }

    // ------------------------------------------------------------------ the first demo

    public function test_the_beyond_the_greens_demo_is_there_from_the_migration(): void
    {
        $demo = $this->btg();
        $this->assertSame('Beyond The Greens concept', $demo->title);
        $this->assertTrue($demo->is_active);
    }

    public function test_the_heritage_junior_church_demo_is_there_and_its_links_only_open_it(): void
    {
        $heritage = Demo::query()->where('slug', 'heritage')->firstOrFail();
        $this->assertSame('Heritage Junior Church concept', $heritage->title);
        $this->assertTrue($heritage->is_active);

        $link = DemoLinks::create($heritage, ['recipient_name' => 'Sola Oyedipe'], $this->staff('owner', ['owner']));
        $this->gate('check', ['slug' => 'heritage', 'token' => $link->token])->assertOk()->assertJson(['ok' => true, 'link_id' => $link->id]);
        $this->gate('check', ['slug' => 'btg', 'token' => $link->token])->assertOk()->assertJson(['ok' => false]);
    }

    public function test_the_nbet_ledger_demo_is_there_and_its_links_only_open_it(): void
    {
        $nbet = Demo::query()->where('slug', 'nbet')->firstOrFail();
        $this->assertSame('The NBET Ledger prototype', $nbet->title);
        $this->assertTrue($nbet->is_active);

        $link = DemoLinks::create($nbet, ['recipient_name' => 'Test Reviewer'], $this->staff('owner', ['owner']));
        $this->gate('check', ['slug' => 'nbet', 'token' => $link->token])->assertOk()->assertJson(['ok' => true, 'link_id' => $link->id]);
        $this->gate('check', ['slug' => 'heritage', 'token' => $link->token])->assertOk()->assertJson(['ok' => false]);
        $this->gate('check', ['slug' => 'nbet', 'token' => str_repeat('z', 32)])->assertOk()->assertExactJson(['ok' => false, 'reason' => 'unknown']);
    }

    // ------------------------------------------------------------------ only the gate may ask

    public function test_the_gate_api_needs_the_shared_key(): void
    {
        $link = $this->link();

        $this->gate('open', ['slug' => 'btg', 'token' => $link->token], null)->assertUnauthorized();
        $this->gate('open', ['slug' => 'btg', 'token' => $link->token], 'wrong')->assertUnauthorized();
        $this->gate('check', ['slug' => 'btg', 'token' => $link->token], self::KEY . 'x')->assertUnauthorized();

        // No key configured on HQ: nothing gets in, not even an empty header
        config(['demos.gate_key' => '']);
        $this->gate('check', ['slug' => 'btg', 'token' => $link->token], '')->assertUnauthorized();

        $this->assertSame(0, DemoVisit::query()->count());
        $this->assertSame(0, $link->fresh()->opens);
    }

    public function test_wrong_keys_are_told_to_wait_after_ten(): void
    {
        $link = $this->link();
        for ($i = 0; $i < 10; $i++) {
            $this->gate('check', ['slug' => 'btg', 'token' => $link->token], 'wrong-' . $i)->assertUnauthorized();
        }

        // Even the right key waits a minute once an address has guessed ten times
        $this->gate('check', ['slug' => 'btg', 'token' => $link->token])->assertStatus(429);
    }

    public function test_the_gate_api_is_stateless_and_never_cached(): void
    {
        $link = $this->link();
        $response = $this->gate('check', ['slug' => 'btg', 'token' => $link->token])->assertOk();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([], $response->headers->getCookies(), 'no session or CSRF cookie on a server-to-server call');
    }

    public function test_a_request_of_the_wrong_shape_is_refused(): void
    {
        $this->gate('open', ['slug' => 'btg'])->assertStatus(422)->assertJson(['ok' => false, 'reason' => 'invalid']);
        $this->gate('check', ['token' => str_repeat('a', 32)])->assertStatus(422);
    }

    public function test_one_token_is_limited_per_minute(): void
    {
        $link = $this->link();
        for ($i = 0; $i < 30; $i++) {
            $this->gate('check', ['slug' => 'btg', 'token' => $link->token])->assertOk();
        }
        $this->gate('check', ['slug' => 'btg', 'token' => $link->token])->assertStatus(429);
    }

    // ------------------------------------------------------------------ open and check

    public function test_an_active_link_opens_and_every_opening_is_recorded(): void
    {
        $link = $this->link();

        $this->open($link)->assertOk()->assertJson([
            'ok' => true,
            'link_id' => $link->id,
            'label' => 'Beyond The Greens concept',
            'expires_at' => $link->expires_at->toIso8601String(),
        ]);

        $link->refresh();
        $this->assertSame(1, $link->opens);
        $this->assertNotNull($link->first_opened_at);
        $this->assertSame('203.0.113.5', $link->last_ip);
        $this->assertSame('iPhone · Safari', $link->last_device);

        $visit = DemoVisit::query()->sole();
        $this->assertSame('203.0.113.5', $visit->ip);
        $this->assertSame('iPhone · Safari', $visit->device);
        $this->assertSame(self::IPHONE, $visit->user_agent);

        // Each opening counts, from anywhere, and the first-opened time stays the first
        $first = $link->first_opened_at;
        $this->travel(5)->minutes();
        $this->open($link, '198.51.100.9', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 Edg/131.0')->assertOk();
        $link->refresh();
        $this->assertSame(2, $link->opens);
        $this->assertTrue($first->equalTo($link->first_opened_at));
        $this->assertSame('198.51.100.9', $link->last_ip);
        $this->assertSame('Windows · Edge', $link->last_device);
        $this->assertSame(2, DemoVisit::query()->count());
    }

    public function test_check_answers_without_recording(): void
    {
        $link = $this->link();

        $this->gate('check', ['slug' => 'btg', 'token' => $link->token])->assertOk()->assertJson(['ok' => true, 'link_id' => $link->id]);
        $this->assertSame(0, $link->fresh()->opens);
        $this->assertSame(0, DemoVisit::query()->count());
    }

    public function test_a_stopped_an_expired_and_an_unknown_link_never_open_and_record_nothing(): void
    {
        $owner = $this->staff('owner', ['owner']);
        $stopped = DemoLinks::stop($this->link($owner), $owner);
        $expired = $this->link($owner);
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $active = $this->link($owner);

        foreach (['open', 'check'] as $action) {
            $this->gate($action, ['slug' => 'btg', 'token' => $stopped->token])->assertOk()->assertExactJson(['ok' => false, 'reason' => 'stopped']);
            $this->gate($action, ['slug' => 'btg', 'token' => $expired->token])->assertOk()->assertExactJson(['ok' => false, 'reason' => 'expired']);
            $this->gate($action, ['slug' => 'btg', 'token' => str_repeat('z', 32)])->assertOk()->assertExactJson(['ok' => false, 'reason' => 'unknown']);
            // A real token under another demo's slug, or of the wrong shape, is unknown too
            $this->gate($action, ['slug' => 'other', 'token' => $active->token])->assertExactJson(['ok' => false, 'reason' => 'unknown']);
            $this->gate($action, ['slug' => 'btg', 'token' => "' OR 1=1 --"])->assertExactJson(['ok' => false, 'reason' => 'unknown']);
        }

        // A demo switched off stops all its links
        $this->btg()->forceFill(['is_active' => false])->save();
        $this->gate('check', ['slug' => 'btg', 'token' => $active->token])->assertExactJson(['ok' => false, 'reason' => 'stopped']);

        $this->assertSame(0, DemoVisit::query()->count());
        $this->assertSame(0, (int) DemoLink::query()->sum('opens'));
    }

    // ------------------------------------------------------------------ the first opening

    public function test_the_first_opening_rings_the_bell_and_emails_the_owner_and_the_maker_once(): void
    {
        Mail::fake();
        $owner = $this->staff('owner', ['owner']);
        $sales = $this->staff('sales', ['sales']);
        $link = $this->link($sales);

        $this->open($link)->assertOk();

        $bells = fn (User $user) => DB::table('notifications')->where('user_id', $user->id)
            ->where('title', 'Beyond The Greens concept opened')->count();
        $this->assertSame(1, $bells($owner));
        $this->assertSame(1, $bells($sales));
        $this->assertStringContainsString('Deji Adeyemi', (string) DB::table('notifications')->where('user_id', $owner->id)->value('message'));

        Mail::assertSent(DemoOpenedMail::class, 2);
        Mail::assertSent(DemoOpenedMail::class, fn (DemoOpenedMail $mail) => $mail->hasTo($owner->email)
            && $mail->data['recipient'] === 'Deji Adeyemi' && $mail->data['ip'] === '203.0.113.5' && $mail->data['device'] === 'iPhone · Safari');
        Mail::assertSent(DemoOpenedMail::class, fn (DemoOpenedMail $mail) => $mail->hasTo($sales->email));

        // Later openings are counted, not announced
        $this->open($link, '198.51.100.9')->assertOk();
        $this->assertSame(1, $bells($owner));
        Mail::assertSent(DemoOpenedMail::class, 2);
    }

    public function test_the_first_open_email_renders_without_the_token(): void
    {
        $link = $this->link();
        $mail = DemoOpenedMail::firstOpen('Beyond The Greens concept', 'Deji Adeyemi', 'Ada', now(), '203.0.113.5', 'iPhone · Safari', $link->id)->locale('en');

        $html = $mail->render();
        $this->assertStringContainsString('Deji Adeyemi', $html);
        $this->assertStringContainsString('203.0.113.5', $html);
        $this->assertStringNotContainsString($link->token, $html);
        foreach (DemoOpenedMail::samples() as $sample) {
            $this->assertNotSame('', $sample->locale('en')->render());
        }
    }

    // ------------------------------------------------------------------ making and changing links

    public function test_a_new_link_lasts_fifteen_days_to_the_end_of_a_lagos_day_and_has_a_random_token(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 21:30:00', 'UTC')); // 22:30 in Lagos
        $first = $this->link();
        $second = $this->link();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $first->token);
        $this->assertNotSame($first->token, $second->token);
        $this->assertSame('2026-12-16 23:59:59', $first->expires_at->copy()->timezone('Africa/Lagos')->format('Y-m-d H:i:s'));
        $this->assertSame('https://demo.jbspraxis.com/btg/k/' . $first->token, DemoLinks::url($first));
        $this->assertArrayNotHasKey('token', $first->toArray());
    }

    public function test_extend_stop_and_reissue(): void
    {
        $owner = $this->staff('owner', ['owner']);
        $link = $this->link($owner, ['expires_on' => now()->timezone('Africa/Lagos')->addDays(3)->toDateString()]);
        $end = $link->expires_at->copy();

        // +7 runs from its current end
        DemoLinks::extendBy($link, 7, $owner);
        $this->assertTrue($end->copy()->addDays(7)->equalTo($link->fresh()->expires_at));

        // An expired link comes back once extended, from today
        $link->forceFill(['expires_at' => now()->subDay()])->save();
        $this->gate('check', ['slug' => 'btg', 'token' => $link->token])->assertJson(['reason' => 'expired']);
        DemoLinks::extendBy($link->fresh(), 15, $owner);
        $this->assertSame(now()->timezone('Africa/Lagos')->addDays(15)->toDateString(), $link->fresh()->expires_at->timezone('Africa/Lagos')->toDateString());
        $this->gate('check', ['slug' => 'btg', 'token' => $link->token])->assertJson(['ok' => true]);

        // A chosen date, never one in the past
        DemoLinks::extendTo($link->fresh(), '2027-01-31', $owner);
        $this->assertSame('2027-01-31', $link->fresh()->expires_at->timezone('Africa/Lagos')->toDateString());
        $this->expectExceptionThrown(fn () => DemoLinks::extendTo($link->fresh(), now()->subDays(2)->toDateString(), $owner));

        // Stop is final for that token
        DemoLinks::stop($link->fresh(), $owner);
        $this->gate('check', ['slug' => 'btg', 'token' => $link->token])->assertJson(['reason' => 'stopped']);
        $this->expectExceptionThrown(fn () => DemoLinks::extendBy($link->fresh(), 7, $owner));

        // Re-issue: a new token for the same person; the old one stays stopped and points at it
        $new = DemoLinks::reissue($link->fresh(), $owner);
        $this->assertNotSame($link->token, $new->token);
        $this->assertSame('Deji Adeyemi', $new->recipient_name);
        $this->assertSame($new->id, $link->fresh()->replaced_by);
        $this->gate('check', ['slug' => 'btg', 'token' => $new->token])->assertJson(['ok' => true]);
        $this->gate('check', ['slug' => 'btg', 'token' => $link->token])->assertJson(['reason' => 'stopped']);

        $this->assertSame(1, DB::table('system_audit_logs')->where('action', 'DEMO_LINK_REISSUED')->count());
    }

    public function test_re_issuing_an_active_link_stops_the_old_token_straight_away(): void
    {
        $owner = $this->staff('owner', ['owner']);
        $link = $this->link($owner);

        $new = DemoLinks::reissue($link, $owner);

        $this->assertNotNull($link->fresh()->stopped_at);
        $this->gate('open', ['slug' => 'btg', 'token' => $link->token])->assertJson(['reason' => 'stopped']);
        $this->gate('open', ['slug' => 'btg', 'token' => $new->token])->assertJson(['ok' => true]);
    }

    // ------------------------------------------------------------------ 90 days

    public function test_visits_older_than_ninety_days_are_pruned_with_the_last_ip(): void
    {
        $link = $this->link();
        $this->open($link)->assertOk();
        $this->open($link, '198.51.100.9')->assertOk();

        DemoVisit::query()->limit(1)->update(['created_at' => now()->subDays(91)]);
        $this->artisan('demos:prune')->assertSuccessful();
        $this->assertSame(1, DemoVisit::query()->count());
        $this->assertNotNull($link->fresh()->last_ip, 'opened within 90 days: the last IP stays');

        DemoVisit::query()->update(['created_at' => now()->subDays(91)]);
        DemoLink::query()->update(['last_opened_at' => now()->subDays(91)]);
        $this->artisan('demos:prune')->assertSuccessful();
        $this->assertSame(0, DemoVisit::query()->count());
        $this->assertNull($link->fresh()->last_ip);
        $this->assertNull($link->fresh()->last_device);
        $this->assertSame(2, $link->fresh()->opens, 'the count stays: it names nobody');
    }

    // ------------------------------------------------------------------ the screen

    public function test_sales_make_copy_stop_and_reissue_links_on_the_screen(): void
    {
        $sales = $this->staff('sales', ['sales']);
        $this->actingAs($sales)->get('https://' . Hosts::hq() . '/intelligence/demo-links')->assertOk()
            ->assertSee('Demo links')->assertSee('Beyond The Greens concept');

        $screen = Livewire::actingAs($sales)->test(DemoLinksScreen::class)
            ->call('selectDemo', $this->btg()->id)
            ->call('make')
            ->assertSet('expiresOn', DemoLinks::defaultExpiryDate())
            ->set('name', 'Deji Adeyemi')
            ->set('email', 'deji@example.com')
            ->call('create')
            ->assertHasNoErrors();

        $link = DemoLink::query()->sole();
        $this->assertSame($sales->id, $link->created_by);
        $this->assertSame('deji@example.com', $link->recipient_email);
        $screen->assertSee(DemoLinks::url($link));

        $this->open($link)->assertOk();
        $screen->call('showVisits', $link->id)->assertSee('203.0.113.5')->assertSee('iPhone · Safari');

        $screen->call('openExtend', $link->id)->call('extendBy', $link->id, 15)->assertHasNoErrors();
        $screen->call('stop', $link->id);
        $this->assertNotNull($link->fresh()->stopped_at);

        $screen->call('reissue', $link->id);
        $this->assertSame(2, DemoLink::query()->count());
    }

    public function test_a_name_is_needed_and_the_date_cannot_be_past(): void
    {
        Livewire::actingAs($this->staff('owner', ['owner']))->test(DemoLinksScreen::class)
            ->call('make')
            ->set('name', '')
            ->set('expiresOn', now()->subDays(2)->toDateString())
            ->call('create')
            ->assertHasErrors(['name', 'expiresOn']);

        $this->assertSame(0, DemoLink::query()->count());
    }

    public function test_people_who_only_read_leads_never_see_the_links_or_their_visits(): void
    {
        // Delivery holds crm.view only: the visit log has IP addresses, so the screen needs crm.create
        $delivery = $this->staff('delivery', ['delivery']);

        $this->actingAs($delivery)->get('https://' . Hosts::hq() . '/intelligence/demo-links')->assertForbidden();
        Livewire::actingAs($delivery)->test(DemoLinksScreen::class)->assertForbidden();
    }

    private function expectExceptionThrown(callable $callback): void
    {
        try {
            $callback();
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Expected the change to be refused.');
    }
}
