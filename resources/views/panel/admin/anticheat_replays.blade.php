{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: Per-Replay / Per-Score Machine, Input Filter & Anti-Cheat Provenance Inspector (AnticheatToolsController@replays). --}}
@php
    $reviewFilter = App\Libraries\TomYumReplayReview::filter($filters);
    $baseQuery = array_filter([
        'score' => $filters['score'] ?? null,
        'source' => ($filters['source'] ?? 'all') !== 'all' ? $filters['source'] : null,
        'player' => $filters['player'] ?? null,
        'machine' => $filters['machine'] ?? null,
        'family' => ($filters['family'] ?? 'all') !== 'all' ? $filters['family'] : null,
        'review' => $reviewFilter === 'all' ? null : $reviewFilter,
    ], fn ($v) => $v !== null && $v !== '');
@endphp
@extends('master', ['titlePrepend' => 'Replay Provenance Inspector'])

@section('content')
    @include('panel._header', ['crumbs' => [
        ['url' => route('panel.admin.index'), 'title' => 'Admin panel'],
        ['url' => route('panel.admin.anticheat'), 'title' => 'Anti-cheat'],
        ['title' => 'Replay provenance'],
    ]])
    <style>
        .replay-prov__grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 10px; align-items: end; }
        .replay-prov__code { font-family: monospace; font-size: 12px; word-break: break-all; overflow-wrap: anywhere; }
        .replay-prov__pill { display: inline-flex; align-items: center; gap: 5px; padding: 2px 8px; border-radius: 999px; background: rgba(255,255,255,0.07); color: inherit; text-decoration: none; font-family: monospace; font-size: 12px; }
        .replay-prov__pill:hover { background: rgba(255,255,255,0.15); text-decoration: none; }
        .replay-prov__sub { font-size: 12px; opacity: 0.72; margin-top: 2px; }
        .replay-prov__split { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 14px; margin-top: 12px; }
        .replay-prov__box { background: rgba(0, 0, 0, 0.22); border: 1px solid rgba(255, 255, 255, 0.07); border-radius: 8px; padding: 12px 14px; min-width: 0; overflow-wrap: anywhere; }
        .replay-prov__box h3 { display: flex; align-items: center; gap: 8px; margin: 0 0 8px; font-size: 13px; text-transform: uppercase; letter-spacing: 0.04em; opacity: 0.85; }
        .replay-prov__kv { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
        .replay-prov__kv-item { background: rgba(255, 255, 255, 0.06); border-radius: 5px; padding: 2px 7px; font-size: 12px; font-family: monospace; }
        .replay-prov__row--active { background: rgba(255, 204, 34, 0.08); }
        .replay-prov__table-wrap { width: 100%; max-width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .replay-prov__wrap { overflow-wrap: anywhere; word-break: break-word; min-width: 0; }
    </style>

    <div class="osu-page osu-page--admin tomyum-panel">
        <div class="tomyum-panel__card">
            <h2><i class="fas fa-film"></i>Replay &amp; Score Provenance Inspector</h2>
            <p class="tomyum-panel__hint">
                Verification shows the recorded client verdict. Raw observations and nearby activity are separate.
                A matching nearby observation can repeat the same signal. Open the timeline for details.
                Paste the full score URL to distinguish website, legacy and Relax or Autopilot IDs.
                Historical results use nearby logs and device records only when there is no submission snapshot.
            </p>
            <form method="GET" action="{{ route('panel.admin.anticheat.replays') }}">
                <div class="replay-prov__grid">
                    <label class="tomyum-panel__field">
                        Score ID or Score URL
                        <input class="input-text" type="text" name="score" value="{{ $filters['score'] ?? '' }}" placeholder="e.g. 44640 or https://.../scores/44640">
                    </label>
                    <label class="tomyum-panel__field">
                        Source
                        <select class="input-text" name="source">
                            @foreach (['all' => 'All (Lazer + Stable)', 'lazer' => 'Lazer', 'stable' => 'Stable'] as $val => $label)
                                <option value="{{ $val }}" @selected(($filters['source'] ?? 'all') === $val)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="tomyum-panel__field">
                        Player (username or ID)
                        <input class="input-text" type="text" name="player" value="{{ $filters['player'] ?? '' }}" placeholder="username or user_id">
                    </label>
                    <label class="tomyum-panel__field">
                        Machine Hash
                        <input class="input-text" type="text" name="machine" value="{{ $filters['machine'] ?? '' }}" placeholder="32-hex hash or prefix" spellcheck="false">
                    </label>
                    <label class="tomyum-panel__field">
                        Client Family
                        <select class="input-text" name="family">
                            <option value="all" @selected(($filters['family'] ?? 'all') === 'all')>All clients</option>
                            @foreach (App\Libraries\TomYumScoreProvenance::CLIENT_FAMILIES as $fKey => $fLabel)
                                <option value="{{ $fKey }}" @selected(($filters['family'] ?? 'all') === $fKey)>{{ $fLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <div class="tomyum-panel__row" style="margin-top: 12px; gap: 12px; align-items: center; flex-wrap: wrap">
                    <label class="tomyum-panel__field">
                        Verification and review
                        <select class="input-text" name="review">
                            @foreach (App\Libraries\TomYumReplayReview::FILTERS as $key => $label)
                                <option value="{{ $key }}" @selected($reviewFilter === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="btn-osu-big btn-osu-big--rounded-thin" type="submit"><i class="fas fa-search"></i>Search replays</button>
                    @if ($baseQuery !== [])
                        <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ route('panel.admin.anticheat.replays') }}">Reset</a>
                    @endif
                    @if ($resolvedPlayer !== null)
                        <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ route('panel.admin.users.show', ['user' => $resolvedPlayer->getKey()]) }}">
                            <i class="fas fa-user-shield"></i>{{ $resolvedPlayer->username }} (#{{ $resolvedPlayer->getKey() }})
                        </a>
                        <a class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" href="{{ route('panel.gmt.circleguard.index', ['player' => $resolvedPlayer->getKey()]) }}">
                            <i class="fas fa-crosshairs"></i>Circleguard
                        </a>
                    @endif
                </div>
            </form>
        </div>

        @if ($problem !== null)
            <div class="tomyum-panel__card">
                <p class="tomyum-panel__hint" style="margin: 0">{{ $problem }}</p>
            </div>
        @endif

        @if ($inspected !== null)
            @php
                $insReview = App\Libraries\TomYumReplayReview::present($inspected);
                $insInput = $inspected['input_details'] ?? [];
                $insSnap = $inspected['ac_snapshot'] ?? [];
                $insPlayedAt = $inspected['created_at'];
            @endphp
            <div class="tomyum-panel__card" id="inspect-detail">
                <div class="tomyum-panel__card-head" style="flex-wrap: wrap; gap: 10px">
                    <h2 style="margin: 0">
                        <i class="fas fa-microscope"></i>
                        Score #{{ $inspected['score_id'] }}
                        @if (isset($inspected['mode_score_id']) && $inspected['mode_score_id'] !== $inspected['score_id'])
                            <span class="tomyum-panel__muted">(mode #{{ $inspected['mode_score_id'] }})</span>
                        @endif
                        @if (!empty($inspected['website_score_id']) && $inspected['website_score_id'] !== $inspected['score_id'])
                            <span class="tomyum-panel__muted">(web #{{ $inspected['website_score_id'] }})</span>
                        @endif
                        <span class="tomyum-panel__badge">{{ strtoupper($inspected['score_source']) }}</span>
                        <span class="tomyum-panel__badge {{ $insReview['tone'] === '' ? '' : 'tomyum-panel__badge--'.$insReview['tone'] }}">{{ $insReview['label'] }}</span>
                        @if (!empty($inspected['is_historical']))
                            <span class="tomyum-panel__badge" title="Dynamically correlated from historical tables & logs">HISTORICAL</span>
                        @endif
                    </h2>
                    <div class="tomyum-panel__row" style="gap: 8px; margin: 0">
                        @if (!empty($inspected['score_url']))
                            <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ $inspected['score_url'] }}">
                                <i class="fas fa-external-link-alt"></i>Score page
                            </a>
                        @endif
                        @if (!empty($inspected['replay_url']))
                            <a class="btn-osu-big btn-osu-big--rounded-small" href="{{ $inspected['replay_url'] }}">
                                <i class="fas fa-download"></i>Download Replay (.osr)
                            </a>
                        @endif
                        <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ route('panel.admin.users.show', ['user' => $inspected['user_id']]) }}">
                            <i class="fas fa-user-cog"></i>Admin: {{ $inspected['username'] }}
                        </a>
                    </div>
                </div>

                <p class="tomyum-panel__hint" style="margin-top: 6px">
                    Played by <a href="{{ route('users.show', ['user' => $inspected['user_id']]) }}"><strong>{{ $inspected['username'] }}</strong></a>
                    @if ($inspected['user_restricted'])
                        <span class="tomyum-panel__badge tomyum-panel__badge--error">ACCOUNT RESTRICTED</span>
                    @endif
                    on
                    @if ($inspected['beatmap_id'] > 0)
                        <a href="{{ url('/b/'.$inspected['beatmap_id']) }}">{{ $inspected['beatmap_title'] }}</a>
                    @else
                        {{ $inspected['beatmap_title'] }}
                    @endif
                    ({{ $inspected['ruleset_name'] }} · <code>+{{ $inspected['mods_summary'] }}</code>
                    @if ($inspected['pp'] !== null)
                        · <strong>{{ number_format($inspected['pp'], 2) }}pp</strong>
                    @endif
                    @if (!$inspected['passed'])
                        · <span class="tomyum-panel__badge">FAILED</span>
                    @endif
                    ) at <code>{{ $insPlayedAt->format('Y-m-d H:i:s') }} UTC</code> ({!! timeago($insPlayedAt) !!}).
                </p>

                <div class="replay-prov__split">
                    {{-- Box 1: Machine, Client & Multi-Account Correlation --}}
                    <div class="replay-prov__box">
                        <h3><i class="fas fa-desktop"></i> Machine &amp; Client Identity</h3>
                        <div class="tomyum-panel__facts">
                            <div class="tomyum-panel__fact">
                                <span class="tomyum-panel__kicker">Client</span>
                                <span class="tomyum-panel__fact-value">
                                    <strong>{{ $inspected['client_family_label'] }}</strong>
                                    @if (present($inspected['client_version']))
                                        <code>{{ $inspected['client_version'] }}</code>
                                    @endif
                                </span>
                            </div>
                            <div class="tomyum-panel__fact">
                                <span class="tomyum-panel__kicker">Machine Display</span>
                                <span class="tomyum-panel__fact-value">{{ $inspected['machine_display'] ?? '—' }}</span>
                            </div>
                            <div class="tomyum-panel__fact">
                                <span class="tomyum-panel__kicker">Machine Hash</span>
                                <span class="tomyum-panel__fact-value">
                                    @if (present($inspected['machine_id_hash']))
                                        <a class="replay-prov__pill" href="{{ route('panel.admin.anticheat.replays', ['machine' => $inspected['machine_id_hash']]) }}" title="Filter all replays on this machine">
                                            <i class="fas fa-fingerprint"></i>{{ $inspected['machine_id_hash'] }}
                                        </a>
                                    @else
                                        <span class="tomyum-panel__muted">Not reported (custom/partner client or pre-hash play)</span>
                                    @endif
                                </span>
                            </div>
                            @if (present($inspected['version_hash']))
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">Version / Build Hash</span>
                                    <span class="tomyum-panel__fact-value"><code class="replay-prov__code">{{ $inspected['version_hash'] }}</code></span>
                                </div>
                            @endif
                            @if (present($inspected['ip_hash']))
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">Submitter IP Hash</span>
                                    <span class="tomyum-panel__fact-value"><code class="replay-prov__code">{{ $inspected['ip_hash'] }}</code></span>
                                </div>
                            @endif
                        </div>

                        @php
                            $otherAccounts = array_values(array_filter(
                                $inspected['machine_accounts'] ?? [],
                                fn ($a) => (int) $a['user_id'] !== (int) $inspected['user_id']
                            ));
                        @endphp
                        <div style="margin-top: 10px">
                            <span class="tomyum-panel__kicker">Other accounts seen on this machine</span>
                            @if ($otherAccounts === [])
                                <p class="tomyum-panel__hint" style="margin: 4px 0 0">No other accounts seen on this machine hash.</p>
                            @else
                                <div style="display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px">
                                    @foreach ($otherAccounts as $oa)
                                        <span class="replay-prov__pill" style="font-family: inherit">
                                            <a href="{{ route('panel.admin.users.show', ['user' => $oa['user_id']]) }}"><strong>{{ $oa['username'] }}</strong></a>
                                            <span class="tomyum-panel__muted">#{{ $oa['user_id'] }}</span>
                                            @if (!empty($oa['restricted']))
                                                <span class="tomyum-panel__badge tomyum-panel__badge--error">ACCOUNT RESTRICTED</span>
                                            @endif
                                            @if (($oa['score_count'] ?? 0) > 0)
                                                <a href="{{ route('panel.admin.anticheat.replays', ['player' => $oa['user_id'], 'machine' => $inspected['machine_id_hash']]) }}" class="tomyum-panel__muted">({{ $oa['score_count'] }} plays)</a>
                                            @elseif (!empty($oa['from_device_table']))
                                                <span class="tomyum-panel__muted">(login HWID)</span>
                                            @endif
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>

                    {{-- Box 2: Tablet, Filters & Input Context --}}
                    <div class="replay-prov__box">
                        <h3><i class="fas fa-pen-nib"></i> Tablet, Filters &amp; Input Context</h3>
                        <div class="tomyum-panel__facts">
                            <div class="tomyum-panel__fact">
                                <span class="tomyum-panel__kicker">Summary</span>
                                <span class="tomyum-panel__fact-value">
                                    @if (present($inspected['tablet_summary']))
                                        <strong>{{ $inspected['tablet_summary'] }}</strong>
                                    @else
                                        <span class="tomyum-panel__muted">None detected</span>
                                    @endif
                                </span>
                            </div>
                            @if (!empty($insInput['otd']))
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">Tablet Model</span>
                                    <span class="tomyum-panel__fact-value"><code>{{ $insInput['otd'] }}</code>@if (!empty($insInput['tablet_area'])) <span class="tomyum-panel__muted">({{ $insInput['tablet_area'] }}mm)</span>@endif</span>
                                </div>
                            @endif
                            @if (!empty($insInput['otd_filters']) && is_array($insInput['otd_filters']))
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">Active OTD Filters / Plugins</span>
                                    <span class="tomyum-panel__fact-value">
                                        @foreach ($insInput['otd_filters'] as $flt)
                                            <code>{{ $flt }}</code>@if (!$loop->last), @endif
                                        @endforeach
                                        @if (!empty($insInput['otd_has_banned']))
                                            <span class="tomyum-panel__badge tomyum-panel__badge--error">BANNED FILTER</span>
                                        @endif
                                    </span>
                                </div>
                            @endif
                            @if (!empty($insInput['otd_plugins']) && is_array($insInput['otd_plugins']))
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">Installed OTD Plugins</span>
                                    <span class="tomyum-panel__fact-value">
                                        @foreach ($insInput['otd_plugins'] as $plg)
                                            <code>{{ $plg }}</code>@if (!$loop->last), @endif
                                        @endforeach
                                    </span>
                                </div>
                            @endif
                            @if (!empty($insInput['otd_problems']) && is_array($insInput['otd_problems']))
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">Filter Policy Warnings</span>
                                    <span class="tomyum-panel__fact-value">
                                        @foreach ($insInput['otd_problems'] as $prob)
                                            <span class="tomyum-panel__badge tomyum-panel__badge--warn">{{ $prob }}</span>
                                        @endforeach
                                    </span>
                                </div>
                            @endif
                            @if (!empty($insInput['uinput']) && is_array($insInput['uinput']))
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">Linux Virtual Input (uinput)</span>
                                    <span class="tomyum-panel__fact-value">
                                        @foreach ($insInput['uinput'] as $ui)
                                            <span class="tomyum-panel__badge tomyum-panel__badge--warn">{{ $ui }}</span>
                                        @endforeach
                                    </span>
                                </div>
                            @endif
                            @if (isset($insInput['pauses_count']))
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">Pauses</span>
                                    <span class="tomyum-panel__fact-value">{{ (int) $insInput['pauses_count'] }}</span>
                                </div>
                            @endif
                            @if (!empty($insInput['play_clicks']))
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">pkms Click Sources</span>
                                    <span class="tomyum-panel__fact-value"><code>{{ $insInput['play_clicks'] }}</code></span>
                                </div>
                            @endif
                        </div>
                        @if (!empty($inspected['env_kv']))
                            <div style="margin-top: 10px">
                                <span class="tomyum-panel__kicker">Session Settings (env)</span>
                                <div class="replay-prov__kv">
                                    @foreach ($inspected['env_kv'] as $ek => $ev)
                                        <span class="replay-prov__kv-item">{{ $ek }}={{ $ev }}</span>
                                    @endforeach
                                </div>
                            </div>
                        @elseif (!empty($insInput['x_somtum_input']))
                            <div style="margin-top: 10px">
                                <span class="tomyum-panel__kicker">X-Somtum-Input</span>
                                <div><code class="replay-prov__code">{{ $insInput['x_somtum_input'] }}</code></div>
                            </div>
                        @elseif (!empty($insInput['note']))
                            <p class="tomyum-panel__hint" style="margin: 8px 0 0">{{ $insInput['note'] }}</p>
                        @endif
                    </div>

                    {{-- Box 3: Anti-Cheat Session & Kernel/Mobile Telemetry --}}
                    <div class="replay-prov__box">
                        <h3><i class="fas fa-shield-alt"></i> Anti-Cheat Snapshot @ Submission</h3>
                        <div class="tomyum-panel__facts">
                            <div class="tomyum-panel__fact">
                                <span class="tomyum-panel__kicker">Verification and observations</span>
                                @include('panel.admin._replay_review', ['review' => $insReview])
                            </div>
                            <div class="tomyum-panel__fact">
                                <span class="tomyum-panel__kicker">Score review</span>
                                <span class="tomyum-panel__fact-value">{{ $insReview['action'] ?? 'No hold recorded' }}</span>
                                @if (($inspected['hold_status'] ?? null) === 'held' && !empty($inspected['hold_expires_at']))
                                    @php
                                        $deadline = $inspected['hold_expires_at'];
                                        $expiryWarning = App\Libraries\TomYumReplayReview::expiryWarning($deadline);
                                    @endphp
                                    <div>Review deadline {{ Carbon\Carbon::parse($deadline, 'UTC')->format('Y-m-d H:i') }} UTC</div>
                                    @if ($expiryWarning !== null)
                                        <span class="tomyum-panel__badge tomyum-panel__badge--warn">{{ $expiryWarning }}</span>
                                    @endif
                                @endif
                            </div>
                            @if ($insReview['activity'] !== [])
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">Nearby activity at submission</span>
                                    @foreach ($insReview['activity'] as $event)
                                        <div><code>{{ $event }}</code></div>
                                    @endforeach
                                </div>
                            @endif
                            <div class="tomyum-panel__fact">
                                <span class="tomyum-panel__kicker">Guard / pkms Build</span>
                                <span class="tomyum-panel__fact-value"><code>{{ $inspected['ac_guard_build'] ?? '—' }}</code></span>
                            </div>
                            <div class="tomyum-panel__fact">
                                <span class="tomyum-panel__kicker">Findings Bitmask</span>
                                <span class="tomyum-panel__fact-value">
                                    <code>{{ sprintf('0x%X', (int) $inspected['ac_findings']) }}</code>
                                    @if (empty($inspected['ac_decoded_findings']))
                                        <span class="tomyum-panel__badge">No observations recorded</span>
                                    @endif
                                </span>
                            </div>
                            @if (!empty($insSnap['guard_hash']))
                                <div class="tomyum-panel__fact">
                                    <span class="tomyum-panel__kicker">Guard Hash</span>
                                    <span class="tomyum-panel__fact-value"><code class="replay-prov__code">{{ $insSnap['guard_hash'] }}</code></span>
                                </div>
                            @endif
                        </div>

                        @if (!empty($inspected['ac_decoded_findings']))
                            <div style="margin-top: 10px">
                                <span class="tomyum-panel__kicker">Decoded Finding Bits</span>
                                <div style="display: flex; flex-direction: column; gap: 5px; margin-top: 5px">
                                    @foreach ($inspected['ac_decoded_findings'] as $df)
                                        @php
                                            $dfClass = match (in_array($inspected['ac_verdict'], ['verified', 'pkms_verified'], true) ? 'info' : $df['severity']) {
                                                'error' => 'tomyum-panel__badge--error',
                                                'warn' => 'tomyum-panel__badge--warn',
                                                default => '',
                                            };
                                        @endphp
                                        <div>
                                            <span class="tomyum-panel__badge {{ $dfClass }}">{{ $df['hex'] }} · {{ $df['name'] }}</span>
                                            <span class="tomyum-panel__hint" style="margin: 0 0 0 4px">{{ $df['about'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        @foreach (['details' => 'Guard Details', 'pkms_details' => 'pkms Details', 'held_reason' => 'Held Reason'] as $sKey => $sLabel)
                            @if (present($insSnap[$sKey] ?? null))
                                <div style="margin-top: 8px">
                                    <span class="tomyum-panel__kicker">{{ $sLabel }}</span>
                                    <div><code class="replay-prov__code">{{ $insSnap[$sKey] }}</code></div>
                                </div>
                            @endif
                        @endforeach

                        @if (present($insSnap['sys'] ?? null))
                            <div style="margin-top: 10px">
                                <span class="tomyum-panel__kicker">Kernel / Mobile Telemetry (sys)</span>
                                @if (!empty($inspected['sys_kv']))
                                    <div class="replay-prov__kv">
                                        @foreach ($inspected['sys_kv'] as $sk => $sv)
                                            <span class="replay-prov__kv-item">{{ $sk }}={{ $sv }}</span>
                                        @endforeach
                                    </div>
                                @else
                                    <div><code class="replay-prov__code">{{ $insSnap['sys'] }}</code></div>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>

                {{-- ±30 Minute Anti-Cheat & Evidence Timeline --}}
                <div style="margin-top: 16px">
                    <h3 style="display: flex; align-items: center; gap: 8px; margin: 0 0 8px"><i class="fas fa-stream"></i> ±30 Minute Anti-Cheat, Circleguard &amp; Evidence Timeline</h3>
                    @if (empty($inspected['timeline']))
                        <p class="tomyum-panel__hint" style="margin: 0">No flag-history changes, staff log alerts, impossible-score evidence, or Circleguard detections within ±30 minutes of this replay.</p>
                    @else
                        <div class="replay-prov__table-wrap">
                        <table class="tomyum-panel__table">
                            <thead>
                                <tr>
                                    <th style="width: 175px">UTC / Offset</th>
                                    <th style="width: 210px">Source</th>
                                    <th>Summary &amp; Details</th>
                                    <th style="width: 80px"></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($inspected['timeline'] as $ev)
                                    @php
                                        $diffSec = $ev['at']->getTimestamp() - $insPlayedAt->getTimestamp();
                                        $sign = $diffSec >= 0 ? '+' : '-';
                                        $abs = abs($diffSec);
                                        $offsetStr = $abs < 60 ? "{$sign}{$abs}s" : sprintf('%s%dm %02ds', $sign, intdiv($abs, 60), $abs % 60);
                                        $evBadge = match ($ev['severity']) {
                                            'error' => 'tomyum-panel__badge--error',
                                            'warn' => 'tomyum-panel__badge--warn',
                                            'success' => 'tomyum-panel__badge--success',
                                            default => '',
                                        };
                                    @endphp
                                    <tr>
                                        <td>
                                            <code>{{ $ev['at']->format('H:i:s') }} UTC</code>
                                            <div class="replay-prov__sub">{{ $offsetStr }} from submit</div>
                                        </td>
                                        <td>
                                            <span class="tomyum-panel__badge {{ $evBadge }}">{{ $ev['badge'] }}</span>
                                            @if (isset($ev['session_group']))
                                                <div class="replay-prov__sub">Session {{ $ev['session_group'] }}</div>
                                            @endif
                                        </td>
                                        <td style="word-break: break-word">
                                            {{ $ev['summary'] }}
                                            @if (present($ev['details']))
                                                <div class="replay-prov__sub"><code class="replay-prov__code">{{ $ev['details'] }}</code></div>
                                            @endif
                                        </td>
                                        <td style="text-align: right">
                                            @if (!empty($ev['link']))
                                                <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ $ev['link'] }}">Open</a>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        </div>
                    @endif
                </div>
            </div>
        @endif

        <div class="tomyum-panel__card">
            <h2>
                <i class="fas fa-list"></i>Matching Replays
                <span class="tomyum-panel__badge">{{ count($rows) }}</span>
            </h2>
            @if (count($rows) === 0)
                <p class="tomyum-panel__empty">No recorded replays matched your filters yet. New lazer and stable submissions appear here automatically, or search any historical Score ID / URL above to correlate it on demand.</p>
            @else
                <div class="replay-prov__table-wrap">
                <table class="tomyum-panel__table">
                    <thead>
                        <tr>
                            <th style="width: 115px">When</th>
                            <th style="width: 135px">Player</th>
                            <th>Beatmap / Mods / PP</th>
                            <th style="width: 145px">Source / Client</th>
                            <th style="width: 135px">Machine</th>
                            <th style="width: 210px">Tablet / Filters</th>
                            <th style="width: 180px">Verification and review</th>
                            <th style="width: 90px"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $rowReview = App\Libraries\TomYumReplayReview::present($row);
                                $isInspected = $inspected !== null
                                    && (($row['id'] !== null && ($inspected['id'] ?? null) === $row['id'])
                                        || ($row['id'] === null && $inspected['score_id'] === $row['score_id'] && $inspected['score_source'] === $row['score_source']));
                                $inspectParams = $row['id'] !== null
                                    ? array_merge($baseQuery, ['inspect' => $row['id']])
                                    : $baseQuery;
                                $rowUinput = $row['input_details']['uinput'] ?? [];
                            @endphp
                            <tr class="{{ $isInspected ? 'replay-prov__row--active' : '' }}">
                                <td title="{{ $row['created_at']->format('Y-m-d H:i:s') }} UTC">
                                    {!! timeago($row['created_at']) !!}
                                    <div class="replay-prov__sub">
                                        @if (!empty($row['score_url']))
                                            <a href="{{ $row['score_url'] }}">#{{ $row['website_score_id'] ?? $row['score_id'] }}</a>
                                        @else
                                            #{{ $row['score_id'] }}
                                        @endif
                                        @if (!empty($row['is_historical']))
                                            · hist
                                        @endif
                                    </div>
                                </td>
                                <td>
                                    <a href="{{ route('users.show', ['user' => $row['user_id']]) }}"><strong>{{ $row['username'] }}</strong></a>
                                    <a href="{{ route('panel.admin.users.show', ['user' => $row['user_id']]) }}" class="tomyum-panel__muted" title="Admin user panel"><i class="fas fa-user-cog"></i></a>
                                    @if ($row['user_restricted'])
                                        <div><span class="tomyum-panel__badge tomyum-panel__badge--error">ACCOUNT RESTRICTED</span></div>
                                    @endif
                                </td>
                                <td class="replay-prov__wrap">
                                    @if ($row['beatmap_id'] > 0)
                                        <a href="{{ url('/b/'.$row['beatmap_id']) }}">{{ $row['beatmap_title'] }}</a>
                                    @else
                                        {{ $row['beatmap_title'] }}
                                    @endif
                                    <div class="replay-prov__sub">
                                        {{ $row['ruleset_name'] }} · <code>+{{ $row['mods_summary'] }}</code>
                                        @if ($row['pp'] !== null)
                                            · <strong>{{ number_format($row['pp'], 1) }}pp</strong>
                                        @endif
                                        @if (!$row['passed'])
                                            · <span class="tomyum-panel__badge">FAIL</span>
                                        @endif
                                    </div>
                                </td>
                                <td>
                                    <span class="tomyum-panel__badge">{{ strtoupper($row['score_source']) }}</span>
                                    <strong>{{ $row['client_family_label'] }}</strong>
                                    @if (present($row['client_version']))
                                        <div class="replay-prov__sub"><code>{{ $row['client_version'] }}</code></div>
                                    @endif
                                </td>
                                <td>
                                    @if (present($row['machine_id_hash']))
                                        <a class="replay-prov__pill" href="{{ route('panel.admin.anticheat.replays', ['machine' => $row['machine_id_hash']]) }}" title="{{ $row['machine_display'] ?? $row['machine_id_hash'] }}">
                                            <i class="fas fa-fingerprint"></i>{{ $row['machine_short'] }}…
                                        </a>
                                        @if (($row['machine_account_count'] ?? 0) > 1)
                                            <span class="tomyum-panel__badge tomyum-panel__badge--warn" title="{{ $row['machine_account_count'] }} distinct accounts seen on this machine hash">
                                                {{ $row['machine_account_count'] }} ACCTS
                                            </span>
                                        @endif
                                    @else
                                        <span class="tomyum-panel__muted">—</span>
                                    @endif
                                </td>
                                <td class="replay-prov__wrap" style="max-width: 230px">
                                    @if (present($row['tablet_summary']))
                                        {{ $row['tablet_summary'] }}
                                    @else
                                        <span class="tomyum-panel__muted">None detected</span>
                                    @endif
                                    @if (is_array($rowUinput) && $rowUinput !== [] && !str_contains((string) $row['tablet_summary'], 'uinput:'))
                                        <div><span class="tomyum-panel__badge tomyum-panel__badge--warn">uinput</span></div>
                                    @endif
                                </td>
                                <td>
                                    @include('panel.admin._replay_review', ['review' => $rowReview])
                                    @if (present($row['ac_guard_build']))
                                        <div class="replay-prov__sub"><code>{{ $row['ac_guard_build'] }}</code></div>
                                    @endif
                                </td>
                                <td style="text-align: right; white-space: nowrap">
                                    <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ route('panel.admin.anticheat.replays', $inspectParams) }}#inspect-detail">
                                        Inspect
                                    </a>
                                    @if (!empty($row['replay_url']))
                                        <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ $row['replay_url'] }}" title="Download .osr replay">
                                            <i class="fas fa-download"></i>
                                        </a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
            @endif
        </div>
    </div>
@endsection
