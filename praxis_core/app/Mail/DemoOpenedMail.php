<?php

namespace App\Mail;

use DateTimeInterface;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Support\Carbon;

/**
 * A demo link was opened for the first time (docs/DEMO_LINKS.md): to the owners and to whoever made the link.
 * Internal, English only (send with ->locale('en')). It says who opened which demo, when, where from and on what,
 * and links to the link's visit log in HQ. Never the token itself.
 */
class DemoOpenedMail extends BrandedMail
{
    public $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public static function firstOpen(string $demo, string $recipient, ?string $firstName, DateTimeInterface $at, ?string $ip, ?string $device, string $linkId): static
    {
        return new static([
            'demo' => $demo, 'recipient' => $recipient, 'first_name' => $firstName,
            'at' => Carbon::instance($at)->utc()->toIso8601String(), 'ip' => $ip, 'device' => $device, 'link' => $linkId,
        ]);
    }

    protected function subjectLine(): string
    {
        return __('emails.demo_links.subject', ['recipient' => $this->data['recipient'], 'demo' => $this->data['demo']]);
    }

    public function content(): Content
    {
        $when = Carbon::parse($this->data['at'])->setTimezone('Africa/Lagos')->locale('en')->isoFormat('dddd D MMMM YYYY, HH:mm') . ' (Lagos time)';

        return new Content(view: 'emails.demo-opened', with: [
            'demo' => $this->data['demo'],
            'recipient' => $this->data['recipient'],
            'firstName' => $this->data['first_name'] ?? null,
            'facts' => [
                __('emails.demo_links.fact_who') => $this->data['recipient'],
                __('emails.demo_links.fact_demo') => $this->data['demo'],
                __('emails.demo_links.fact_when') => $when,
                __('emails.demo_links.fact_device') => $this->data['device'] ?? null,
                __('emails.demo_links.fact_ip') => $this->data['ip'] ?? null,
            ],
            'url' => route('hq.crm.demo-links', ['link' => $this->data['link']]),
        ]);
    }

    /** Internal: the owners and the person who made the link */
    public static function locales(): array
    {
        return ['en'];
    }

    public static function samples(): array
    {
        return [
            'first-open' => static::firstOpen('Beyond The Greens concept', 'Deji Adeyemi', 'Ada',
                Carbon::parse('2026-12-02 09:41:00', 'UTC'), '102.89.33.10', 'iPhone · Safari', '00000000-0000-0000-0000-000000000000'),
        ];
    }
}
