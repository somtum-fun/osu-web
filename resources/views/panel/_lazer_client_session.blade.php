{{-- TomYum: the player's lazer guard session (TomYum GET /_admin/users/{id}/lazer-client), beside stable's pkms one. Staff only. --}}
@php
    $lazerEnded = (bool) ($lazerClient['ended'] ?? false);
    $lazerLapsed = !$lazerEnded && (bool) ($lazerClient['lapsed'] ?? false);
    $lazerLevel = $lazerEnded && ($lazerClient['level'] ?? null) === 'unverified'
        ? 'ended'
        : ($lazerClient['level'] ?? null);
    $lazerBadge = match ($lazerLevel) {
        'verified' => 'tomyum-panel__badge--success',
        'flagged' => 'tomyum-panel__badge--error',
        'unverified' => 'tomyum-panel__badge--warn',
        default => '',
    };
    $lazerDetails = $lazerClient['details'] ?? null;
    $lazerSummary = $lazerClient['summary'] ?? null;
    if (is_string($lazerSummary) && is_string($lazerDetails) && $lazerDetails !== '') {
        $lazerSummary = str_replace(' — ' . $lazerDetails, '', $lazerSummary);
    }
    if (is_string($lazerSummary) && is_string($lazerClient['pkmsDetails'] ?? null) && trim($lazerClient['pkmsDetails']) !== '') {
        $lazerSummary = str_replace(' [' . trim($lazerClient['pkmsDetails']) . ']', '', $lazerSummary);
    }
    $lazerWhen = fn (?string $at) => $at === null ? '—' : timeago(Carbon\Carbon::parse($at));
@endphp
<style>
    /* Build ids, env strings, and times are long: wrap them cleanly inside the card instead of overflowing. */
    .lazer-client { min-width: 0; overflow-wrap: anywhere; }
    .lazer-client code { white-space: normal; overflow-wrap: anywhere; word-break: break-word; max-width: 100%; }
    .lazer-client .tomyum-panel__fact { min-width: 0; }
    .lazer-client .tomyum-panel__fact--full { grid-column: 1 / -1; }
    .lazer-client .tomyum-panel__fact-value { white-space: normal; overflow: visible; text-overflow: clip; overflow-wrap: anywhere; }
    .lazer-client__summary { overflow-wrap: anywhere; word-break: break-word; max-width: 100%; }
