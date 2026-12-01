{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: impossible submissions kept as evidence (Panel\HeldScoresController@evidence). Never approved: only dismissed. --}}
@php
    use App\Libraries\TomYumScoreEvidence as Evidence;

    $here = request()->getRequestUri();
    $query = fn (array $change) => route('panel.gmt.held.evidence', array_filter(array_merge([
        'status' => $status, 'player' => $name, 'code' => $code,
    ], $change), fn ($v) => $v !== null && $v !== ''));
    $open = $status === 'open';
@endphp
@extends('master', ['titlePrepend' => 'Impossible scores'])

@section('content')
    @include('panel._header', ['crumbs' => array_values(array_filter([
        ['url' => route('panel.gmt.index'), 'title' => 'GMT panel'],
        ['url' => route('panel.gmt.held.index'), 'title' => 'Held scores'],
        ['url' => route('panel.gmt.held.evidence'), 'title' => 'Impossible'],
        $player !== null ? ['title' => $player->username] : null,
    ]))])
    @include('panel.circleguard._style')
    <style>
        .held__tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 12px; }
        .held td { vertical-align: top; }
        .held__name, .held__nowrap { white-space: nowrap; }
        .evidence__broke { color: hsl(var(--hsl-red-2, 0 70% 70%)); font-weight: 600; }
        .evidence__payload { max-height: 260px; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; font-size: 11px; margin: 6px 0 0; padding: 8px; border-radius: 6px; background: hsl(var(--hsl-b6)); }
        @media (max-width: 899px) {
            .held__name { white-space: normal; overflow-wrap: anywhere; }
            .held form.tomyum-panel__row { align-items: stretch !important; }
            .held form.tomyum-panel__row > button, .held form.tomyum-panel__row > a { align-self: flex-start; }
        }
    </style>
    <div class="osu-page osu-page--admin tomyum-panel cg-evidence held">
        <div class="tomyum-panel__card">
            <h2><i class="fas fa-ban"></i>Impossible scores (evidence)</h2>
            <p class="tomyum-panel__hint">
                Submissions refused because they can't have happened: hit counts, scores, combos or settings no game sends.
                The player only got the usual refusal; what they sent is kept here for 14 days (at most 20 open and 10 a day
                per player, repeats once). These are never approved: dismiss one when it's dealt with, or act on the player
                from their page.
            </p>
            <div class="held__tabs">
                <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ route('panel.gmt.held.index') }}">
                    Waiting <span class="tomyum-panel__badge">{{ $heldWaiting }}</span>
                </a>
                <a class="btn-osu-big btn-osu-big--rounded-thin {{ $open ? '' : 'btn-osu-big--panel-secondary' }}" href="{{ $query(['status' => 'open', 'before' => null]) }}">
                    Impossible <span class="tomyum-panel__badge">{{ $counts['open'] }}</span>
                </a>
                <a class="btn-osu-big btn-osu-big--rounded-thin {{ $open ? 'btn-osu-big--panel-secondary' : '' }}" href="{{ $query(['status' => 'dismissed', 'before' => null]) }}">
                    Dismissed <span class="tomyum-panel__badge">{{ $counts['dismissed'] }}</span>
                </a>
            </div>
            <form method="GET" action="{{ route('panel.gmt.held.evidence') }}" class="tomyum-panel__row" style="gap: 10px; align-items: end; flex-wrap: wrap">
                <input type="hidden" name="status" value="{{ $status }}">
                <label class="input-container tomyum-panel__field" style="flex: 0 1 260px">
                    <span class="input-container__label">Player (name or id)</span>
                    <input class="input-text" type="text" name="player" value="{{ $name }}">
                </label>
                <label class="input-container input-container--select tomyum-panel__field" style="flex: 0 1 300px">
                    <span class="input-container__label">What broke</span>
                    <select class="input-text" name="code">
                        <option value="">anything</option>
                        @foreach (Evidence::CODES as $key => $label)
                            <option value="{{ $key }}" @if ($key === $code) selected @endif>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="btn-osu-big btn-osu-big--rounded-thin" type="submit"><i class="fas fa-filter"></i>Filter</button>
                @if ($name !== null || $code !== null)
                    <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ route('panel.gmt.held.evidence', ['status' => $status]) }}">Clear</a>
                @endif
            </form>
        </div>

        @if (!$ready)
            <div class="tomyum-panel__card"><p class="tomyum-panel__hint">The evidence table isn't there yet (osu-web migration 2026_12_01_000003).</p></div>
        @elseif ($problem !== null)
            <div class="tomyum-panel__card"><p class="tomyum-panel__hint">{{ $problem }}</p></div>
        @elseif (count($rows) === 0)
            <div class="tomyum-panel__card"><p class="tomyum-panel__hint">{{ $open ? 'No impossible submissions kept.' : 'Nothing dismissed.' }}</p></div>
        @else
            <div class="tomyum-panel__card">
                <table class="tomyum-panel__table">
                    <thead>
                        <tr>
                            <th style="width: 95px">when</th>
                            <th style="min-width: 130px">player</th>
                            <th style="min-width: 200px">play</th>
                            <th style="min-width: 220px">what broke</th>
                            <th style="width: 110px">{{ $open ? 'act' : 'dismissed' }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td>
                                    {!! timeago(Carbon\Carbon::parse($row->created_at, 'UTC')) !!}
                                    @if ($open && $row->expires_at !== null)
                                        <div class="tomyum-panel__hint">deleted {!! timeago(Carbon\Carbon::parse($row->expires_at, 'UTC')) !!}</div>
                                    @endif
                                </td>
                                <td>
                                    @if ($row->username !== null)
                                        <a class="held__name" href="{{ route('panel.gmt.users.show', ['user' => $row->user_id]) }}">{{ $row->username }}</a>
                                    @else
                                        <span class="tomyum-panel__muted">#{{ $row->user_id }}</span>
                                    @endif
                                    <div class="tomyum-panel__hint">
                                        <a class="held__nowrap" href="{{ $query(['player' => (string) $row->user_id, 'before' => null]) }}">only theirs</a>
                                        · <a class="held__nowrap" href="{{ route('panel.gmt.circleguard.index', ['player' => $row->user_id]) }}">checks</a>
                                        @if ((int) $row->user_warnings > 0) · <span class="tomyum-panel__pill tomyum-panel__pill--bad">restricted</span>@endif
                                    </div>
                                    @if ($row->ip !== null)
                                        <div class="tomyum-panel__hint">{{ $row->ip }}</div>
                                    @endif
                                </td>
                                <td>
                                    {{ $row->map }}
                                    <div class="tomyum-panel__hint">
                                        {{ $row->client }} · {{ $row->mods !== '' ? '+'.$row->mods : 'NM' }}
                                        @if ($row->client_info !== null) · {{ $row->client_info }} @endif
                                    </div>
                                    <div class="tomyum-panel__row" style="gap: 6px; flex-wrap: wrap; margin-top: 6px">
                                        @if ($row->has_replay)
                                            <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ route('panel.gmt.held.evidence.replay', ['evidence' => $row->id]) }}"><i class="fas fa-download"></i>Replay</a>
                                        @endif
                                    </div>
                                </td>
                                <td style="max-width: 420px">
                                    <span class="tomyum-panel__pill tomyum-panel__pill--bad" title="{{ $row->code }}">{{ $row->code_label }}</span>
                                    @forelse ($row->details as $broke)
                                        <div class="evidence__broke">{{ $broke['text'] ?? (($broke['field'] ?? '?').' '.json_encode($broke['value'] ?? null)) }}</div>
                                    @empty
                                        <div>{{ $row->reason }}</div>
                                    @endforelse
                                    <details>
                                        <summary class="tomyum-panel__hint">what was sent ({{ number_format(strlen($row->payload)) }} bytes)</summary>
                                        <pre class="evidence__payload">{{ $row->payload }}</pre>
                                    </details>
                                </td>
                                <td>
                                    @if ($open)
                                        <div class="held__decide" style="display: flex; flex-direction: column; gap: 6px">
                                            <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ route('panel.gmt.users.show', ['user' => $row->user_id]) }}" title="Restrict or ban from the player's page"><i class="fas fa-user-slash"></i>Player</a>
                                            <form method="POST" action="{{ route('panel.gmt.held.evidence.dismiss', ['evidence' => $row->id]) }}">
                                                @csrf
                                                <input type="hidden" name="back" value="{{ $here }}">
                                                <input type="hidden" name="reason">
                                                <button class="btn-osu-big btn-osu-big--rounded-small" type="submit" style="width: 100%"
                                                    data-panel-ask="Dismiss this record? It stays listed under Dismissed until it expires." data-panel-field="reason" data-panel-confirm="Dismiss"
                                                ><i class="fas fa-check"></i>Dismiss</button>
                                            </form>
                                        </div>
                                    @else
                                        {{ $row->decided_by_name ?? ($row->decided_by === null ? '?' : "#{$row->decided_by}") }}
                                        @if ($row->decided_at !== null)
                                            <div class="tomyum-panel__hint">{!! timeago(Carbon\Carbon::parse($row->decided_at, 'UTC')) !!}</div>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($next !== null)
                    <p style="margin-top: 12px"><a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ $query(['before' => $next]) }}">Next page</a></p>
                @endif
            </div>
        @endif
    </div>
@endsection
