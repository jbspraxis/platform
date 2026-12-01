{{-- A demo link was opened for the first time (internal, English only): who, which demo, when, where from. --}}
<x-mail.layout :preheader="__('emails.demo_links.preheader', ['recipient' => $recipient])" :headline="__('emails.demo_links.headline')" :internal="true">
    <x-mail.greeting :first-name="$firstName" />
    <x-mail.p>{{ __('emails.demo_links.intro', ['recipient' => $recipient, 'demo' => $demo]) }}</x-mail.p>
    <x-mail.facts :rows="$facts" />
    <x-mail.button :url="$url" :label="__('emails.demo_links.button')" />
    <x-mail.small>{{ __('emails.demo_links.later') }}</x-mail.small>
    <x-slot:reason>{{ __('emails.common.reason_internal') }}</x-slot:reason>
</x-mail.layout>
