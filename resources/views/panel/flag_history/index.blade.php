{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: what the client checks reported, as history only (Panel\FlagHistoryController@index). --}}
@php
    use App\Libraries\TomYumFlagHistory as History;

    $query = fn (array $change) => route('panel.gmt.flag-history', array_filter(array_merge([
        'player' => $name, 'bits' => $filters['bits'], 'client' => $filters['client'], 'source' => $filters['source'],
        'since' => $filters['since'], 'until' => $filters['until'],
    ], $change), fn ($v) => $v !== null && $v !== ''));
@endphp
@extends('master', ['titlePrepend' => 'Flag history'])

@section('content')
    @include('panel._header', ['crumbs' => array_values(array_filter([
        ['url' => route('panel.gmt.index'), 'title' => 'GMT panel'],
        ['url' => route('panel.gmt.flag-history'), 'title' => 'Flag history'],
        $player !== null ? ['title' => $player->username] : null,
    ]))])
    @include('panel.circleguard._style')
    <style>
        @media (max-width: 899px) {
            .flag-history form.tomyum-panel__row { align-items: stretch !important; }
            .flag-history form.tomyum-panel__row > button, .flag-history form.tomyum-panel__row > a { align-self: flex-start; }
        }
    </style>
    <div class="osu-page osu-page--admin tomyum-panel cg-evidence flag-history">
        <div class="tomyum-panel__card">
            <h2><i class="fas fa-history"></i>Flag history</h2>
            <p class="tomyum-panel__hint">
                What the client checks reported for each play session: one line per session and set of findings (a repeat only
                moves "until"). <strong>This is history only.</strong> Nothing here is acted on or counted against anyone: a
                finding can be harmless (an overlay, a driver, a tool the player runs). Kept for 90 days.
            </p>
            <form method="GET" action="{{ route('panel.gmt.flag-history') }}" class="tomyum-panel__row" style="gap: 10px; align-items: end; flex-wrap: wrap">
                <label class="input-container tomyum-panel__field" style="flex: 0 1 200px">
                    <span class="input-container__label">Player (name or id)</span>
                    <input class="input-text" type="text" name="player" value="{{ $name }}">
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 0 1 110px">
                    <span class="input-container__label">Bits</span>
                    <input class="input-text" type="text" name="bits" value="{{ $filters['bits'] }}" placeholder="0x10">
                </label>
                <label class="input-container input-container--select tomyum-panel__field" style="flex: 0 1 160px">
                    <span class="input-container__label">Client</span>
                    <select class="input-text" name="client">
                        <option value="">any</option>
                        @foreach (History::CLIENTS as $key => $label)
                            <option value="{{ $key }}" @if ($key === $filters['client']) selected @endif>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="input-container input-container--select tomyum-panel__field" style="flex: 0 1 160px">
                    <span class="input-container__label">Source</span>
                    <select class="input-text" name="source">
                        <option value="">any</option>
                        @foreach (History::SOURCES as $key => $label)
                            <option value="{{ $key }}" @if ($key === $filters['source']) selected @endif>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 0 1 150px">
                    <span class="input-container__label">From</span>
                    <input class="input-text" type="date" name="since" value="{{ $filters['since'] }}">
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 0 1 150px">
                    <span class="input-container__label">To</span>
                    <input class="input-text" type="date" name="until" value="{{ $filters['until'] }}">
                </label>
                <button class="btn-osu-big btn-osu-big--rounded-thin" type="submit"><i class="fas fa-filter"></i>Filter</button>
                <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ route('panel.gmt.flag-history') }}">Clear</a>
            </form>
        </div>

        <div class="tomyum-panel__card">
            @if (!$available)
                <p class="tomyum-panel__hint">The game server doesn't keep a flag history yet (needs TomYum 3239243 or later).</p>
            @elseif ($error !== null)
                <p class="tomyum-panel__hint">{{ $error }}</p>
            @elseif (count($entries) === 0)
                <p class="tomyum-panel__hint">Nothing recorded for these filters.</p>
            @else
                @include('panel.flag_history._table', ['entries' => $entries, 'showPlayer' => $player === null])
                @if ($next !== null)
                    <p style="margin-top: 12px"><a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ $query(['before' => $next]) }}">Older</a></p>
                @endif
            @endif
        </div>
    </div>
@endsection
