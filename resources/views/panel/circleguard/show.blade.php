{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: one circleguard check and its evidence (Panel\CircleguardController@show). --}}
@php
    use App\Libraries\TomYumCircleguardChecks as Checks;

    $rulesets = [0 => 'osu!', 1 => 'taiko', 2 => 'catch', 3 => 'mania'];
    $v = $check->verdict;
    $evidence = $check->evidence;
    [$scorePage, $scoreDownload] = $scoreLinks;
    $back = request()->getRequestUri();
    $num = fn ($value, int $decimals = 2) => $value === null ? '—' : number_format((float) $value, $decimals);
    $clock = function (int $ms): string {
        $sign = $ms < 0 ? '-' : '';
        $ms = abs($ms);

        return sprintf('%s%d:%02d.%03d', $sign, intdiv($ms, 60000), intdiv($ms, 1000) % 60, $ms % 1000);
    };
    $kinds = ['snap' => 'aim snap', 'teleport' => 'catcher teleport', 'repeat' => 'key repeat'];
    $holds = array_filter(['K1' => $v['hold_k1'] ?? null, 'K2' => $v['hold_k2'] ?? null], fn ($h) => ($h['count'] ?? 0) > 0);
    $histogram = $evidence?->histogram ?? [];
    $histogramMax = max([1, ...array_values($histogram)]);
@endphp
@extends('master', ['titlePrepend' => 'circleguard check #'.$check->id])

