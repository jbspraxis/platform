<?php

namespace App\Http\Controllers;

use App\Support\Demos\DemoLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * What the gate on demo.jbspraxis.com asks HQ (docs/DEMO_LINKS.md section 4). Server to server, behind
 * VerifyDemoGateKey and the demo-gate rate limit:
 *
 *   POST /api/demo-gate/open   {slug, token, ip, user_agent}  a visitor followed a personal link: answer, and record it
 *   POST /api/demo-gate/check  {slug, token}                  re-check a link the gate let in earlier: answer only
 *
 * Both answer 200 {ok: true, link_id, expires_at, label} or 200 {ok: false, reason: expired|stopped|unknown};
 * a request of the wrong shape is 422 {ok: false, reason: invalid}.
 */
class DemoGateController extends Controller
{
    public function open(Request $request): JsonResponse
    {
        $input = $this->input($request, [
            'ip' => ['nullable', 'string', 'max:64'],
            'user_agent' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($input === null) {
            return $this->answer(['ok' => false, 'reason' => 'invalid'], 422);
        }

        return $this->answer(DemoLinks::open($input['slug'], $input['token'], $input['ip'] ?? null, $input['user_agent'] ?? null));
    }

    public function check(Request $request): JsonResponse
    {
        $input = $this->input($request);
        if ($input === null) {
            return $this->answer(['ok' => false, 'reason' => 'invalid'], 422);
        }

        return $this->answer(DemoLinks::check($input['slug'], $input['token']));
    }

    /** @return array<string, mixed>|null */
    private function input(Request $request, array $more = []): ?array
    {
        $validator = Validator::make($request->all(), [
            'slug' => ['required', 'string', 'max:40'],
            'token' => ['required', 'string', 'max:64'],
        ] + $more);

        return $validator->fails() ? null : $validator->validated();
    }

    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
