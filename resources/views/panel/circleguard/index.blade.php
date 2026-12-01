{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: every circleguard check on a player's plays (Panel\CircleguardController@index). --}}
@php
    use App\Libraries\TomYumCircleguardChecks as Checks;

    $rulesets = [0 => 'osu!', 1 => 'taiko', 2 => 'catch', 3 => 'mania'];
@endphp
@extends('master', ['titlePrepend' => 'circleguard'])

@section('content')
    @include('panel._header', ['crumbs' => array_values(array_filter([
        ['url' => route('panel.gmt.index'), 'title' => 'GMT panel'],
        ['url' => route('panel.gmt.circleguard.index'), 'title' => 'circleguard'],
        $player !== null ? ['title' => $player->username] : null,
    ]))])
    @include('panel.circleguard._style')
    <div class="osu-page osu-page--admin tomyum-panel cg-evidence">
        <div class="tomyum-panel__card">
            <h2><i class="fas fa-shield-alt"></i>A player's circleguard checks</h2>
            <p class="tomyum-panel__hint">
                Every play circleguard looked at (both passes, and Discord's /scan), newest first: the play, the risk, what fired and
                what the check did. Flagged plays keep their evidence (the cursor path with the flagged moments, the measured values,
                a copied replay's original): open one to see it and act on it. Kept by the game server when the check ran; clean checks
                are dropped after a month, the evidence after half a year or when it outgrows its space.
            </p>
            <form method="GET" action="{{ route('panel.gmt.circleguard.index') }}" class="tomyum-panel__row cg-lookup" style="gap: 10px; align-items: end">
                <label style="flex: 0 1 280px; display: grid; gap: 4px">
                    player (name or id)
                    <input class="input-text" type="text" name="player" value="{{ $name }}" required>
                </label>
                <label class="tomyum-panel__row" style="gap: 6px; align-items: center">
                    <input type="checkbox" name="flagged" value="1" @if ($flagged) checked @endif> flagged only
                </label>
                <button class="btn-osu-big btn-osu-big--rounded-thin" type="submit"><i class="fas fa-search"></i>Look up</button>
                @if ($player !== null)
                    <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ route('panel.gmt.users.show', ['user' => $player->getKey()]) }}"><i class="fas fa-user"></i>{{ $player->username }} (GMT)</a>
                @endif
            </form>
        </div>

        @if (!$ready)
            <div class="tomyum-panel__card"><p class="tomyum-panel__hint">The checks table isn't there yet (osu-web migration 2026_11_30_000002).</p></div>
        @elseif ($problem !== null)
            <div class="tomyum-panel__card"><p class="tomyum-panel__hint">{{ $problem }}</p></div>
        @elseif ($player !== null)
            <div class="tomyum-panel__card">
                <h2>
                    {{ $player->username }} <span class="tomyum-panel__muted">#{{ $player->getKey() }}</span>
                    <span class="tomyum-panel__badge">{{ $counts['all'] }} CHECKS</span>
                    @if ($counts['flagged'] > 0)
                        <span class="tomyum-panel__badge tomyum-panel__badge--error">{{ $counts['flagged'] }} FLAGGED</span>
                    @endif
                    @if ($player->isRestricted())
                        <span class="tomyum-panel__badge tomyum-panel__badge--error">RESTRICTED</span>
                    @endif
                </h2>
                @if (count($checks) === 0)
                    <p class="tomyum-panel__hint">{{ $flagged ? 'No flagged checks kept for this player.' : 'No checks kept for this player.' }}</p>
                @else
                    <table class="tomyum-panel__table">
                        <thead>
                            <tr>
                                <th style="width: 130px">when</th>
                                <th>play</th>
                                <th style="width: 90px">risk</th>
                                <th>what fired</th>
                                <th style="width: 110px">compared with</th>
                                <th style="width: 110px">did</th>
                                <th style="width: 90px"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($checks as $check)
                                @php
                                    [$page] = Checks::scoreLinks($check->score_id);
                                    $level = match (true) {
                                        $check->action === 'restricted' => 'bad',
                                        $check->risk >= 40 => 'bad',
                                        $check->risk >= 15 => 'warn',
                                        default => 'good',
                                    };
                                @endphp
                                <tr>
                                    <td>{!! timeago(Carbon\Carbon::parse($check->created_at, 'UTC')) !!}</td>
                                    <td>
                                        <a href="{{ $page }}">{{ $check->map }}</a>
                                        <div class="tomyum-panel__hint">
                                            {{ $rulesets[$check->ruleset] ?? $check->ruleset }} · {{ $check->stable ? 'stable' : 'lazer' }}
                                            · {{ $check->mods !== '' ? '+'.$check->mods : 'NM' }}
                                            · {{ number_format($check->accuracy * 100, 2) }}%
                                            @if ($check->pp !== null) · {{ number_format($check->pp, 0) }}pp @endif
                                        </div>
                                    </td>
                                    <td>
                                        <span class="tomyum-panel__pill tomyum-panel__pill--{{ $level }}">{{ $check->risk }}/100</span>
                                        @if ($check->ml_probability !== null)
                                            <div class="tomyum-panel__hint">model {{ number_format($check->ml_probability, 3) }}</div>
                                        @endif
                                    </td>
                                    <td style="max-width: 420px">
                                        @forelse (array_slice($check->reasons, 0, 3) as $reason)
                                            <div>{{ $reason }}</div>
                                        @empty
                                            <span class="tomyum-panel__muted">nothing stood out</span>
                                        @endforelse
                                        @if (count($check->reasons) > 3)
                                            <div class="tomyum-panel__hint">+{{ count($check->reasons) - 3 }} more</div>
                                        @endif
                                    </td>
                                    <td>{{ Checks::PASSES[$check->pass] ?? $check->pass }}@if ($check->requested_by) <div class="tomyum-panel__hint">by {{ $check->requested_by }}</div>@endif</td>
                                    <td>
                                        @if ($check->action === 'restricted')
                                            <span class="tomyum-panel__pill tomyum-panel__pill--bad">restricted</span>
                                        @elseif ($check->action === 'reported')
                                            <span class="tomyum-panel__pill tomyum-panel__pill--warn">reported</span>
                                        @else
                                            <span class="tomyum-panel__muted">{{ Checks::ACTIONS[$check->action] ?? $check->action }}</span>
                                        @endif
                                    </td>
                                    <td style="text-align: right">
                                        <a class="btn-osu-big btn-osu-big--rounded-small {{ $check->has_evidence ? '' : 'btn-osu-big--panel-secondary' }}" href="{{ route('panel.gmt.circleguard.show', ['check' => $check->id]) }}">
                                            <i class="fas {{ $check->has_evidence ? 'fa-image' : 'fa-info-circle' }}"></i>{{ $check->has_evidence ? 'Evidence' : 'Details' }}
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        @endif
    </div>
@endsection
