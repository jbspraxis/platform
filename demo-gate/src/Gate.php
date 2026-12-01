<?php

declare(strict_types=1);

namespace DemoGate;

/**
 * The gate in front of demo.jbspraxis.com (docs/DEMO_LINKS.md, demo-gate/README.md). Plain PHP 8.3, no framework.
 *
 *   GET /{slug}/k/{token}   asks HQ "open"; on yes sets a signed cookie for /{slug}/ and redirects to /{slug}/
 *   GET /{slug}/...         serves the demo's static files to a valid cookie, re-checking with HQ every 10 minutes
 *   GET /robots.txt         disallows everything
 *   anything else           a calm page: 403 without a link, 410 once the link has ended, 404 for a missing file
 *
 * Every answer carries X-Robots-Tag: noindex, nofollow. The cookie holds the link id, the token and the expiry,
 * HMAC-signed with the cookie secret; it is HttpOnly, Secure and SameSite=Lax. A visitor's address is
 * CF-Connecting-IP only when the request really comes from Cloudflare, else REMOTE_ADDR.
 */
final class Gate
{
    /** How often a cookie is re-checked with HQ, in seconds */
    public const RECHECK_SECONDS = 600;

    public const SLUG = '[a-z0-9][a-z0-9-]{0,39}';

    public const TOKEN = '[A-Za-z0-9]{32}';

    /** What may be served, and as what. Anything else in a site folder is never sent. */
    public const TYPES = [
        'html' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'webmanifest' => 'application/manifest+json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'gif' => 'image/gif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'pdf' => 'application/pdf',
    ];

    /** @var callable(): int */
    private $clock;

    /**
     * @param  array{sites_path: string, cookie_secret: string, cookie_secure?: bool, contact_url?: string, cloudflare_ranges?: list<string>}  $config
     * @param  callable(): int|null  $clock  seconds since the epoch; tests move it
     */
    public function __construct(private array $config, private HqClient $hq, ?callable $clock = null)
    {
        if (strlen((string) ($config['cookie_secret'] ?? '')) < 32) {
            throw new \RuntimeException('cookie_secret must be at least 32 characters');
        }
        $this->clock = $clock ?? 'time';
    }

    /**
     * @param  array<string, mixed>  $server  $_SERVER
     * @param  array<string, string>  $cookies  $_COOKIE
     */
    public function handle(array $server, array $cookies): Response
    {
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        $path = (string) (parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');

        if ($method !== 'GET' && $method !== 'HEAD') {
            return Pages::page(405, 'This preview only shows pages', 'Nothing can be sent to it.', $this->contact())
                ->header('Allow', 'GET, HEAD');
        }

        if ($path === '/robots.txt') {
            return (new Response(200, "User-agent: *\nDisallow: /\n"))
                ->header('Content-Type', 'text/plain; charset=utf-8')
                ->header('Cache-Control', 'public, max-age=86400');
        }

        if (! preg_match('#^/(' . self::SLUG . ')(/.*)?$#', $path, $m) || ! $this->siteDir($m[1])) {
            return $this->private();
        }

        $slug = $m[1];
        $rest = $m[2] ?? '';

        if ($rest === '') {
            return (new Response(301))->header('Location', '/' . $slug . '/');
        }

        if (preg_match('#^/k/(' . self::TOKEN . ')/?$#', $rest, $k)) {
            return $this->open($slug, $k[1], $server);
        }
        if (str_starts_with($rest, '/k/')) {
            return $this->private();
        }

        return $this->serve($slug, substr($rest, 1), $cookies, $method === 'HEAD');
    }

    // ------------------------------------------------------------------ a personal link

    private function open(string $slug, string $token, array $server): Response
    {
        $answer = $this->hq->open($slug, $token, $this->clientIp($server), substr((string) ($server['HTTP_USER_AGENT'] ?? ''), 0, 1000));

        if ($answer === null) {
            return $this->unavailable();
        }
        if (($answer['ok'] ?? false) !== true) {
            return $this->refused((string) ($answer['reason'] ?? 'unknown'), $slug);
        }

        $expires = strtotime((string) ($answer['expires_at'] ?? '')) ?: 0;
        $id = (string) ($answer['link_id'] ?? '');
        if ($expires <= $this->now() || $id === '') {
            return $this->refused('expired', $slug);
        }

        return (new Response(302))
            ->header('Location', '/' . $slug . '/')
            ->header('Set-Cookie', $this->cookieHeader($slug, ['l' => $id, 't' => $token, 'e' => $expires, 'c' => $this->now()]));
    }

    // ------------------------------------------------------------------ the demo's files

    private function serve(string $slug, string $relative, array $cookies, bool $head): Response
    {
        $pass = $this->readCookie($slug, $cookies[self::cookieName($slug)] ?? null);
        if ($pass === null) {
            return $this->private();
        }

        $now = $this->now();
        if ($now - $pass['c'] >= self::RECHECK_SECONDS || $now >= $pass['e']) {
            $answer = $this->hq->check($slug, $pass['t']);

            if ($answer === null) {
                // HQ cannot be reached: keep a link that has not reached its own end working, without refreshing it
                if ($now >= $pass['e']) {
                    return $this->unavailable();
                }
                $refresh = null;
            } elseif (($answer['ok'] ?? false) !== true) {
                return $this->refused((string) ($answer['reason'] ?? 'unknown'), $slug);
            } else {
                $pass['e'] = strtotime((string) ($answer['expires_at'] ?? '')) ?: $pass['e'];
                $pass['c'] = $now;
                $refresh = $this->cookieHeader($slug, $pass);
            }
        }

        $file = $this->resolve($slug, $relative);
        if ($file === null) {
            $response = Pages::page(404, 'That page is not in this preview', 'Go back to the start of the preview and carry on from there.', $this->contact(), '/' . $slug . '/');
        } else {
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $response = (new Response(200, null, $head ? null : $file))
                ->header('Content-Type', self::TYPES[$extension])
                ->header('Content-Length', (string) filesize($file))
                // Pages are never kept, so a stopped link stops at the next click; files may be, by this browser only
                ->header('Cache-Control', $extension === 'html' ? 'no-store' : 'private, max-age=86400');
        }

        return isset($refresh) ? $response->header('Set-Cookie', $refresh) : $response;
    }

    /**
     * The file a path names inside the demo's folder, or null. Refuses anything that could leave the folder:
     * "..", encoded or not, back slashes, NUL, hidden files and folders, and links pointing elsewhere.
     */
    public function resolve(string $slug, string $relative): ?string
    {
        $base = $this->siteDir($slug);
        if ($base === null) {
            return null;
        }

        $relative = rawurldecode($relative);
        if ($relative === '' || str_ends_with($relative, '/')) {
            $relative .= 'index.html';
        }
        if (str_contains($relative, "\0") || str_contains($relative, '\\') || strlen($relative) > 300) {
            return null;
        }
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment[0] === '.') {
                return null;
            }
        }

