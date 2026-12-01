<?php

declare(strict_types=1);

namespace DemoGate;

/**
 * Asks HQ about a link over its demo gate API (POST /api/demo-gate/open and /check), proving itself with the
 * shared key in X-Demo-Gate-Key. Returns HQ's answer, or null when HQ could not be asked or answered oddly
 * (down, slow, a wrong key, too many requests): the gate then says "try again in a minute".
 */
class HqClient
{
    public function __construct(private string $apiUrl, private string $key, private int $timeout = 6)
    {
    }

    /** @return array<string, mixed>|null */
    public function open(string $slug, string $token, string $ip, string $userAgent): ?array
    {
        return $this->post('open', ['slug' => $slug, 'token' => $token, 'ip' => $ip, 'user_agent' => $userAgent]);
    }

    /** @return array<string, mixed>|null */
    public function check(string $slug, string $token): ?array
    {
        return $this->post('check', ['slug' => $slug, 'token' => $token]);
    }

    /** @return array<string, mixed>|null */
    protected function post(string $action, array $body): ?array
    {
        $curl = curl_init(rtrim($this->apiUrl, '/') . '/' . $action);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Demo-Gate-Key: ' . $this->key,
                'User-Agent: jbs-demo-gate/1',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if (! is_string($raw) || $status !== 200) {
            error_log('demo-gate: HQ ' . $action . ' answered ' . $status . ($error !== '' ? ' (' . $error . ')' : ''));

            return null;
        }

        $answer = json_decode($raw, true);

        return is_array($answer) && is_bool($answer['ok'] ?? null) ? $answer : null;
    }
}
