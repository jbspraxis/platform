<?php

declare(strict_types=1);

/*
| Tests for the demo gate (demo-gate/README.md). Plain PHP, no framework, no network: HQ is a fake and the demo's
| files are a throwaway folder.
|
|   php demo-gate/tests/gate-test.php
|
| Exits 0 when every check passes, 1 otherwise.
*/

use DemoGate\CloudflareRanges;
use DemoGate\Gate;
use DemoGate\HqClient;
use DemoGate\Pages;
use DemoGate\Response;

$root = dirname(__DIR__);
foreach (['Response', 'Pages', 'CloudflareRanges', 'HqClient', 'Gate'] as $class) {
    require $root . '/src/' . $class . '.php';
}

/** HQ, as the gate sees it: answers set by the test, and a list of what was asked */
final class FakeHq extends HqClient
{
    public array $calls = [];

    /** token => answer; null = HQ cannot be reached */
    public array $answers = [];

    public function __construct()
    {
        parent::__construct('http://hq.invalid', 'k');
    }

    public function open(string $slug, string $token, string $ip, string $userAgent): ?array
    {
        $this->calls[] = ['open', $slug, $token, $ip, $userAgent];

        return array_key_exists($token, $this->answers) ? $this->answers[$token] : ['ok' => false, 'reason' => 'unknown'];
    }

    public function check(string $slug, string $token): ?array
    {
        $this->calls[] = ['check', $slug, $token];

        return array_key_exists($token, $this->answers) ? $this->answers[$token] : ['ok' => false, 'reason' => 'unknown'];
    }
}

$failures = 0;
$checks = 0;
function check(bool $ok, string $what): void
{
    global $failures, $checks;
    $checks++;
    if (! $ok) {
        $failures++;
        fwrite(STDERR, "FAIL  {$what}\n");
    }
}

// ------------------------------------------------------------------ a throwaway site

$sites = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'demo-gate-test-' . bin2hex(random_bytes(4));
mkdir($sites . '/btg/css', 0777, true);
mkdir($sites . '/btg/.git', 0777, true);
file_put_contents($sites . '/btg/index.html', '<!doctype html><title>BTG</title>');
file_put_contents($sites . '/btg/css/app.css', 'body{}');
file_put_contents($sites . '/btg/js.mjs', 'export {}');
file_put_contents($sites . '/btg/.git/config', 'secret');
file_put_contents($sites . '/btg/notes.md', 'not for visitors');
file_put_contents($sites . '/config.php', '<?php return "outside the site";');

$now = 1_764_600_000; // 1 Dec 2025, any fixed moment
$clock = function () use (&$now) { return $now; };
$hq = new FakeHq();
$config = ['sites_path' => $sites, 'cookie_secret' => str_repeat('s', 40), 'cookie_secure' => true, 'contact_url' => 'https://jbspraxis.com/contact'];
$gate = new Gate($config, $hq, $clock);

$token = str_repeat('A', 31) . 'b';
$linkId = '0b7f2b5e-6f43-4f53-9a43-0d8f7a1f6f21';
$hq->answers[$token] = ['ok' => true, 'link_id' => $linkId, 'expires_at' => gmdate('c', $now + 15 * 86400), 'label' => 'Beyond The Greens concept'];

$get = function (string $uri, array $cookies = [], array $server = []) use ($gate): Response {
    return $gate->handle($server + ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => '203.0.113.5', 'HTTP_USER_AGENT' => 'TestAgent/1'], $cookies)->withDefaults();
};
$cookieFrom = function (Response $r): ?string {
    foreach ($r->headers as [$name, $value]) {
        if (strcasecmp($name, 'Set-Cookie') === 0 && preg_match('/^(jbs_demo_[a-z0-9_]+)=([^;]*)/', $value, $m)) {
            return $m[2];
        }
    }

    return null;
};
$allHeaders = fn (Response $r, string $name) => array_values(array_map(fn ($h) => $h[1], array_filter($r->headers, fn ($h) => strcasecmp($h[0], $name) === 0)));

// ------------------------------------------------------------------ robots and the root

$r = $get('/robots.txt');
check($r->status === 200 && $r->body === "User-agent: *\nDisallow: /\n", 'robots.txt disallows everything');
check($r->get('X-Robots-Tag') === 'noindex, nofollow', 'robots.txt carries X-Robots-Tag');

$r = $get('/');
check($r->status === 403, 'the root is a calm 403');
check(str_contains((string) $r->body, Pages::RECORDED), 'gate pages say what is recorded');
check($r->get('X-Robots-Tag') === 'noindex, nofollow', 'the root carries X-Robots-Tag');