</style>
<div class="tomyum-panel__card lazer-client" id="lazer-client">
    <h2>
        <i class="fas fa-shield-alt"></i>Lazer client guard
        @if ($lazerClient !== null)
            <span class="tomyum-panel__badge {{ $lazerBadge }}">{{ strtoupper((string) ($lazerLevel ?? 'unknown')) }}</span>
            @if ($lazerEnded && $lazerLevel !== 'ended')
                <span class="tomyum-panel__badge">ENDED</span>
            @elseif ($lazerLapsed)
                <span class="tomyum-panel__badge">LAPSED</span>
            @endif
        @endif
    </h2>
    <p class="tomyum-panel__hint">
        The guard's session for the player's lazer client (TumThai), and the pkms build it carries where there is one.
        Ended: game closed cleanly. Lapsed: it stopped reporting.
    </p>
    @if ($lazerClientMissing ?? false)
        <p class="tomyum-panel__empty">The game server doesn't report lazer sessions yet (needs TomYum 6a96732 or later).</p>
    @elseif ($lazerClient === null)
        <p class="tomyum-panel__empty">No lazer guard session since the server started (stable only, or hasn't played lazer yet).</p>
    @else
        @if (present($lazerSummary))
            <p class="lazer-client__summary"><code>{{ $lazerSummary }}</code></p>
        @endif
        <div class="tomyum-panel__facts">
            <div class="tomyum-panel__fact">
                <span class="tomyum-panel__kicker">Platform</span>
                <span class="tomyum-panel__fact-value">{{ $lazerClient['platform'] ?? '—' }}@if (present($lazerClient['module'] ?? null)) <span class="tomyum-panel__muted">({{ $lazerClient['module'] }})</span>@endif</span>
            </div>
            <div class="tomyum-panel__fact">
                <span class="tomyum-panel__kicker">Build</span>
                <span class="tomyum-panel__fact-value"><code>{{ $lazerClient['buildId'] ?? '—' }}</code></span>
            </div>
            <div class="tomyum-panel__fact">
                <span class="tomyum-panel__kicker">Findings</span>
                <span class="tomyum-panel__fact-value">
                    @php
                        $rawLazerFindings = (int) ($lazerClient['findings'] ?? 0);
                        $hasMobileEnvBit = ($rawLazerFindings & 0x08000000) !== 0;
                        $nonMobileEnvFindings = $rawLazerFindings & ~0x08000000;
                        $otherFindingsLabel = (string) ($lazerClient['findingsLabel'] ?? $rawLazerFindings);
                        if ($hasMobileEnvBit && $nonMobileEnvFindings !== 0) {
                            $parts = array_values(array_filter(
                                array_map('trim', explode(',', $otherFindingsLabel)),
                                fn (string $p) => $p !== '' && strcasecmp($p, 'mobile env') !== 0
                            ));
                            $otherFindingsLabel = $parts !== [] ? implode(', ', $parts) : sprintf('0x%X', $nonMobileEnvFindings);
                        }
                    @endphp
                    @if ($rawLazerFindings === 0)
                        <span class="tomyum-panel__badge tomyum-panel__badge--success">clean</span>
                    @elseif ($nonMobileEnvFindings === 0)
                        <span class="tomyum-panel__badge tomyum-panel__badge--success">clean</span>
                        <span class="tomyum-panel__badge" title="Log-only mobile environment indicator; session stays verified">mobile env</span>
                    @else
                        <span class="tomyum-panel__badge tomyum-panel__badge--error">{{ $otherFindingsLabel }}</span>
                        @if ($hasMobileEnvBit)
                            <span class="tomyum-panel__badge" title="Log-only mobile environment indicator">mobile env</span>
                        @endif
                    @endif
                </span>
            </div>
            <div class="tomyum-panel__fact">
                <span class="tomyum-panel__kicker">pkms build</span>
                <span class="tomyum-panel__fact-value">
                    @if (present($lazerClient['pkmsBuildId'] ?? null))
                        <code>{{ $lazerClient['pkmsBuildId'] }}</code>
                    @else
                        <span class="tomyum-panel__muted">none</span>
                    @endif
                </span>
            </div>
            @if (present($lazerClient['pkmsBuildId'] ?? null))
                <div class="tomyum-panel__fact">
                    <span class="tomyum-panel__kicker">pkms findings</span>
                    <span class="tomyum-panel__fact-value">
                        @if (($lazerClient['pkmsFindings'] ?? 0) === 0)
                            <span class="tomyum-panel__badge tomyum-panel__badge--success">clean</span>
                        @else
                            <span class="tomyum-panel__badge tomyum-panel__badge--error">{{ $lazerClient['pkmsFindingsLabel'] ?? $lazerClient['pkmsFindings'] }}</span>
                        @endif
                    </span>
                </div>
            @endif
            <div class="tomyum-panel__fact">
                <span class="tomyum-panel__kicker">Started</span>
                <span class="tomyum-panel__fact-value">{!! $lazerWhen($lazerClient['startedAt'] ?? null) !!}</span>
            </div>
            <div class="tomyum-panel__fact">
                <span class="tomyum-panel__kicker">Last report</span>
                <span class="tomyum-panel__fact-value">{!! $lazerWhen($lazerClient['lastReportAt'] ?? null) !!}@if (isset($lazerClient['pkmsAt'])) <span class="tomyum-panel__muted">· pkms {!! $lazerWhen($lazerClient['pkmsAt']) !!}</span>@endif</span>
            </div>
            @if (present($lazerClient['pkmsDetails'] ?? null))
                <div class="tomyum-panel__fact tomyum-panel__fact--full">
                    <span class="tomyum-panel__kicker">pkms details</span>
                    <span class="tomyum-panel__fact-value"><code>{{ $lazerClient['pkmsDetails'] }}</code></span>
                </div>
            @endif
            @if (present($lazerClient['sys'] ?? null))
                <div class="tomyum-panel__fact tomyum-panel__fact--full">
                    <span class="tomyum-panel__kicker">Kernel / Mobile Telemetry</span>
                    <span class="tomyum-panel__fact-value"><code>{{ $lazerClient['sys'] }}</code></span>
                </div>
            @endif
            <div class="tomyum-panel__fact{{ present($lazerDetails) ? ' tomyum-panel__fact--full' : '' }}">
                <span class="tomyum-panel__kicker">Other details</span>
                <span class="tomyum-panel__fact-value">
                    @if (present($lazerDetails))
                        <code>{{ $lazerDetails }}</code>
                    @else
                        <span class="tomyum-panel__muted">—</span>
                    @endif
                </span>
            </div>
        </div>
    @endif
</div>
