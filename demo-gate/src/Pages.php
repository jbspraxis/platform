<?php

declare(strict_types=1);

namespace DemoGate;

/** The gate's own pages: calm, one message, the way to JBS Praxis, and the line about what is recorded */
final class Pages
{
    public const RECORDED = 'Visits to this preview are recorded (time, IP address, device) for 90 days.';

    public static function page(int $status, string $title, string $message, string $contactUrl, ?string $back = null): Response
    {
        $e = fn (string $text) => htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $link = $back !== null
            ? '<a class="btn" href="' . $e($back) . '">Back to the start</a>'
            : '<a class="btn" href="' . $e($contactUrl) . '">Contact JBS Praxis</a>';
        $recorded = $e(self::RECORDED);
        $titleHtml = $e($title);
        $messageHtml = $e($message);

        $html = <<<HTML
<!doctype html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>{$titleHtml} · JBS Praxis</title>
<style>
  :root { color-scheme: light; --ink: #0F2A33; --muted: #5B6B73; --teal: #0E5A63; --paper: #FFFFFF; --mist: #F3F6F7; --line: #DCE4E7; }
  * { box-sizing: border-box; }
  body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px 16px; background: var(--mist);
    font: 16px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; color: var(--ink); }
  main { width: 100%; max-width: 440px; background: var(--paper); border: 1px solid var(--line); border-radius: 12px; padding: 32px 28px; text-align: center; }
  .mark { font-weight: 700; letter-spacing: 0.08em; font-size: 0.75rem; color: var(--teal); text-transform: uppercase; margin: 0 0 20px; }
  h1 { font-size: 1.375rem; line-height: 1.3; margin: 0 0 8px; }
  p { margin: 0 0 20px; color: var(--muted); }
  .btn { display: inline-block; padding: 10px 18px; border-radius: 8px; background: var(--teal); color: #fff; text-decoration: none; font-weight: 600; }
  .btn:focus-visible { outline: 3px solid #7FC4CB; outline-offset: 2px; }
  small { display: block; margin-top: 24px; font-size: 0.75rem; color: var(--muted); }
</style>
</head>
<body>
<main>
  <p class="mark">JBS Praxis</p>
  <h1>{$titleHtml}</h1>
  <p>{$messageHtml}</p>
  {$link}
  <small>{$recorded}</small>
</main>
</body>
</html>
HTML;

        return (new Response($status, $html))
            ->header('Content-Type', 'text/html; charset=utf-8')
            ->header('Cache-Control', 'no-store');
    }
}