check($get('/nothing-here/')->status === 403, 'a slug with no folder is private');
check($get('/btg')->status === 301 && $get('/btg')->get('Location') === '/btg/', '/btg redirects to /btg/');

$r = $gate->handle(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/btg/', 'REMOTE_ADDR' => '203.0.113.5'], []);
check($r->status === 405, 'only GET and HEAD');

// ------------------------------------------------------------------ without a cookie

$r = $get('/btg/');
check($r->status === 403 && str_contains((string) $r->body, 'This preview is private'), 'no cookie: a calm 403');
check($r->get('Cache-Control') === 'no-store', 'gate pages are never cached');
check($hq->calls === [], 'no cookie never troubles HQ');

// ------------------------------------------------------------------ the personal link

$r = $get('/btg/k/' . $token, [], ['HTTP_CF_CONNECTING_IP' => '198.51.100.77']);
check($r->status === 302 && $r->get('Location') === '/btg/', 'a good link redirects to the demo');
check(end($hq->calls) === ['open', 'btg', $token, '203.0.113.5', 'TestAgent/1'], 'open sends the slug, token, address and agent (CF header ignored off Cloudflare)');
$set = $allHeaders($r, 'Set-Cookie')[0] ?? '';
foreach (['HttpOnly', 'Secure', 'SameSite=Lax', 'Path=/btg/'] as $flag) {
    check(str_contains($set, $flag), "the cookie is {$flag}");
}
$cookie = $cookieFrom($r);
$pass = $gate->readCookie('btg', $cookie);
check($pass !== null && $pass['l'] === $linkId && $pass['t'] === $token && $pass['e'] === $now + 15 * 86400, 'the cookie holds the link id, token and expiry');
$jar = [Gate::cookieName('btg') => $cookie];

// ------------------------------------------------------------------ serving the files

$calls = count($hq->calls);
$r = $get('/btg/', $jar);
check($r->status === 200 && $r->file !== null && str_ends_with($r->file, 'index.html'), 'the cookie opens the demo');
check($r->get('Content-Type') === 'text/html; charset=utf-8' && $r->get('Cache-Control') === 'no-store', 'HTML is no-store');
check($r->get('X-Robots-Tag') === 'noindex, nofollow', 'demo pages carry X-Robots-Tag');
$r = $get('/btg/css/app.css', $jar);
check($r->status === 200 && $r->get('Content-Type') === 'text/css; charset=utf-8' && $r->get('Cache-Control') === 'private, max-age=86400', 'assets are cacheable, privately');
check($get('/btg/js.mjs', $jar)->get('Content-Type') === 'text/javascript; charset=utf-8', 'modules are JavaScript');
check(count($hq->calls) === $calls, 'inside 10 minutes HQ is not asked again');

$r = $gate->handle(['REQUEST_METHOD' => 'HEAD', 'REQUEST_URI' => '/btg/', 'REMOTE_ADDR' => '203.0.113.5'], $jar);
check($r->status === 200 && $r->file === null && $r->body === null, 'HEAD sends headers only');

// ------------------------------------------------------------------ nothing leaves the folder

foreach ([
    '/btg/../config.php', '/btg/%2e%2e/config.php', '/btg/%2E%2E%2Fconfig.php', '/btg/css/..%2f..%2fconfig.php',
    '/btg/.git/config', '/btg/%2egit/config', '/btg/css%5c..%5c..%5cconfig.php', '/btg/index.html%00.css',
    '/btg/notes.md', '/btg/missing.html', '/btg//index.html',
] as $bad) {
    $r = $get($bad, $jar);
    check($r->status === 404 && $r->file === null, "refused: {$bad}");
}
check($gate->resolve('btg', 'css/app.css') !== null, 'resolve finds a real file');
check($gate->resolve('btg', '../config.php') === null, 'resolve refuses ..');
check($gate->resolve('nope', 'index.html') === null, 'resolve refuses an unknown site');

// ------------------------------------------------------------------ the cookie cannot be forged

[$payload, $mac] = explode('.', $cookie);
$forged = rtrim(strtr(base64_encode(json_encode(['s' => 'btg', 'l' => $linkId, 't' => $token, 'e' => $now + 999 * 86400, 'c' => $now])), '+/', '-_'), '=') . '.' . $mac;
check($get('/btg/', [Gate::cookieName('btg') => $forged])->status === 403, 'a changed cookie is refused');
check($gate->readCookie('btg', $payload . '.' . strrev($mac)) === null, 'a wrong signature is refused');
check($gate->readCookie('other', $cookie) === null, 'a cookie for another demo is refused');
$other = new Gate(['sites_path' => $sites, 'cookie_secret' => str_repeat('t', 40)], $hq, $clock);
check($other->readCookie('btg', $cookie) === null, 'another secret does not accept it');
check($gate->readCookie('btg', 'garbage') === null && $gate->readCookie('btg', null) === null, 'rubbish is refused');

// ------------------------------------------------------------------ re-checked every 10 minutes

$now += Gate::RECHECK_SECONDS;
$hq->answers[$token]['expires_at'] = gmdate('c', $now + 30 * 86400); // extended in HQ meanwhile
$r = $get('/btg/', $jar);
check($r->status === 200 && end($hq->calls) === ['check', 'btg', $token], 'after 10 minutes the gate checks with HQ');
$refreshed = $gate->readCookie('btg', $cookieFrom($r));
check($refreshed !== null && $refreshed['c'] === $now && $refreshed['e'] === $now + 30 * 86400, 'the refreshed cookie carries the new end');
$jar = [Gate::cookieName('btg') => $cookieFrom($r)];

// HQ down: a link that has not reached its own end keeps working, without a new cookie
$now += Gate::RECHECK_SECONDS;
$hq->answers[$token] = null;
$r = $get('/btg/', $jar);
check($r->status === 200 && $cookieFrom($r) === null, 'HQ down: the link keeps working until its own end');

// Stopped in HQ: the next re-check ends it and clears the cookie
$hq->answers[$token] = ['ok' => false, 'reason' => 'stopped'];
$r = $get('/btg/', $jar);
check($r->status === 410 && str_contains((string) $r->body, 'This preview has ended') && str_contains((string) $r->body, 'Contact JBS Praxis'), 'a stopped link: 410 "This preview has ended"');
check(str_contains((string) $r->body, Pages::RECORDED), 'the 410 page says what is recorded');
check(str_contains(implode("\n", $allHeaders($r, 'Set-Cookie')), 'Expires=Thu, 01 Jan 1970'), 'the 410 clears the cookie');

// ------------------------------------------------------------------ links that do not open

$expiredToken = str_repeat('E', 32);
$hq->answers[$expiredToken] = ['ok' => false, 'reason' => 'expired'];
check($get('/btg/k/' . $expiredToken)->status === 410, 'an expired link: 410');
check($get('/btg/k/' . str_repeat('Z', 32))->status === 403, 'an unknown link: the calm 403');
check($get('/btg/k/short')->status === 403, 'a malformed token never reaches HQ');
check(end($hq->calls)[2] !== 'short', 'nothing malformed was sent');
$downToken = str_repeat('D', 32);
$hq->answers[$downToken] = null;
$r = $get('/btg/k/' . $downToken);
check($r->status === 503 && $r->get('Retry-After') === '60', 'HQ down on a first visit: 503, try again');

// ------------------------------------------------------------------ the visitor's address

$cf = ['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_CONNECTING_IP' => '102.89.33.10'];
check($gate->clientIp($cf) === '102.89.33.10', 'from Cloudflare: CF-Connecting-IP');
check($gate->clientIp(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '1.2.3.4']) === '203.0.113.9', 'not from Cloudflare: REMOTE_ADDR');
check($gate->clientIp(['REMOTE_ADDR' => '2606:4700:10::6816:1', 'HTTP_CF_CONNECTING_IP' => '2001:db8::5']) === '2001:db8::5', 'Cloudflare over IPv6');
check($gate->clientIp(['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_CONNECTING_IP' => 'not-an-ip']) === '172.70.1.2', 'a junk header is ignored');
check(CloudflareRanges::contains('104.16.0.0/13', '104.23.255.255') && ! CloudflareRanges::contains('104.16.0.0/13', '104.24.0.0'), 'range edges');
check(! CloudflareRanges::contains('2400:cb00::/32', '10.0.0.1'), 'v4 is never inside a v6 range');

// ------------------------------------------------------------------ settings

try {
    new Gate(['sites_path' => $sites, 'cookie_secret' => 'short'], $hq);
    check(false, 'a short cookie secret is refused');
} catch (RuntimeException) {
    check(true, 'a short cookie secret is refused');
}

// ------------------------------------------------------------------ tidy up

$rm = function (string $dir) use (&$rm): void {
    foreach (scandir($dir) ?: [] as $item) {
        if ($item !== '.' && $item !== '..') {
            is_dir("{$dir}/{$item}") ? $rm("{$dir}/{$item}") : unlink("{$dir}/{$item}");
        }
    }
    rmdir($dir);
};
$rm($sites);

echo $failures === 0 ? "OK ({$checks} checks)\n" : "{$failures} of {$checks} checks failed\n";
exit($failures === 0 ? 0 : 1);