@section('content')
    @include('panel._header', ['crumbs' => [
        ['url' => route('panel.gmt.index'), 'title' => 'GMT panel'],
        ['url' => route('panel.gmt.circleguard.index', ['player' => $check->user_id]), 'title' => 'circleguard: '.$check->username],
        ['title' => 'check #'.$check->id],
    ]])
    @include('panel.circleguard._style')
    <div class="osu-page osu-page--admin tomyum-panel cg-evidence">
        <div class="tomyum-panel__card">
            <div class="tomyum-panel__card-head">
                <h2><i class="fas fa-shield-alt"></i>{{ $check->username }}'s play</h2>
                <div class="tomyum-panel__row" style="gap: 8px">
                    <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ $scorePage }}"><i class="fas fa-trophy"></i>Score page</a>
                    <a class="btn-osu-big btn-osu-big--rounded-small" href="{{ $scoreDownload }}"><i class="fas fa-download"></i>This play's .osr</a>
                </div>
            </div>
            <div class="cg-evidence__badges">
                <span class="tomyum-panel__pill tomyum-panel__pill--{{ $check->action === 'restricted' || $check->risk >= 40 ? 'bad' : ($check->risk >= 15 ? 'warn' : 'good') }}">risk {{ $check->risk }}/100</span>
                @if ($check->restrict_risk !== null)
                    <span class="tomyum-panel__pill tomyum-panel__pill--{{ $check->restrict_risk > 0 ? 'bad' : 'info' }}">certain {{ $check->restrict_risk }}</span>
                @endif
                @if ($check->ml_probability !== null)
                    <span class="tomyum-panel__pill tomyum-panel__pill--info">model {{ $num($check->ml_probability, 3) }}</span>
                @endif
                <span class="tomyum-panel__pill tomyum-panel__pill--{{ $check->action === 'restricted' ? 'bad' : ($check->action === 'reported' ? 'warn' : 'info') }}">{{ App\Libraries\TomYumCircleguardChecks::ACTIONS[$check->action] ?? $check->action }}</span>
            </div>
            @if ($target === null)
                <div class="tomyum-panel__status tomyum-panel__status--error">Player #{{ $check->user_id }} isn't on this site any more.</div>
            @elseif (!$nameMatches)
                <div class="tomyum-panel__status tomyum-panel__status--error">
                    Player #{{ $check->user_id }} is now called {{ $target->username }} (the check saw {{ $check->username }}): make sure it's the same account before acting.
                </div>
            @endif
            <div class="tomyum-panel__facts">
                <div class="tomyum-panel__fact">
                    <span class="tomyum-panel__kicker">Player</span>
                    <span class="tomyum-panel__fact-value">
                        @if ($target !== null)
                            <a href="{{ route('panel.gmt.users.show', ['user' => $target->getKey()]) }}">{{ $target->username }}</a> <span class="tomyum-panel__muted">#{{ $target->getKey() }}</span>
                        @else
                            {{ $check->username }}
                        @endif
                    </span>
                </div>
                <div class="tomyum-panel__fact">
                    <span class="tomyum-panel__kicker">Play</span>
                    <span class="tomyum-panel__fact-value"><a href="{{ $scorePage }}">{{ $check->map }}</a></span>
                    <span class="tomyum-panel__hint">
                        {{ $rulesets[$check->ruleset] ?? $check->ruleset }} · {{ $check->stable ? 'stable' : 'lazer' }} · {{ $check->mods !== '' ? '+'.$check->mods : 'NM' }}
                        · {{ $num($check->accuracy * 100) }}% @if ($check->pp !== null) · {{ $num($check->pp, 0) }}pp @endif
                    </span>
                </div>
                <div class="tomyum-panel__fact">
                    <span class="tomyum-panel__kicker">Checked</span>
                    <span class="tomyum-panel__fact-value">{!! timeago(Carbon\Carbon::parse($check->created_at, 'UTC')) !!}</span>
                    <span class="tomyum-panel__hint">{{ $check->created_at }} UTC · against {{ Checks::PASSES[$check->pass] ?? $check->pass }}@if ($check->requested_by) · by {{ $check->requested_by }}@endif</span>
                </div>
                <div class="tomyum-panel__fact">
                    <span class="tomyum-panel__kicker">The check</span>
                    <span class="tomyum-panel__fact-value">{{ Checks::ACTIONS[$check->action] ?? $check->action }}</span>
                    <span class="tomyum-panel__hint">compared with {{ $v['compared_here'] ?? 0 }} here, {{ $v['compared_osu'] ?? 0 }} from osu!</span>
                </div>
            </div>
            <h3 style="margin-top: 14px">What fired</h3>
            @forelse ($check->reasons as $reason)
                <div>• {{ $reason }}</div>
            @empty
                <p class="tomyum-panel__hint">Nothing stood out.</p>
            @endforelse
            @if (present($v['note'] ?? null))
                <p class="tomyum-panel__hint">{{ $v['note'] }}</p>
            @endif
        </div>

        @if ($reference !== null)
            <div class="tomyum-panel__card">
                <h2><i class="fas fa-clone"></i>{{ $reference['matched'] ? 'Copied replay' : 'Closest top play' }}</h2>
                <div class="cg-evidence__badges">
                    <span class="tomyum-panel__pill tomyum-panel__pill--{{ $reference['matched'] ? 'bad' : 'info' }}">{{ $num($reference['distance'], 1) }} px apart</span>
                </div>
                <p class="tomyum-panel__hint">
                    The mean distance between the two cursors, sampled every 16 ms. A copy is under {{ $num($v['similarity']['threshold'] ?? 17, 0) }} px and got
                    (nearly) the same results, or under 10 px whatever the results.
                    @if ($reference['overlaid']) The image below draws both paths: blue this play, orange the other. @endif
                </p>
                <table class="tomyum-panel__table">
                    <tr><th></th><th>player</th><th>score</th><th>replay</th></tr>
                    <tr>
                        <td>this play</td>
                        <td>@if ($target) <a href="{{ route('panel.gmt.users.show', ['user' => $target->getKey()]) }}">{{ $target->username }}</a> @else {{ $check->username }} @endif</td>
                        <td><a href="{{ $scorePage }}">#{{ $check->score_id }}</a></td>
                        <td><a href="{{ $scoreDownload }}"><i class="fas fa-download"></i> .osr</a></td>
                    </tr>
                    <tr>
                        <td>{{ $reference['matched'] ? 'the original' : 'closest' }} ({{ $reference['source'] }})</td>
                        <td>
                            @if ($reference['user'] !== null)
                                <a href="{{ route('panel.gmt.users.show', ['user' => $reference['user']->getKey()]) }}">{{ $reference['user']->username }}</a>
                            @else
                                {{ $reference['name'] }}
                            @endif
                        </td>
                        <td>
                            @if ($reference['page'] !== null)
                                <a href="{{ $reference['page'] }}">#{{ $reference['score_id'] }}</a>
                            @else
                                #{{ $reference['score_id'] }}
                            @endif
                        </td>
                        <td>
                            @if ($reference['download'] !== null)
                                <a href="{{ $reference['download'] }}"><i class="fas fa-download"></i> .osr</a>
                            @elseif ($reference['page'] !== null)
                                <span class="tomyum-panel__hint">on its score page</span>
                            @else
                                <span class="tomyum-panel__muted">—</span>
                            @endif
                        </td>
                    </tr>
                </table>
            </div>
        @endif

        <div class="tomyum-panel__card">
            <h2><i class="fas fa-image"></i>Cursor path</h2>
            @if ($evidence !== null && $evidence->image_bytes > 0)
                <p class="tomyum-panel__hint">
                    The whole play on the playfield (map circles in grey), flagged moments circled in red and numbered; below, each numbered
                    moment close up (±250 ms, a dot per replay frame). Drawn when the check ran.
                </p>
                <a href="{{ route('panel.gmt.circleguard.image', ['check' => $check->id]) }}" target="_blank" rel="noopener">
                    <img class="cg-evidence__image" src="{{ route('panel.gmt.circleguard.image', ['check' => $check->id]) }}" alt="cursor path">
                </a>
            @else
                <p class="tomyum-panel__hint">
                    No evidence kept for this check: it's drawn only for plays that were reported, restricted, matched a top play or were
                    /scanned, and dropped after half a year or when the evidence outgrows its space. The numbers below were kept.
                </p>
            @endif
        </div>

        @if ($evidence !== null && count($evidence->moments) > 0)
            <div class="tomyum-panel__card">
                <h2><i class="fas fa-crosshairs"></i>Flagged moments <span class="tomyum-panel__badge">{{ $evidence->moments_total }}</span></h2>
                @if ($evidence->moments_total > count($evidence->moments))
                    <p class="tomyum-panel__hint">The first {{ count($evidence->moments) }} of {{ $evidence->moments_total }}.</p>
                @endif
                <table class="tomyum-panel__table">
                    <thead><tr><th>#</th><th>what</th><th>time</th><th>frame</th><th>cursor (osu!px)</th><th>measured</th><th>detail</th></tr></thead>
                    <tbody>
                        @foreach ($evidence->moments as $i => $moment)
                            <tr>
                                <td>{{ $i + 1 }}</td>
                                <td>{{ $kinds[$moment['kind']] ?? $moment['kind'] }}</td>
                                <td><code>{{ $clock((int) $moment['time']) }}</code></td>
                                <td><code>{{ $moment['frame'] >= 0 ? $moment['frame'] : '—' }}</code></td>
                                <td>{{ $num($moment['x'], 0) }}, {{ $num($moment['y'], 0) }}</td>
                                <td>{{ $num($moment['value'], 1) }}</td>
                                <td>{{ $moment['detail'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="tomyum-panel__hint">Time is into the map (map time, before any speed mod); the frame is its index in the replay's frames, counted from 0.</p>
            </div>
        @endif

        <div class="tomyum-panel__card">
            <h2><i class="fas fa-ruler"></i>What circleguard measured</h2>
            <table class="tomyum-panel__table cg-evidence__kv">
                <tr><td>Unstable rate</td><td>{{ $num($v['unstable_rate'] ?? null) }} @if (isset($v['converted_unstable_rate']) && abs(($v['converted_unstable_rate'] ?? 0) - ($v['unstable_rate'] ?? 0)) > 0.05) (player's time {{ $num($v['converted_unstable_rate']) }}) @endif</td></tr>
                @if (isset($v['click_unstable_rate']))
                    <tr><td>Click unstable rate (Autopilot)</td><td>{{ $num($v['click_unstable_rate']) }}</td></tr>
                @endif
                <tr><td>Frame time (median, player's time)</td><td>{{ isset($v['frametime']) ? $num($v['frametime'], 1).' ms' : '—' }}</td></tr>
                <tr><td>{{ $check->ruleset === 2 ? 'Catcher teleports' : 'Aim snaps' }}</td><td>{{ $v['snap_count'] ?? 0 }}</td></tr>
                @foreach ($holds as $key => $hold)
                    <tr><td>{{ $key }} hold times ({{ $hold['count'] }} presses)</td><td>mean {{ $num($hold['mean'] ?? null, 1) }} ms · std {{ $num($hold['std'] ?? null, 1) }} · CV {{ $num($hold['cv'] ?? null, 1) }}% · range {{ $num($hold['range'] ?? null, 1) }} ms · P90/P10 {{ $num($hold['p90_p10_ratio'] ?? null) }}</td></tr>
                @endforeach
                @if (isset($v['relax_aim']))
                    <tr><td>Relax aim (cursor to note centres)</td><td>median {{ $num($v['relax_aim']['median_px'] ?? null) }} px · {{ $num($v['relax_aim']['within5_percent'] ?? null, 0) }}% within 5 px · {{ $v['relax_aim']['objects'] ?? 0 }} notes</td></tr>
                @endif
                @if (isset($v['timewarp']))
                    <tr><td>Length played vs the map's</td><td>
                        {{ $num(($v['timewarp']['ratio'] ?? 0) * 100, 1) }}% ({{ $num(($v['timewarp']['replay_span_ms'] ?? 0) / 1000, 1) }} s of {{ $num(($v['timewarp']['note_span_ms'] ?? 0) / 1000, 1) }} s)
                        @if (present($v['timewarp']['skipped'] ?? null)) <span class="tomyum-panel__hint">not judged: {{ $v['timewarp']['skipped'] }}</span> @endif
                    </td></tr>
                @endif
                @if (isset($v['hits']))
                    <tr><td>Hits the replay can make (CS/OD changer)</td><td>
                        @if (present($v['hits']['skipped'] ?? null))
                            <span class="tomyum-panel__hint">not checked: {{ $v['hits']['skipped'] }}</span>
                        @else
                            {{ $v['hits']['claimed'] ?? 0 }} claimed, at most {{ $v['hits']['possible'] ?? 0 }} possible at CS {{ $num($v['hits']['circle_size'] ?? null) }} / OD {{ $num($v['hits']['overall_difficulty'] ?? null) }}
                            @if (($v['hits']['impossible'] ?? 0) > 0)
                                · <strong>{{ $v['hits']['impossible'] }} impossible</strong>
                                @if (isset($v['hits']['fits_circle_size'])) · fits CS {{ $num($v['hits']['fits_circle_size']) }} @endif
                                @if (isset($v['hits']['fits_overall_difficulty'])) · fits OD {{ $num($v['hits']['fits_overall_difficulty']) }} @endif
                            @endif
                        @endif
                    </td></tr>
                @endif
                <tr><td>Anomaly model</td><td>{{ $check->ml_probability === null ? '—' : $num($check->ml_probability * 100, 1).'% cheat probability' }}</td></tr>
                @if (!empty($v['similarity']['comparisons']))
                    <tr><td>Top plays compared with</td><td>
                        @foreach (collect($v['similarity']['comparisons'])->sortBy('distance')->take(10) as $comparison)
                            <div>{{ $comparison['username'] }} (#{{ $comparison['score_id'] }}): {{ $num($comparison['distance'], 1) }} px</div>
                        @endforeach
                    </td></tr>
                @endif
            </table>
        </div>

        @if (count($histogram) > 0)
            <div class="tomyum-panel__card">
                <h2><i class="fas fa-chart-bar"></i>Frame times</h2>
                <details class="cg-evidence__histogram">
                <summary class="tomyum-panel__hint">{{ array_sum($histogram) }} frames: show how far apart</summary>
                <p class="tomyum-panel__hint">How many replay frames were how many ms apart, in the replay's own time (map time). A 60 Hz stable recording sits at 16–17 ms; with DT that's still 16–17 here (the player's time is ÷1.5).</p>
                <table class="tomyum-panel__table" style="max-width: 640px">
                    @foreach ($histogram as $ms => $frames)
                        <tr>
                            <td class="cg-evidence__bar-label" style="width: 60px; text-align: right"><code>{{ $ms }} ms</code></td>
                            <td><div style="height: 10px; border-radius: 3px; background: hsl(var(--hsl-c2, 200 60% 60%)); width: {{ max(1, round($frames / $histogramMax * 100)) }}%"></div></td>
                            <td style="width: 70px; text-align: right">{{ $frames }}</td>
                        </tr>
                    @endforeach
                </table>
                </details>
            </div>
        @endif

        @if (count($others) > 0)
            <div class="tomyum-panel__card">
                <h2><i class="fas fa-history"></i>Other checks of this play</h2>
                <table class="tomyum-panel__table">
                    @foreach ($others as $other)
                        <tr>
                            <td>{!! timeago(Carbon\Carbon::parse($other->created_at, 'UTC')) !!}</td>
                            <td>against {{ Checks::PASSES[$other->pass] ?? $other->pass }}@if ($other->requested_by) (by {{ $other->requested_by }})@endif</td>
                            <td>risk {{ $other->risk }}</td>
                            <td>{{ Checks::ACTIONS[$other->action] ?? $other->action }}</td>
                            <td style="text-align: right"><a href="{{ route('panel.gmt.circleguard.show', ['check' => $other->id]) }}">{{ $other->has_evidence ? 'Evidence' : 'Details' }}</a></td>
                        </tr>
                    @endforeach
                </table>
            </div>
        @endif

        <div class="tomyum-panel__card" id="moderation">
            <h2><i class="fas fa-gavel"></i>Moderation</h2>
            @if ($target === null)
                <p class="tomyum-panel__hint">The account is gone.</p>
            @elseif (!$canModerate)
                <div class="tomyum-panel__status tomyum-panel__status--error">You can't moderate this account: it belongs to staff, and only an admin can moderate staff.</div>
            @else
                <p class="tomyum-panel__hint">
                    The GMT panel's own actions (logged, applied in-game at once). To leave the player be, resolve the report below; to stop
                    the anti-cheat checking them at all, whitelist them on their <a href="{{ route('panel.admin.users.show', ['user' => $target->getKey()]) }}">admin page</a>.
                    Their <a href="{{ route('panel.gmt.users.show', ['user' => $target->getKey()]) }}">GMT page</a> has silences, score removal and the rest.
                </p>
                <form method="POST" action="{{ route($target->isRestricted() ? 'panel.gmt.users.unrestrict' : 'panel.gmt.users.restrict', ['user' => $target->getKey()]) }}" class="tomyum-panel__row"
                    onsubmit="return confirm({{ json_encode(($target->isRestricted() ? 'Unrestrict ' : 'Restrict ').$target->username.'?') }})">
                    @csrf
                    <input type="hidden" name="back" value="{{ $back }}">
                    <label class="input-container tomyum-panel__field">
                        <span class="input-container__label">Reason (shown in their account history)</span>
                        <input class="input-text" type="text" name="reason" required maxlength="2000"
                            @if (!$target->isRestricted()) value="circleguard: score {{ $check->score_id }}" @endif>
                    </label>
                    @if (!$target->isRestricted())
                        @include('panel.gmt._appeal_offense')
                    @endif
                    <button class="btn-osu-big btn-osu-big--rounded-thin {{ $target->isRestricted() ? '' : 'btn-osu-big--danger' }}" type="submit">
                        {{ $target->isRestricted() ? 'Unrestrict' : 'Restrict' }}
                    </button>
                </form>
            @endif
            <h3 style="margin-top: 14px">Reports about this play</h3>
            @if (count($reports) === 0)
                <p class="tomyum-panel__hint">No report names this score.</p>
            @else
                @include('panel.gmt._reports', ['reports' => $reports, 'showPlayer' => false])
            @endif
        </div>
    </div>
@endsection
