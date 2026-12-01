<?php

declare(strict_types=1);

namespace DemoGate;

/** One answer: a status, its headers (a name may repeat, as Set-Cookie does), and a body or a file to send */
final class Response
{
    /** @var list<array{string, string}> */
    public array $headers = [];

    public function __construct(public int $status, public ?string $body = null, public ?string $file = null)
    {
    }

    public function header(string $name, string $value): self
    {
        $this->headers[] = [$name, $value];

        return $this;
    }

    /** The first value of a header */
    public function get(string $name): ?string
    {
        foreach ($this->headers as [$n, $v]) {
            if (strcasecmp($n, $name) === 0) {
                return $v;
            }
        }

        return null;
    }

    /** Every answer, whatever it is, is kept out of search engines and carries the same safe defaults */
    public function withDefaults(): self
    {
        foreach ([
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Cache-Control' => 'no-store',
        ] as $name => $value) {
            if ($this->get($name) === null) {
                $this->header($name, $value);
            }
        }

        return $this;
    }

    public function send(): void
    {
        $this->withDefaults();
        http_response_code($this->status);
        foreach ($this->headers as [$name, $value]) {
            header($name . ': ' . $value, false);
        }
        if ($this->file !== null) {
            readfile($this->file);
        } elseif ($this->body !== null) {
            echo $this->body;
        }
    }
}
