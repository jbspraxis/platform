<?php

namespace App\Livewire\Hq\Demos;

use App\Models\Demos\Demo;
use App\Models\Demos\DemoLink;
use App\Models\Organization;
use App\Support\Demos\DemoLinks as Links;
use App\Support\Leads\LeadAccess;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * HQ › Leads and proposals › Demo links (docs/DEMO_LINKS.md). A personal link per person to a clickable concept on
 * demo.jbspraxis.com: make one, copy it, extend it, stop it or re-issue it, and see every opening (time, IP address,
 * device) for 90 days.
 *
 * The screen needs crm.create (Sales, Partner, Owner): the visit log holds IP addresses, so it stays with the people
 * who send the links. Changing a link is for the person who made it, or anyone with crm.edit.
 */
#[Layout('components.layouts.hq')]
class DemoLinks extends Component
{
    /** The demo whose links are shown */
    #[Url(as: 'demo', except: '')]
    public string $demoId = '';

    /** The link whose visit log is open */
    #[Url(as: 'link', except: '')]
    public string $linkId = '';

    public bool $making = false;

    public string $name = '';

    public string $email = '';

    public string $phone = '';

    public string $leadId = '';

    public string $expiresOn = '';

    /** The link whose "Extend" panel is open, and the date chosen there */
    public string $extendingId = '';

    public string $extendOn = '';

    /** The link just made or re-issued, offered for copying at the top */
    #[Locked]
    public string $madeId = '';

    #[Locked]
    public ?string $flash = null;

    public function mount(): void
    {
        $this->authorize('crm.create');

        // A bell or an email opens one link's visits: show its demo
        if ($this->linkId !== '' && ($link = DemoLink::find($this->linkId))) {
            $this->demoId = $link->demo_id;
        }
    }

    public function selectDemo(string $id): void
    {
        $this->demoId = Demo::query()->whereKey($id)->value('id') ?? '';
        $this->reset(['linkId', 'extendingId', 'making', 'madeId', 'flash']);
    }

    public function make(): void
    {
        $this->authorize('crm.create');
        $this->resetErrorBag();
        $this->making = true;
        $this->madeId = '';
        $this->expiresOn = Links::defaultExpiryDate();
        $this->leadId = (string) ($this->demo()?->organization_id ?? '');
    }

    public function cancel(): void
    {
        $this->reset(['making', 'name', 'email', 'phone', 'leadId', 'expiresOn']);
        $this->resetErrorBag();
    }

