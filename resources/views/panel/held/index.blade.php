{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: plays kept back for review (Panel\HeldScoresController@index). --}}
@php
    $tabs = ['held' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected', 'expired' => 'Expired'];
    $here = request()->getRequestUri();
    $query = fn (array $change) => route('panel.gmt.held.index', array_filter(array_merge([
        'status' => $status, 'player' => $name, 'reason' => $reason,
    ], $change), fn ($v) => $v !== null && $v !== ''));
    $waiting = $status === 'held';
@endphp
@extends('master', ['titlePrepend' => 'Held scores'])

@section('content')
    @include('panel._header', ['crumbs' => array_values(array_filter([
        ['url' => route('panel.gmt.index'), 'title' => 'GMT panel'],
        ['url' => route('panel.gmt.held.index'), 'title' => 'Held scores'],
        $player !== null ? ['title' => $player->username] : null,
    ]))])
    @include('panel.circleguard._style')
    <style>
        .held__tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 12px; }
        .held__reason { display: inline-block; margin: 0 4px 4px 0; }
        .held__decide { display: flex; flex-direction: column; gap: 6px; min-width: 100px; }
        .held__bulk { position: sticky; bottom: 0; z-index: 1; background: hsl(var(--hsl-b4)); }
        .held td { vertical-align: top; }
        .held__name, .held__nowrap { white-space: nowrap; }
        @media (max-width: 899px) {
            .held__name { white-space: normal; overflow-wrap: anywhere; }
            /* Phones: the bulk bar sits after the list (pinned, it covered half the screen); forms are one column. */
            .held__bulk { position: static; }
            .held form.tomyum-panel__row { align-items: stretch !important; }
            .held form.tomyum-panel__row > button, .held form.tomyum-panel__row > a { align-self: flex-start; }
        }
    </style>
    <div class="osu-page osu-page--admin tomyum-panel cg-evidence held">
        <div class="tomyum-panel__card">
            <h2><i class="fas fa-hourglass-half"></i>Held scores</h2>
            <p class="tomyum-panel__hint">
                Held plays stay off leaderboards and earn no pp during review. Approval clears the hold.
                An unranked play stays unranked. Only eligible plays earn pp under their mode’s rules.
                Rejecting a play removes it and its replay. Unresolved holds expire after 14 days.
                Staff decisions are logged.
            </p>
            <div class="held__tabs">
                @foreach ($tabs as $key => $label)
                    <a class="btn-osu-big btn-osu-big--rounded-thin {{ $key === $status ? '' : 'btn-osu-big--panel-secondary' }}" href="{{ $query(['status' => $key]) }}">
                        {{ $label }} <span class="tomyum-panel__badge">{{ $counts[$key] ?? 0 }}</span>
                    </a>
                @endforeach
                {{-- Refused as impossible, kept as evidence (its own page). --}}
                <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ route('panel.gmt.held.evidence') }}">
                    Impossible <span class="tomyum-panel__badge">{{ App\Libraries\TomYumScoreEvidence::counts()['open'] }}</span>
                </a>
            </div>
            <form method="GET" action="{{ route('panel.gmt.held.index') }}" class="tomyum-panel__row" style="gap: 10px; align-items: end; flex-wrap: wrap">
                <input type="hidden" name="status" value="{{ $status }}">
                <label class="input-container tomyum-panel__field" style="flex: 0 1 260px">
                    <span class="input-container__label">Player (name or id)</span>
                    <input class="input-text" type="text" name="player" value="{{ $name }}">
                </label>
                <label class="input-container input-container--select tomyum-panel__field" style="flex: 0 1 300px">
                    <span class="input-container__label">Why held</span>
                    <select class="input-text" name="reason">
                        <option value="">any reason</option>
                        @foreach ($reasons as $code => $text)
                            <option value="{{ $code }}" @if ($code === $reason) selected @endif>{{ $text }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="btn-osu-big btn-osu-big--rounded-thin" type="submit"><i class="fas fa-filter"></i>Filter</button>
                @if ($name !== null || $reason !== null)
                    <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ route('panel.gmt.held.index', ['status' => $status]) }}">Clear</a>
                @endif
                @if ($player !== null)
                    <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ route('panel.gmt.users.show', ['user' => $player->getKey()]) }}"><i class="fas fa-user"></i>{{ $player->username }} (GMT)</a>
                @endif
            </form>
        </div>

        @if (!$ready)
            <div class="tomyum-panel__card"><p class="tomyum-panel__hint">The held scores table isn't there yet (osu-web migration 2026_12_01_000001).</p></div>
        @elseif ($problem !== null)
            <div class="tomyum-panel__card"><p class="tomyum-panel__hint">{{ $problem }}</p></div>
        @elseif (count($rows) === 0 && count($serverRows) === 0)
            <div class="tomyum-panel__card"><p class="tomyum-panel__hint">{{ $waiting ? 'Nothing waiting for review.' : 'Nothing here.' }}</p></div>
        @else
            @if (count($rows) > 0)
            <div class="tomyum-panel__card">
                <table class="tomyum-panel__table">
                    <thead>
                        <tr>
                            @if ($waiting)
                                <th style="width: 28px"><input type="checkbox" class="js-held-all" title="Tick every play on this page"></th>
                            @endif
                            <th style="width: 95px">held</th>
                            <th style="min-width: 130px">player</th>
                            <th style="min-width: 220px">play</th>
                            <th>why</th>
                            <th style="width: 110px">{{ $waiting ? 'decide' : 'decided' }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                @if ($waiting)
                                    <td><input type="checkbox" name="ids[]" value="{{ $row->score_id }}" form="held-bulk" class="js-held-one"></td>
                                @endif
                                <td>
                                    {!! timeago(Carbon\Carbon::parse($row->held_at, 'UTC')) !!}
                                    @if ($waiting && $row->expires_at !== null)
                                        <div class="tomyum-panel__hint">Review deadline {{ Carbon\Carbon::parse($row->expires_at, 'UTC')->format('Y-m-d H:i') }} UTC</div>
                                        @if (($expiryWarning = App\Libraries\TomYumReplayReview::expiryWarning($row->expires_at)) !== null)
                                            <span class="tomyum-panel__badge tomyum-panel__badge--warn">{{ $expiryWarning }}</span>
                                        @endif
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
                                        @if ((int) $row->user_warnings > 0) · <span class="tomyum-panel__pill tomyum-panel__pill--bad">restricted</span>@endif
                                    </div>
                                </td>
                                <td style="min-width: 220px; max-width: 320px">
                                    @if ($row->score_missing)
                                        <span class="tomyum-panel__muted">{{ $row->map }} (the play is gone)</span>
                                    @else
                                        <a href="{{ route('scores.show', ['score' => $row->score_id]) }}">{{ $row->map }}</a>
                                        <div class="tomyum-panel__hint">
                                            {{ $row->ruleset }} · {{ $row->mods !== '' ? '+'.$row->mods : 'NM' }}
                                            · {{ number_format((float) $row->accuracy * 100, 2) }}%
                                            · {{ number_format((int) ($row->legacy_total_score ?: $row->total_score)) }}
                                            · {{ number_format((int) $row->max_combo) }}x
                                            @if ($row->stars !== null) · {{ number_format((float) $row->stars, 2) }}★ @endif
                                        </div>
                                        <div>
                                            @if ($row->would_be_pp !== null)
                                                <strong>{{ number_format((float) $row->would_be_pp, 0) }}pp</strong> <span class="tomyum-panel__hint">estimate if eligible</span>
                                            @else
                                                <span class="tomyum-panel__hint">no pp estimate</span>
                                            @endif
                                        </div>
                                    @endif
                                    <div class="tomyum-panel__row" style="gap: 6px; flex-wrap: wrap; margin-top: 6px">
                                        @if (!$row->score_missing && $row->has_replay)
                                            <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ route('scores.download', ['score' => $row->score_id]) }}" title="Download the replay"><i class="fas fa-download"></i>Replay</a>
                                        @endif
                                        @if ($row->circleguard_check_id !== null)
                                            <a class="btn-osu-big btn-osu-big--rounded-small" href="{{ route('panel.gmt.circleguard.show', ['check' => $row->circleguard_check_id]) }}" title="circleguard's evidence"><i class="fas fa-shield-alt"></i>Evidence</a>
                                        @else
                                            <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ route('panel.gmt.circleguard.index', ['player' => $row->user_id]) }}" title="circleguard's checks on this player"><i class="fas fa-shield-alt"></i>Checks</a>
                                        @endif
                                    </div>
                                </td>
                                <td style="min-width: 140px; max-width: 220px">
                                    @foreach ($row->reasons as $why)
                                        <span class="held__reason tomyum-panel__pill tomyum-panel__pill--warn" title="{{ $why['code'] }}">{{ $why['text'] }}</span>
                                    @endforeach
                                </td>
                                <td>
                                    @if ($waiting)
                                        <div class="held__decide">
                                            <form method="POST" action="{{ route('panel.gmt.held.decide', ['score' => $row->score_id]) }}">
                                                @csrf
                                                <input type="hidden" name="action" value="approve">
                                                <input type="hidden" name="back" value="{{ $here }}">
                                                <button class="btn-osu-big btn-osu-big--rounded-small" type="submit" style="width: 100%"><i class="fas fa-check"></i>Approve</button>
                                            </form>
                                            <form method="POST" action="{{ route('panel.gmt.held.decide', ['score' => $row->score_id]) }}">
                                                @csrf
                                                <input type="hidden" name="action" value="reject">
                                                <input type="hidden" name="back" value="{{ $here }}">
                                                <input type="hidden" name="reason">
                                                <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--danger" type="submit" style="width: 100%"
                                                    data-panel-ask="Reject this play? It's removed for good, with its replay." data-panel-field="reason" data-panel-required data-panel-confirm="Reject" data-panel-danger
                                                ><i class="fas fa-times"></i>Reject</button>
                                            </form>
                                        </div>
                                    @else
                                        {{ $row->decided_by_name ?? ($row->decided_by === null ? 'automatically' : "#{$row->decided_by}") }}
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

            @if (count($serverRows) > 0)
                {{-- Stable Relax/Autopilot plays: held on the game server only (they aren't copied to the website). --}}
                <div class="tomyum-panel__card">
                    <h2><i class="fas fa-server"></i>Relax / Autopilot plays <span class="tomyum-panel__badge">{{ count($serverRows) }}</span></h2>
                    <p class="tomyum-panel__hint">Stable Relax and Autopilot plays live on the game server only, so they're listed from there.</p>
                    <table class="tomyum-panel__table">
                        <thead>
                            <tr>
                                <th style="width: 28px"></th>
                                <th style="width: 95px">held</th>
                                <th style="min-width: 130px">player</th>
                                <th style="min-width: 220px">play</th>
                                <th>why</th>
                                <th style="width: 110px">decide</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($serverRows as $row)
                                <tr>
                                    <td><input type="checkbox" name="tomyum_ids[]" value="{{ $row->tomyum_score_id }}" form="held-bulk" class="js-held-one"></td>
                                    <td>@if ($row->held_at !== null){!! timeago(Carbon\Carbon::parse($row->held_at, 'UTC')) !!}@endif</td>
                                    <td>
                                        @if ($row->username !== null)
                                            <a class="held__name" href="{{ route('panel.gmt.users.show', ['user' => $row->user_id]) }}">{{ $row->username }}</a>
                                        @else
                                            <span class="tomyum-panel__muted">#{{ $row->user_id }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        {{ $row->map }}
                                        <div class="tomyum-panel__hint">
                                            {{ $row->mode }} · {{ $row->mods !== '' ? '+'.$row->mods : 'NM' }}
                                            @if ($row->accuracy !== null) · {{ number_format((float) $row->accuracy * ((float) $row->accuracy <= 1 ? 100 : 1), 2) }}% @endif
                                            @if ($row->score !== null) · {{ number_format((int) $row->score) }} @endif
                                            · game server #{{ $row->tomyum_score_id }}
                                        </div>
                                        <div>
                                            @if ($row->would_be_pp !== null)
                                                <strong>{{ number_format((float) $row->would_be_pp, 0) }}pp</strong> <span class="tomyum-panel__hint">estimate if eligible</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td>
                                        @foreach ($row->reasons as $why)
                                            <span class="held__reason tomyum-panel__pill tomyum-panel__pill--warn" title="{{ $why['code'] }}">{{ $why['text'] }}</span>
                                        @endforeach
                                    </td>
                                    <td>
                                        <div class="held__decide">
                                            <form method="POST" action="{{ route('panel.gmt.held.decide-server', ['score' => $row->tomyum_score_id]) }}">
                                                @csrf
                                                <input type="hidden" name="action" value="approve">
                                                <input type="hidden" name="back" value="{{ $here }}">
                                                <button class="btn-osu-big btn-osu-big--rounded-small" type="submit" style="width: 100%"><i class="fas fa-check"></i>Approve</button>
                                            </form>
                                            <form method="POST" action="{{ route('panel.gmt.held.decide-server', ['score' => $row->tomyum_score_id]) }}">
                                                @csrf
                                                <input type="hidden" name="action" value="reject">
                                                <input type="hidden" name="back" value="{{ $here }}">
                                                <input type="hidden" name="reason">
                                                <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--danger" type="submit" style="width: 100%"
                                                    data-panel-ask="Reject this play? It's removed for good, with its replay." data-panel-field="reason" data-panel-required data-panel-confirm="Reject" data-panel-danger
                                                ><i class="fas fa-times"></i>Reject</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($waiting)
                <form id="held-bulk" method="POST" action="{{ route('panel.gmt.held.bulk') }}" class="tomyum-panel__card held__bulk">
                    @csrf
                    <input type="hidden" name="back" value="{{ $here }}">
                    <div class="tomyum-panel__row" style="gap: 10px; align-items: end; flex-wrap: wrap">
                        <span><strong class="js-held-count">0</strong> ticked</span>
                        <button class="btn-osu-big btn-osu-big--rounded-thin" type="submit" name="action" value="approve"><i class="fas fa-check"></i>Approve ticked</button>
                        <label class="input-container tomyum-panel__field" style="flex: 1 1 240px">
                            <span class="input-container__label">Reason (needed to reject)</span>
                            <input class="input-text" type="text" name="reason" maxlength="255">
                        </label>
                        <button class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--danger" type="submit" name="action" value="reject"><i class="fas fa-times"></i>Reject ticked</button>
                    </div>
                </form>
                <script>
                    (() => {
                        const all = document.querySelector('.js-held-all');
                        const boxes = () => [...document.querySelectorAll('.js-held-one')];
                        const count = () => { document.querySelector('.js-held-count').textContent = boxes().filter((b) => b.checked).length; };
                        all?.addEventListener('change', () => { boxes().forEach((b) => { b.checked = all.checked; }); count(); });
                        boxes().forEach((b) => b.addEventListener('change', count));
                        document.getElementById('held-bulk')?.addEventListener('submit', (e) => {
                            const n = boxes().filter((b) => b.checked).length;
                            const action = e.submitter?.value;
                            if (n === 0 || !confirm(`${action === 'reject' ? 'Reject (remove)' : 'Approve'} ${n} play(s)?`)) e.preventDefault();
                        });
                    })();
                </script>
            @endif
        @endif
    </div>
@endsection
