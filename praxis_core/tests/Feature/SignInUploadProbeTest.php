<?php

namespace Tests\Feature;

use App\Support\SignIn\UploadProbe;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException;
use Tests\TestCase;

/** Bots posting a file upload to the sign-in page, which has none (December 2026): 400, and no error recorded. */
class SignInUploadProbeTest extends TestCase
{
    use UsesThrowawayDatabase;

    /** The page's own signed snapshot, as a bot reads it from the HTML */
    private function snapshot(): string
    {
        $html = $this->get(route('login'))->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $m);
        foreach ($m[1] as $snapshot) {
            $snapshot = html_entity_decode($snapshot, ENT_QUOTES);
            if (json_decode($snapshot, true)['memo']['name'] === 'hq.auth.login-terminal') {
                return $snapshot;
            }
        }
        $this->fail('The sign-in page has no hq.auth.login-terminal');
    }

    private function upload(string $snapshot): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('X-Livewire', '1')->postJson(rtrim(preg_replace('#^(https?://[^/]+).*$#', '$1', route('login')), '/') . app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot, 'updates' => [],
            'calls' => [['method' => '_startUpload', 'params' => ['file', [['name' => 'a.php', 'size' => 10, 'type' => 'text/plain']], false], 'metadata' => []]],
        ]]]);
    }

    private function exception(string $component): MissingFileUploadsTraitException
    {
        return new MissingFileUploadsTraitException(new class($component)
        {
            public function __construct(private string $name) {}

            public function getName(): string
            {
                return $this->name;
            }
        });
    }

    public function test_a_bot_that_is_not_signed_in_gets_a_400_and_no_error_is_recorded(): void
    {
        $this->upload($this->snapshot())->assertStatus(400);

        $this->assertSame(0, DB::table('monitor_error_groups')->count());
    }

    public function test_the_same_from_someone_signed_in_is_still_recorded(): void
    {
        $snapshot = $this->snapshot();
        $this->actingAs($this->staff('owner', ['owner']));

        $this->upload($snapshot)->assertStatus(500);

        $this->assertSame(MissingFileUploadsTraitException::class, DB::table('monitor_error_groups')->sole()->exception_class);
    }

    public function test_only_the_sign_in_pages_and_only_this_exception(): void
    {
        $handler = app(ExceptionHandler::class);
        foreach (['hq.auth.login-terminal', 'client-os.login-matrix', 'tracker.auth.login'] as $page) {
            $this->assertTrue(UploadProbe::matches($this->exception($page)), $page);
            $this->assertFalse($handler->shouldReport($this->exception($page)));
        }
        foreach (['hq.mail.composer', 'portal.sow-review', 'hq.auth.login-terminal-2'] as $screen) {
            $this->assertFalse(UploadProbe::matches($this->exception($screen)), $screen);
            $this->assertTrue($handler->shouldReport($this->exception($screen)));
        }
        $this->assertFalse(UploadProbe::matches(new \RuntimeException('Cannot handle file upload on the [hq.auth.login-terminal] component class.')));

        Auth::guard('web')->setUser($this->staff('owner', ['owner']));
        $this->assertFalse(UploadProbe::matches($this->exception('client-os.login-matrix')), 'signed in on any side');
    }

    public function test_the_names_are_the_real_components(): void
    {
        foreach ([\App\Livewire\Hq\Auth\LoginTerminal::class, \App\Livewire\ClientOs\LoginMatrix::class, \App\Livewire\Tracker\Auth\Login::class] as $class) {
            $this->assertTrue(UploadProbe::matches(new MissingFileUploadsTraitException(app('livewire')->new($class))), $class);
        }
    }
}
