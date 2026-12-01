# Demo gate (demo.jbspraxis.com)

A small PHP 8.3 gate, no framework, in front of the clickable concepts JBS Praxis sends to prospects. Nothing on
demo.jbspraxis.com opens without a personal link made in **HQ › Leads and proposals › Demo links**; HQ decides
whether each link still works and records every opening. The HQ side is described in
[`docs/DEMO_LINKS.md`](../docs/DEMO_LINKS.md).

```
demo-gate/
  public/index.php      every request comes here (the document root)
  public/.htaccess      routes everything to index.php, no listings, X-Robots-Tag
  src/                  Gate (routing, cookie, files), HqClient, Pages, CloudflareRanges, Response
  config.example.php    copy to config.php (outside the document root) and fill in
  tests/gate-test.php   php demo-gate/tests/gate-test.php
  sites/{slug}/         each demo's static files, on the server only (not in git)
```

## What it does

| Request | Answer |
|---|---|
| `GET /btg/k/{token}` | Asks HQ `POST /api/demo-gate/open` (slug, token, visitor IP, user agent). Yes: sets the cookie and redirects to `/btg/`. Stopped or expired: **410** "This preview has ended". Unknown: **403**. HQ unreachable: **503**, try again. |
| `GET /btg/…` with the cookie | Serves the file from `sites/btg/`. Re-checks with HQ `POST /api/demo-gate/check` at most every 10 minutes (and at once when the cookie's own end has passed); a stopped or expired link gets the 410 and the cookie is cleared. If HQ cannot be reached, a link that has not reached its end keeps working. |
| `GET /btg/…` without it | **403** "This preview is private" |
| `GET /`, any other slug | **403** |
| `GET /robots.txt` | `Disallow: /` |

- **Cookie** `jbs_demo_{slug}`, path `/{slug}/`: link id, token, expiry and when it was last checked, signed with
  HMAC-SHA256 (`cookie_secret`). HttpOnly, Secure, SameSite=Lax; it expires with the link.
- **Files**: only from `sites/{slug}/`, resolved with `realpath` and refused if they leave the folder; `..`
  (encoded or not), back slashes, NUL and hidden files or folders are refused, and only known file types are sent.
  HTML is `no-store` (a stopped link stops at the next click); other files are `private, max-age=86400`.
- **Every answer** carries `X-Robots-Tag: noindex, nofollow`, `nosniff`, `Referrer-Policy: no-referrer`.
- **Visitor IP**: `CF-Connecting-IP` only when `REMOTE_ADDR` is one of Cloudflare's ranges
  (`src/CloudflareRanges.php`, from https://www.cloudflare.com/ips/); otherwise `REMOTE_ADDR`.
- Each gate page carries: "Visits to this preview are recorded (time, IP address, device) for 90 days."

## Deploying it (cPanel, account smartqaq)

Done once by the lead session; nothing here deploys itself.

1. **HQ first.** Merge the PR so HQ has the tables and the API. In HQ's `.env` on the server set
   `DEMO_GATE_KEY` to a long random value (`php -r "echo bin2hex(random_bytes(32));"`) and
   `DEMO_GATE_URL=https://demo.jbspraxis.com`, then `php artisan config:cache`.
2. **Folder.** Copy `demo-gate/` to `~/demo-gate/` (outside `public_html`): `public/`, `src/`,
   `config.example.php`. Not `tests/`.
3. **Config.** `cp ~/demo-gate/config.example.php ~/demo-gate/config.php`, then fill in `gate_key` (the same
   value as `DEMO_GATE_KEY`), a new `cookie_secret` (another random value, at least 32 characters), and leave
   `sites_path` as `__DIR__ . '/sites'`. `chmod 600 ~/demo-gate/config.php`.
4. **The demo's files.** Copy the built concept into `~/demo-gate/sites/btg/` so that
   `~/demo-gate/sites/btg/index.html` exists. Only what the browser needs: `index.html`, `manifest.webmanifest`,
   `css/`, `js/`, `img/`, `data/`. Not `docs/`, `scripts/`, `package.json` or `README.md`.
5. **Subdomain.** cPanel › Domains › create `demo.jbspraxis.com` with document root `~/demo-gate/public`.
   PHP 8.3 (PHP Selector / MultiPHP), with the `curl` extension.
6. **DNS and TLS.** Point `demo` at the server like the other subdomains (proxied through Cloudflare or not; the
   gate handles both) and issue the certificate (AutoSSL or Let's Encrypt). The cookie is `Secure`, so the
   site must be HTTPS.
   If `hq.jbspraxis.com` sits behind Cloudflare with Bot Fight Mode or a WAF challenge, make sure the gate's
   server-to-server `POST /api/demo-gate/*` calls are not challenged (a WAF skip rule for that path), or the gate
   answers 503. A quick check from the server:
   `curl -s -X POST -H "X-Demo-Gate-Key: <key>" -H "Content-Type: application/json" -d '{"slug":"btg","token":"x"}' https://hq.jbspraxis.com/api/demo-gate/check`
   should print `{"ok":false,"reason":"unknown"}`.
7. **Smoke test.**
   - `curl -I https://demo.jbspraxis.com/` gives 403 with `X-Robots-Tag: noindex, nofollow`.
   - `curl https://demo.jbspraxis.com/robots.txt` gives `Disallow: /`.
   - `curl -I https://demo.jbspraxis.com/btg/` gives 403.
   - Make a link for yourself in HQ › Demo links, open it on your phone: the concept opens, and HQ shows
     1 opening with your IP and device, your bell rings and the email arrives.
   - Stop it in HQ, wait 10 minutes (or clear the site's cookie) and reload: "This preview has ended" (410).
   - Re-issue or delete your test link afterwards.

A new demo later: add its row in HQ (`demos` table: slug, title, optional lead) and its files in
`~/demo-gate/sites/{slug}/`. The gate needs no change.

**Rotating the secrets.** `DEMO_GATE_KEY`: change it in HQ's `.env` and in `config.php` together (the gate
answers 503 in between). `cookie_secret`: change it alone; visitors are signed out and open their link again.

## Running it locally

```
php demo-gate/tests/gate-test.php
```

Against a local HQ, with a copy of the concept:

```
# config.php: hq_api_url http://hq.localhost:8144/api/demo-gate, cookie_secure false, sites_path → a folder with btg/
php -S 127.0.0.1:8145 -t demo-gate/public demo-gate/public/index.php
```
