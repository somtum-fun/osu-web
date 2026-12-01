{{-- TomYum: flag history rows (TomYumFlagHistory::fetch's entries). Params: $entries, $showPlayer. --}}
@php
    use App\Libraries\TomYumFlagHistory as History;

    $when = fn (?string $at) => $at === null ? null : Carbon\Carbon::parse($at);
@endphp
<table class="tomyum-panel__table">
    <thead>
        <tr>
            <th style="width: 120px">seen</th>
            @if ($showPlayer)
                <th style="min-width: 120px">player</th>
            @endif
            <th>reported</th>
            <th style="min-width: 160px">client</th>
            <th>details</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($entries as $entry)
            <tr>
                <td>
                    @if (($first = $when($entry['firstSeenAt'] ?? null)) !== null){!! timeago($first) !!}@endif
                    @if (($last = $when($entry['lastSeenAt'] ?? null)) !== null && $first !== null && $last->gt($first->copy()->addMinute()))
                        <div class="tomyum-panel__hint">until {!! timeago($last) !!}</div>
                    @endif
                    @if (($entry['endedAt'] ?? null) === null)
                        @if ($entry['live'] ?? null)
                            <div class="tomyum-panel__hint">session still open</div>
                        @else
                            {{-- No clean close (lapsed, replaced, or open across a restart). lastSeenAt moves only when findings change. --}}
                            <div class="tomyum-panel__hint" title="The client never sent an end, e.g. it lapsed, signed in again, or the game server restarted. The time is the last change in what it reported.">
                                no end recorded{{ $last === null ? '' : ',' }}
                                @if ($last !== null) last report {!! timeago($last) !!} @endif
                            </div>
                        @endif
                    @endif
                </td>
                @if ($showPlayer)
                    <td>
                        @if ($entry['username'] !== null)
                            <a href="{{ route('panel.gmt.users.show', ['user' => $entry['userId']]) }}">{{ $entry['username'] }}</a>
                        @else
                            <span class="tomyum-panel__muted">#{{ $entry['userId'] ?? '?' }}</span>
                        @endif
                    </td>
                @endif
                <td>
                    @if ($entry['clean'])
                        <span class="tomyum-panel__pill tomyum-panel__pill--good">clean</span>
                    @else
                        <span class="tomyum-panel__pill tomyum-panel__pill--info" title="bits {{ $entry['findings'] ?? '' }}">{{ $entry['findingsLabel'] ?? $entry['findings'] }}</span>
                    @endif
                </td>
                <td>
                    {{ History::CLIENTS[$entry['clientKind'] ?? ''] ?? ($entry['clientKind'] ?? '?') }}
                    <span class="tomyum-panel__muted">· {{ History::SOURCES[$entry['source'] ?? ''] ?? ($entry['source'] ?? '?') }}</span>
                    @if (present($entry['buildId'] ?? null))
                        <div class="tomyum-panel__hint"><code>{{ $entry['buildId'] }}</code></div>
                    @endif
                </td>
                <td style="max-width: 360px; overflow-wrap: anywhere">
                    @if (present($entry['details'] ?? null))
                        <code>{{ $entry['details'] }}</code>
                    @else
                        <span class="tomyum-panel__muted">—</span>
                    @endif
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
