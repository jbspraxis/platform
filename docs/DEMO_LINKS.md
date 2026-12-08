# Demo links

Personal links to clickable concepts on demo.jbspraxis.com. Version 1, 1 December 2026.

A concept we build for a prospect (the first is Beyond The Greens, `demo.jbspraxis.com/btg`) is a static site
behind a small PHP gate. Nobody sees it without a **personal link** made in HQ, and HQ records every opening.
Built to the owner's decisions of 1 December 2026; the gate itself is described in
[`demo-gate/README.md`](../demo-gate/README.md).

## 1. The owner's decisions (1 Dec 2026)

- Each person gets their own link: `https://demo.jbspraxis.com/btg/k/{token}`.
- A link lasts **15 days** by default. It can be stopped, extended or re-issued from HQ at any time.
- Every opening is recorded: count, first and last opened, time, **IP address**, device and browser. Visits are
  kept **90 days**, then pruned.
- The first opening of each link **emails the owner and rings the HQ bell**.
- The first demo is slug `btg`, "Beyond The Greens concept", tied to its lead when HQ has one by that name.

## 2. The screen

**HQ › Leads and proposals › Demo links** (`/intelligence/demo-links`, route `hq.crm.demo-links`).

Needs `crm.create`: Sales & Marketing, Partner and Owner. The visit log holds IP addresses, so people who only
read leads (Finance, Delivery) do not see it. Changing a link is for the person who made it or anyone with
`crm.edit`.

- **Demos**: one button per demo, with its active links, openings and lead.
- **New link**: name (required), email and phone (optional), lead (optional; the demo's own lead is offered
  first), and **Works until**, a date defaulting to 15 days ahead. A link works to the end of that day, Lagos time.
- **The links table**: status (**Active**, **Stopped** or **Expired**), opens, first and last opened, and the last
  IP address and device.
- **Actions**: Copy link · Extend (+7 days, +15 days, or a chosen date; from the current end, or from today when
  it has already expired, which brings it back) · Stop (final for that token) · Re-issue (a new token for the
  same person; the old one stops and points to the new one) · Visits (every opening in the last 90 days: time,
  IP address, device, and the browser's own description).

Every change is in the audit log: `DEMO_LINK_CREATED`, `DEMO_LINK_EXTENDED`, `DEMO_LINK_STOPPED`,
`DEMO_LINK_REISSUED` (target `demo_links`).

## 3. The tables

| Table | What it holds |
|---|---|
| `demos` | slug (the folder on the gate), title, lead (`organization_id`), `is_active` (off stops all its links) |
| `demo_links` | token (32 random letters and digits, hidden on the model), recipient name, email, phone, lead, `expires_at`, `stopped_at`/`stopped_by`, `replaced_by`, `opens`, `first_opened_at`, `last_opened_at`, `last_ip`, `last_device` |
| `demo_visits` | one row per opening: `ip`, `device` ("iPhone · Safari"), `user_agent`, `created_at` |

`demos:prune` (daily, 03:45) removes visits older than 90 days and clears `last_ip`/`last_device` on links not
opened since. The counts stay: they name nobody.

A new demo is a row in `demos` (slug, title, optional lead) plus its files in `~/demo-gate/sites/{slug}/`.

Demos so far: `btg` (Beyond The Greens, 1 Dec 2026), `heritage` (Heritage Junior Church, for the Junior Church of
RCCG Blessed Heritage Parish, 2 Dec 2026, migration `2026_12_02_180000_add_heritage_junior_church_demo`) and `nbet`
(the NBET Ledger prototype with Xelux Consulting, sample data with fictional names, 8 Dec 2026, migration
`2026_12_08_120000_add_nbet_ledger_demo`, tied to the Xelux Consulting lead). The screen opens on the oldest demo; pick
another with its button.

## 4. The gate API

Server to server, from the gate to HQ. On the HQ host, outside the `web` group (no session, cookies or CSRF),
registered before HQ's catch-all in `routes/web.php`.

- **Key**: header `X-Demo-Gate-Key`, the value of `DEMO_GATE_KEY` in HQ's `.env` (and in the gate's
  `config.php`). Compared in constant time (`hash_equals` over SHA-256 of both sides). Empty refuses everything.
  Ten wrong keys from one address in a minute: 429 for that minute.
- **Rate limit** (`demo-gate`): 300 a minute for the gate, 30 a minute for any one token.

| Call | Body | Does |
|---|---|---|
| `POST /api/demo-gate/open` | `{slug, token, ip, user_agent}` | Validates; on yes records a visit, counts the opening, and on the first one rings the bell and emails the owners and the maker |
| `POST /api/demo-gate/check` | `{slug, token}` | Validates only; records nothing |

Both answer `200 {"ok": true, "link_id", "expires_at", "label"}` (label: the demo's title) or
`200 {"ok": false, "reason": "expired" | "stopped" | "unknown"}`. A body of the wrong shape is
`422 {"ok": false, "reason": "invalid"}`; a wrong key `401`.

The first-opening email (`App\Mail\DemoOpenedMail`, English, internal) is sent after the gate has its answer,
so a slow mail server never holds up the visitor. Recipients: every active Owner, plus whoever made the link.

## 5. Settings

| `.env` | Meaning |
|---|---|
| `DEMO_GATE_KEY` | The shared secret. Long and random; the same value goes in the gate's `config.php` |
| `DEMO_GATE_URL` | Where the links point. Default `https://demo.jbspraxis.com` |

The 15 days and 90 days are in `config/demos.php`.
