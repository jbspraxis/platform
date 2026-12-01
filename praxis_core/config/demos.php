<?php

/*
| Demo links (docs/DEMO_LINKS.md): personal links to clickable concepts on demo.jbspraxis.com, made in
| HQ › Leads and proposals › Demo links. The gate on demo.jbspraxis.com asks HQ about each link over
| /api/demo-gate/*, proving itself with DEMO_GATE_KEY (the same value sits in the gate's config.php).
*/

return [
    // The shared secret the gate sends as X-Demo-Gate-Key. Empty: the gate API refuses every request.
    'gate_key' => env('DEMO_GATE_KEY', ''),

    // Where the links point
    'gate_url' => rtrim((string) env('DEMO_GATE_URL', 'https://demo.jbspraxis.com'), '/'),

    // A new link lasts this many days unless another date is chosen (owner, 1 Dec 2026)
    'link_days' => 15,

    // Visits (time, IP address, device) are kept this many days (owner, 1 Dec 2026)
    'visit_days' => 90,
];