    public function create(): void
    {
        $this->authorize('crm.create');
        $demo = $this->demo();
        abort_unless($demo, 404);

        $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+()\s.-]*$/'],
            'leadId' => ['nullable', 'uuid'],
            'expiresOn' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ], [], ['name' => 'name', 'leadId' => 'lead', 'expiresOn' => 'expiry date']);

        if ($this->leadId !== '' && ! LeadAccess::find($this->leadId)) {
            $this->addError('leadId', 'That lead is not there any more.');

            return;
        }

        try {
            $link = Links::create($demo, [
                'recipient_name' => $this->name,
                'recipient_email' => $this->email,
                'recipient_phone' => $this->phone,
                'organization_id' => $this->leadId ?: null,
                'expires_on' => $this->expiresOn,
            ], Auth::user());
        } catch (InvalidArgumentException $e) {
            $this->addError('expiresOn', $e->getMessage());

            return;
        }

        $this->madeId = $link->id;
        $this->flash = 'The link for ' . $link->recipient_name . ' is ready. Copy it and send it to them; it works until '
            . Links::day($link->expires_at) . '.';
        $this->reset(['making', 'name', 'email', 'phone', 'leadId', 'expiresOn']);
    }

    public function openExtend(string $id): void
    {
        $link = $this->changeable($id);
        $this->extendingId = $link->id;
        $this->extendOn = ($link->expires_at && $link->expires_at->isFuture() ? $link->expires_at : now())
            ->copy()->timezone(Links::TIMEZONE)->addDays(7)->toDateString();
        $this->resetErrorBag();
    }

    public function closeExtend(): void
    {
        $this->reset(['extendingId', 'extendOn']);
        $this->resetErrorBag();
    }

    public function extendBy(string $id, int $days): void
    {
        abort_unless(in_array($days, [7, 15], true), 422);
        $this->extend($id, fn (DemoLink $link) => Links::extendBy($link, $days, Auth::user()));
    }

    public function extendTo(string $id): void
    {
        $this->validate(['extendOn' => ['required', 'date_format:Y-m-d']], [], ['extendOn' => 'date']);
        $this->extend($id, fn (DemoLink $link) => Links::extendTo($link, $this->extendOn, Auth::user()));
    }

    private function extend(string $id, callable $change): void
    {
        $link = $this->changeable($id);
        try {
            $link = $change($link);
        } catch (InvalidArgumentException $e) {
            $this->extendingId = $link->id;
            $this->addError('extendOn', $e->getMessage());

            return;
        }

        $this->reset(['extendingId', 'extendOn']);
        $this->flash = 'The link for ' . $link->recipient_name . ' now works until ' . Links::day($link->expires_at) . '.';
    }

    public function stop(string $id): void
    {
        $link = Links::stop($this->changeable($id), Auth::user());
        $this->extendingId = '';
        $this->flash = 'The link for ' . $link->recipient_name . ' is stopped. Opening it now shows “This preview has ended”.';
    }

    public function reissue(string $id): void
    {
        $new = Links::reissue($this->changeable($id), Auth::user());
        $this->extendingId = '';
        $this->madeId = $new->id;
        $this->flash = 'A new link for ' . $new->recipient_name . ' is ready, and the old one is stopped. Copy the new one and send it.';
    }

    public function showVisits(string $id): void
    {
        $this->linkId = $this->linkId === $id ? '' : (DemoLink::query()->whereKey($id)->value('id') ?? '');
    }

    private function changeable(string $id): DemoLink
    {
        $this->authorize('crm.create');
        $link = DemoLink::query()->with('demo')->findOrFail($id);
        abort_unless($this->mayChange($link), 403);

        return $link;
    }

    private function mayChange(DemoLink $link): bool
    {
        $user = Auth::user();

        return $user !== null && ($link->created_by === $user->id || $user->can('crm.edit'));
    }

    private function demo(): ?Demo
    {
        $demos = Demo::query()->orderBy('created_at');

        return ($this->demoId !== '' ? (clone $demos)->whereKey($this->demoId)->first() : null) ?? $demos->first();
    }

    public function render()
    {
        $demo = $this->demo();
        $this->demoId = $demo?->id ?? '';

        $demos = Demo::query()->with('lead:id,name')->orderBy('created_at')
            ->withCount(['links as live_links' => fn ($q) => $q->whereNull('stopped_at')->where('expires_at', '>', now())])
            ->withSum('links as all_opens', 'opens')->get();

        $links = $demo
            ? DemoLink::query()->with(['demo', 'lead:id,name', 'creator:id,first_name,last_name', 'replacement:id,recipient_name,created_at'])
                ->where('demo_id', $demo->id)->latest('created_at')->get()
            : collect();

        $open = $this->linkId !== '' ? $links->firstWhere('id', $this->linkId) : null;
        $made = $this->madeId !== '' ? $links->firstWhere('id', $this->madeId) : null;

        return view('livewire.hq.demos.links', [
            'demo' => $demo,
            'demos' => $demos,
            'links' => $links,
            'openLink' => $open,
            'visits' => $open ? $open->visits()->limit(200)->get() : collect(),
            'madeLink' => $made,
            'url' => fn (DemoLink $link) => Links::url($link),
            'mayChange' => fn (DemoLink $link) => $this->mayChange($link),
            'leads' => Organization::query()->whereIn('status', LeadAccess::STATUSES)->whereNull('deleted_at')
                ->orderBy('name')->limit(500)->get(['id', 'name']),
            'visitDays' => (int) config('demos.visit_days', 90),
        ])->title('Demo links');
    }
}
