<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The demo gate's API (docs/DEMO_LINKS.md) is server to server: the gate on demo.jbspraxis.com proves itself with
 * the shared secret DEMO_GATE_KEY in X-Demo-Gate-Key. Compared in constant time (both sides hashed first, so the
 * length of the key is not given away either). No key configured refuses everything; ten wrong keys from one
 * address in a minute are told to wait.
 */
class VerifyDemoGateKey
{
    public const HEADER = 'X-Demo-Gate-Key';

    public const WRONG_KEYS_PER_MINUTE = 10;

    public function handle(Request $request, Closure $next): Response
    {
        $bucket = 'demo-gate-wrong-key:' . $request->ip();
        if (RateLimiter::tooManyAttempts($bucket, self::WRONG_KEYS_PER_MINUTE)) {
            return $this->refuse(429, 'too_many');
        }

        $expected = (string) config('demos.gate_key');
        $given = (string) $request->header(self::HEADER, '');

        if ($expected === '' || ! hash_equals(hash('sha256', $expected), hash('sha256', $given))) {
            RateLimiter::hit($bucket, 60);

            return $this->refuse(401, 'unauthorised');
        }

        return $next($request);
    }

    private function refuse(int $status, string $reason): Response
    {
        return response()->json(['ok' => false, 'reason' => $reason], $status, ['Cache-Control' => 'no-store']);
    }
}
