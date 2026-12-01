@php
    /**
     * HQ › Leads and proposals › Demo links (docs/DEMO_LINKS.md). The demos, a personal link per person, what each
     * link has done, and the buttons that extend, stop or re-issue it.
     */
    $at = fn ($t) => $t ? \Carbon\Carbon::parse($t)->timezone('Africa/Lagos')->format('j M Y, H:i') : '—';
    $statusLabel = ['active' => 'Active', 'stopped' => 'Stopped', 'expired' => 'Expired'];
    $statusTone = ['active' => 'pill-success', 'stopped' => 'pill-danger', 'expired' => 'pill-warning'];
@endphp
<div class="demos">
    @assets
    <style>
        /* Only what the shared component classes don't cover. Brand tokens only. */
        .demo-list { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 20px; }
        .demo-list .segmented-item { flex-direction: column; align-items: flex-start; gap: 2px; white-space: normal; }
        .demo-list .segmented-item small { font-weight: 400; color: var(--color-muted); font-size: 0.75rem; }
        .demo-made { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }
        .demo-made code, .demo-url { flex: 1 1 320px; min-width: 0; overflow-wrap: anywhere; padding: 8px 10px;
            background: var(--color-mist); border-radius: 8px; font-size: 0.8125rem; color: var(--color-ink); }
        .demo-table td small { display: block; color: var(--color-muted); font-size: 0.8125rem; }
        .demo-table td.num { font-variant-numeric: tabular-nums; }
        .demo-actions { display: flex; flex-wrap: wrap; gap: 4px; justify-content: flex-end; }
        .demo-panel td { background: var(--color-mist); }
        .demo-extend { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 8px 12px; }
        .demo-extend .field { margin: 0; }
        .demo-visits { width: 100%; border-collapse: collapse; font-size: 0.8125rem; }
        .demo-visits th, .demo-visits td { padding: 6px 8px; text-align: left; border-bottom: 1px solid var(--color-line); vertical-align: top; }
        .demo-visits td.agent { color: var(--color-muted); overflow-wrap: anywhere; max-width: 420px; }
        .demo-form { max-width: 720px; }
        .demo-two { display: flex; flex-wrap: wrap; gap: 0 16px; }
        .demo-two .field { flex: 1 1 240px; min-width: 0; }
    </style>
    @endassets

    <div class="page-header">
        <div>
            <h1 class="page-title">Demo links</h1>
            <p class="page-subtitle">
                A personal link per person to a clickable concept on demo.jbspraxis.com. Every opening is counted, with
                its time, IP address and device (kept {{ $visitDays }} days), and the first one rings your bell and
                emails you. Stop, extend or re-issue a link at any time.
            </p>
        </div>
        @if ($demo && ! $making)
            <div class="page-actions">
                <button type="button" class="btn btn-primary" wire:click="make">New link</button>
            </div>
        @endif
    </div>

    @if ($demos->isEmpty())
        <div class="empty-state"><p>No demos yet. A demo is added with its files on demo.jbspraxis.com (docs/DEMO_LINKS.md).</p></div>
    @else
        <nav class="demo-list segmented" aria-label="Demos">
            @foreach ($demos as $d)
                <button type="button" class="segmented-item {{ $demo && $demo->id === $d->id ? 'is-active' : '' }}"
                        aria-pressed="{{ $demo && $demo->id === $d->id ? 'true' : 'false' }}"
                        wire:click="selectDemo('{{ $d->id }}')" wire:key="demo-{{ $d->id }}">
                    <span>{{ $d->title }}</span>
                    <small>
                        /{{ $d->slug }} &middot; {{ $d->live_links }} active {{ \Illuminate\Support\Str::plural('link', $d->live_links) }}
                        &middot; {{ (int) $d->all_opens }} {{ \Illuminate\Support\Str::plural('opening', (int) $d->all_opens) }}
                        @if ($d->lead) &middot; {{ $d->lead->name }} @endif
                        @if (! $d->is_active) &middot; switched off @endif
                    </small>
                </button>
            @endforeach
        </nav>
    @endif

    @if ($flash)
        <div class="alert alert-success" role="status" wire:key="flash-{{ md5($flash) }}">{{ $flash }}</div>
    @endif

    @if ($madeLink)
        <div class="card" wire:key="made-{{ $madeLink->id }}">
            <h2 class="card-title">The link for {{ $madeLink->recipient_name }}</h2>
            <div class="demo-made">
                <code>{{ $url($madeLink) }}</code>
                <button type="button" class="btn btn-sm"
                        x-data="{ copied: false }"
                        x-on:click="navigator.clipboard.writeText(@js($url($madeLink))).then(() => { copied = true; setTimeout(() => copied = false, 2000); })"
                        x-text="copied ? 'Copied' : 'Copy link'">Copy link</button>
            </div>
            <p class="help">Personal to {{ $madeLink->recipient_name }}: anyone holding it can open the demo until {{ \App\Support\Demos\DemoLinks::day($madeLink->expires_at) }}. Copy it again from the list at any time.</p>
        </div>
    @endif

    @if ($making && $demo)
        <div class="card demo-form">
            <h2 class="card-title">A new link to the {{ $demo->title }}</h2>

            <div class="demo-two">
                <div class="field">
                    <label class="label" for="demo-name">Who it is for</label>
                    <input id="demo-name" type="text" class="input" wire:model="name" maxlength="150" autocomplete="off">
                    @error('name')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="field">
                    <label class="label" for="demo-expires">Works until</label>
                    <input id="demo-expires" type="date" class="input" wire:model="expiresOn" min="{{ now()->timezone('Africa/Lagos')->toDateString() }}">
                    <p class="help">The end of that day, Lagos time. 15 days unless you change it.</p>
                    @error('expiresOn')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>

            <div class="demo-two">
                <div class="field">
                    <label class="label" for="demo-email">Email <span class="help">(optional)</span></label>
                    <input id="demo-email" type="email" class="input" wire:model="email" maxlength="190" autocomplete="off">
                    @error('email')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div class="field">
                    <label class="label" for="demo-phone">Phone <span class="help">(optional)</span></label>
                    <input id="demo-phone" type="tel" class="input" wire:model="phone" maxlength="40" autocomplete="off">
                    @error('phone')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>

            <div class="field">
                <label class="label" for="demo-lead">Lead <span class="help">(optional)</span></label>
                <select id="demo-lead" class="input" wire:model="leadId">
                    <option value="">No lead</option>
                    @foreach ($leads as $lead)
                        <option value="{{ $lead->id }}">{{ $lead->name }}</option>
                    @endforeach
                </select>
                @error('leadId')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            <p class="help">Name, email and phone stay in HQ. The visitor never sees them.</p>

            <div class="form-actions">
                <button type="button" class="btn" wire:click="cancel">Cancel</button>
                <button type="button" class="btn btn-primary" wire:click="create" wire:loading.attr="disabled">Make the link</button>
            </div>
        </div>
    @endif

    @if ($demo)
        @if ($links->isEmpty())
            <div class="empty-state">
                <p>No links to the {{ $demo->title }} yet. Make one for each person who should see it.</p>
            </div>
        @else
            <div class="table-wrap">
                <table class="table demo-table">
                    <thead>
                        <tr>
                            <th scope="col">For</th>
                            <th scope="col">Status</th>
                            <th scope="col">Opens</th>
                            <th scope="col">First opened</th>
                            <th scope="col">Last opened</th>
                            <th scope="col"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($links as $link)
                            @php($status = $link->status())
                            <tr wire:key="link-{{ $link->id }}">
                                <td>
                                    <strong>{{ $link->recipient_name }}</strong>
                                    <small>
                                        {{ implode(' · ', array_filter([$link->recipient_email, $link->recipient_phone, $link->lead?->name])) ?: 'No contact details' }}
                                    </small>
                                    <small>Made by {{ trim(($link->creator?->first_name ?? '') . ' ' . ($link->creator?->last_name ?? '')) ?: 'HQ' }}, {{ $at($link->created_at) }}</small>
                                </td>
                                <td>
                                    <span class="pill {{ $statusTone[$status] }}">{{ $statusLabel[$status] }}</span>
                                    @if ($status === 'stopped' && $link->replacement)
                                        <small>Re-issued {{ $at($link->stopped_at) }}</small>
                                    @elseif ($status === 'stopped')
                                        <small>{{ $at($link->stopped_at) }}</small>
                                    @else
                                        <small>{{ $status === 'active' ? 'until' : 'since' }} {{ \App\Support\Demos\DemoLinks::day($link->expires_at) }}</small>
                                    @endif
                                </td>
                                <td class="num">{{ $link->opens }}</td>
                                <td>{{ $at($link->first_opened_at) }}</td>
                                <td>
                                    {{ $at($link->last_opened_at) }}
                                    @if ($link->last_ip || $link->last_device)
                                        <small>{{ implode(' · ', array_filter([$link->last_ip, $link->last_device])) }}</small>
                                    @endif
                                </td>
                                <td>
                                    <div class="demo-actions">
                                        @if ($status !== 'stopped')
                                            <button type="button" class="btn btn-sm"
                                                    x-data="{ copied: false }"
                                                    x-on:click="navigator.clipboard.writeText(@js($url($link))).then(() => { copied = true; setTimeout(() => copied = false, 2000); })"
                                                    x-text="copied ? 'Copied' : 'Copy link'">Copy link</button>
                                        @endif
                                        @if ($mayChange($link))
                                            @if ($status !== 'stopped')
                                                <button type="button" class="btn btn-sm" wire:click="openExtend('{{ $link->id }}')">Extend</button>
                                                <button type="button" class="btn btn-sm" wire:click="stop('{{ $link->id }}')"
                                                        wire:confirm="Stop the link for {{ $link->recipient_name }}? Opening it afterwards shows “This preview has ended”. You can re-issue a new one later.">Stop</button>
                                            @endif
                                            @if (! $link->replaced_by)
                                                <button type="button" class="btn btn-sm" wire:click="reissue('{{ $link->id }}')"
                                                        wire:confirm="Make a new link for {{ $link->recipient_name }}? The current one stops working straight away.">Re-issue</button>
                                            @endif
                                        @endif
                                        <button type="button" class="btn btn-sm btn-ghost" wire:click="showVisits('{{ $link->id }}')"
                                                aria-expanded="{{ $openLink && $openLink->id === $link->id ? 'true' : 'false' }}">Visits</button>
                                    </div>
                                </td>
                            </tr>

                            @if ($extendingId === $link->id)
                                <tr class="demo-panel" wire:key="extend-{{ $link->id }}">
                                    <td colspan="6">
                                        <div class="demo-extend">
                                            <button type="button" class="btn btn-sm" wire:click="extendBy('{{ $link->id }}', 7)">+7 days</button>
                                            <button type="button" class="btn btn-sm" wire:click="extendBy('{{ $link->id }}', 15)">+15 days</button>
                                            <div class="field">
                                                <label class="label" for="extend-{{ $link->id }}">Or until</label>
                                                <input id="extend-{{ $link->id }}" type="date" class="input" wire:model="extendOn" min="{{ now()->timezone('Africa/Lagos')->toDateString() }}">
                                            </div>
                                            <button type="button" class="btn btn-sm btn-primary" wire:click="extendTo('{{ $link->id }}')">Set the date</button>
                                            <button type="button" class="btn btn-sm btn-ghost" wire:click="closeExtend">Cancel</button>
                                        </div>
                                        @error('extendOn')<p class="field-error">{{ $message }}</p>@enderror
                                        <p class="help">From its current end{{ $status === 'expired' ? ' (it has ended, so from today)' : '' }}. An expired link works again once extended.</p>
                                    </td>
                                </tr>
                            @endif

                            @if ($openLink && $openLink->id === $link->id)
                                <tr class="demo-panel" wire:key="visits-{{ $link->id }}">
                                    <td colspan="6">
                                        @if ($visits->isEmpty())
                                            <p class="help">Not opened yet{{ $link->opens > 0 ? ' in the last ' . $visitDays . ' days' : '' }}.</p>
                                        @else
                                            <table class="demo-visits">
                                                <caption class="sr-only">Visits to the link for {{ $link->recipient_name }}</caption>
                                                <thead>
                                                    <tr><th scope="col">When</th><th scope="col">IP address</th><th scope="col">Device</th><th scope="col">Browser details</th></tr>
                                                </thead>
                                                <tbody>
                                                    @foreach ($visits as $visit)
                                                        <tr wire:key="visit-{{ $visit->id }}">
                                                            <td>{{ $at($visit->created_at) }}</td>
                                                            <td>{{ $visit->ip ?? '—' }}</td>
                                                            <td>{{ $visit->device ?? '—' }}</td>
                                                            <td class="agent">{{ $visit->user_agent ?? '—' }}</td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                            <p class="help">The last {{ $visits->count() }} {{ \Illuminate\Support\Str::plural('opening', $visits->count()) }}, newest first. Kept {{ $visitDays }} days.</p>
                                        @endif
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
