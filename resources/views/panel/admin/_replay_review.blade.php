{{-- Staff only. $review is the display summary for one score. --}}
<div class="replay-prov__kv">
    <span class="tomyum-panel__badge {{ $review['tone'] === '' ? '' : 'tomyum-panel__badge--'.$review['tone'] }}">{{ $review['label'] }}</span>
    @foreach ($review['observations'] as $observation)
        <span class="tomyum-panel__badge" title="Raw observation at submission">{{ $observation }}</span>
    @endforeach
    @if ($review['activity'] !== [])
        <span class="tomyum-panel__badge {{ $review['nearbyAlert'] ? 'tomyum-panel__badge--warn' : '' }}" title="{{ implode(' · ', $review['activity']) }}">
            {{ $review['nearbyAlert'] ? 'NEARBY ALERT' : 'NEARBY OBSERVATION' }}
        </span>
    @endif
    @if ($review['action'] !== null)
        <span class="tomyum-panel__badge {{ in_array($review['action'], ['HELD', 'HELD AT SUBMISSION'], true) ? 'tomyum-panel__badge--warn' : '' }}">{{ $review['action'] }}</span>
    @endif
</div>
