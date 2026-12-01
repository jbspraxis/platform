<?php

declare(strict_types=1);

/*
| demo.jbspraxis.com: every request comes through here (.htaccess), so nothing in a demo's folder is ever served
| without a personal link. See demo-gate/README.md. The settings live in config.php one level up, outside the
| document root, or wherever DEMO_GATE_CONFIG points.
*/

require dirname(__DIR__) . '/src/Response.php';
require dirname(__DIR__) . '/src/Pages.php';
require dirname(__DIR__) . '/src/CloudflareRanges.php';
require dirname(__DIR__) . '/src/HqClient.php';
require dirname(__DIR__) . '/src/Gate.php';

$configFile = getenv('DEMO_GATE_CONFIG') ?: dirname(__DIR__) . '/config.php';

try {
    $config = is_file($configFile) ? require $configFile : null;
    if (! is_array($config)) {
        throw new RuntimeException('no config.php at ' . $configFile);
    }

    $gate = new DemoGate\Gate($config, new DemoGate\HqClient((string) $config['hq_api_url'], (string) $config['gate_key']));
    $response = $gate->handle($_SERVER, $_COOKIE);
} catch (Throwable $e) {
    error_log('demo-gate: ' . $e->getMessage());
    $response = DemoGate\Pages::page(503, 'The preview cannot open just now', 'Please try again in a minute.', 'https://jbspraxis.com/contact');
}

$response->send();
