<?php

/*
| The demo gate's settings (demo-gate/README.md). Copy to config.php next to public/ (outside the document
| root), fill it in, and keep it out of git: it holds two secrets.
*/

return [
    // HQ's demo gate API, without the action at the end
    'hq_api_url' => 'https://hq.jbspraxis.com/api/demo-gate',

    // The same value as DEMO_GATE_KEY in HQ's .env
    'gate_key' => 'paste DEMO_GATE_KEY here',

    // Signs the visitor's cookie. At least 32 characters, used nowhere else:
    //   php -r "echo bin2hex(random_bytes(32));"
    // Changing it signs every visitor out; their personal links still work.
    'cookie_secret' => 'paste a new random value here',

    // Where each demo's static files are: sites/btg/index.html is demo.jbspraxis.com/btg/
    'sites_path' => __DIR__ . '/sites',

    // Where the gate's pages send people
    'contact_url' => 'https://jbspraxis.com/contact',

    // Secure cookies need HTTPS; false only for a local test over http://
    'cookie_secure' => true,

    // Optional: replace the built-in Cloudflare ranges (src/CloudflareRanges.php)
    // 'cloudflare_ranges' => [...],
];