        $real = realpath($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
        if ($real === false || ! is_file($real) || ! str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return isset(self::TYPES[strtolower(pathinfo($real, PATHINFO_EXTENSION))]) ? $real : null;
    }

    private function siteDir(string $slug): ?string
    {
        $root = realpath((string) $this->config['sites_path']);
        if ($root === false || ! preg_match('#^' . self::SLUG . '$#', $slug)) {
            return null;
        }
        $dir = realpath($root . DIRECTORY_SEPARATOR . $slug);

        return $dir !== false && is_dir($dir) && str_starts_with($dir, $root . DIRECTORY_SEPARATOR) ? $dir : null;
    }

    // ------------------------------------------------------------------ the signed cookie

    public static function cookieName(string $slug): string
    {
        return 'jbs_demo_' . str_replace('-', '_', $slug);
    }

    /** @param  array{l: string, t: string, e: int, c: int}  $pass */
    public function signCookie(string $slug, array $pass): string
    {
        $payload = self::b64(json_encode(['s' => $slug] + $pass, JSON_THROW_ON_ERROR));

        return $payload . '.' . self::b64(hash_hmac('sha256', $payload, (string) $this->config['cookie_secret'], true));
    }

    /** @return array{l: string, t: string, e: int, c: int}|null */
    public function readCookie(string $slug, ?string $value): ?array
    {
        if (! is_string($value) || substr_count($value, '.') !== 1 || strlen($value) > 1024) {
            return null;
        }
        [$payload, $mac] = explode('.', $value);
        $expected = self::b64(hash_hmac('sha256', $payload, (string) $this->config['cookie_secret'], true));
        if (! hash_equals($expected, $mac)) {
            return null;
        }

        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        if (! is_array($data) || ($data['s'] ?? null) !== $slug
            || ! is_string($data['l'] ?? null) || ! is_string($data['t'] ?? null) || ! preg_match('#^' . self::TOKEN . '$#', $data['t'])
            || ! is_int($data['e'] ?? null) || ! is_int($data['c'] ?? null)) {
            return null;
        }

        return ['l' => $data['l'], 't' => $data['t'], 'e' => $data['e'], 'c' => $data['c']];
    }

    private function cookieHeader(string $slug, array $pass): string
    {
        return self::cookieName($slug) . '=' . $this->signCookie($slug, $pass)
            . '; Path=/' . $slug . '/'
            . '; Expires=' . gmdate('D, d M Y H:i:s', $pass['e']) . ' GMT'
            . '; HttpOnly'
            . (($this->config['cookie_secure'] ?? true) ? '; Secure' : '')
            . '; SameSite=Lax';
    }

    private function clearCookie(string $slug): string
    {
        return self::cookieName($slug) . '=; Path=/' . $slug . '/; Expires=Thu, 01 Jan 1970 00:00:00 GMT; HttpOnly'
            . (($this->config['cookie_secure'] ?? true) ? '; Secure' : '') . '; SameSite=Lax';
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    // ------------------------------------------------------------------ the visitor's address

    /** CF-Connecting-IP only when the connection itself comes from Cloudflare; otherwise REMOTE_ADDR */
    public function clientIp(array $server): string
    {
        $remote = (string) ($server['REMOTE_ADDR'] ?? '');
        $forwarded = trim((string) ($server['HTTP_CF_CONNECTING_IP'] ?? ''));

        if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP) && $this->fromCloudflare($remote)) {
            return $forwarded;
        }

        return $remote;
    }

    public function fromCloudflare(string $ip): bool
    {
        foreach ($this->config['cloudflare_ranges'] ?? CloudflareRanges::ALL as $range) {
            if (CloudflareRanges::contains($range, $ip)) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------ pages

    private function private(): Response
    {
        return Pages::page(403, 'This preview is private',
            'It opens from the personal link JBS Praxis sent you. Please use that link, or ask JBS Praxis for a new one.',
            $this->contact());
    }

    private function refused(string $reason, string $slug): Response
    {
        $response = $reason === 'unknown'
            ? $this->private()
            : Pages::page(410, 'This preview has ended', 'Contact JBS Praxis if you would like to see it again.', $this->contact());

        return $response->header('Set-Cookie', $this->clearCookie($slug));
    }

    private function unavailable(): Response
    {
        return Pages::page(503, 'The preview cannot open just now', 'Please try again in a minute.', $this->contact())
            ->header('Retry-After', '60');
    }

    private function contact(): string
    {
        return (string) ($this->config['contact_url'] ?? 'https://jbspraxis.com/contact');
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
