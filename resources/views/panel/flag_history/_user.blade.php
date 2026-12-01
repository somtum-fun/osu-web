{{-- TomYum: a player's latest flag history on their staff page (history only). Param: $flagHistory (TomYumFlagHistory::fetch). --}}
<div class="tomyum-panel__card" id="flag-history">
    <h2><i class="fas fa-history"></i>Flag history <span class="tomyum-panel__badge">HISTORY ONLY</span></h2>
    <p class="tomyum-panel__hint">
        What the client checks reported in this player's recent sessions. Not acted on and not counted against them.
        <a href="{{ route('panel.gmt.flag-history', ['player' => $target->getKey()]) }}">All of it, with filters</a>
    </p>
    @if (!$flagHistory['available'])
        <p class="tomyum-panel__empty">The game server doesn't keep a flag history yet (needs TomYum 3239243 or later).</p>
    @elseif ($flagHistory['error'] !== null)
        <p class="tomyum-panel__empty">{{ $flagHistory['error'] }}</p>
    @elseif (count($flagHistory['entries']) === 0)
        <p class="tomyum-panel__empty">Nothing recorded in the last 90 days.</p>
    @else
        @include('panel.flag_history._table', ['entries' => $flagHistory['entries'], 'showPlayer' => false])
    @endif
</div>
