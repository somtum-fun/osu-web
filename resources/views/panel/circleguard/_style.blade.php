{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: the circleguard pages' own layout bits (phones: one column, nothing wider than the screen). --}}
<style>
    .cg-evidence__badges { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 12px; }
    .cg-evidence__badges .tomyum-panel__pill { white-space: nowrap; }
    .cg-evidence td, .cg-evidence .tomyum-panel__fact-value, .cg-evidence .tomyum-panel__hint { overflow-wrap: anywhere; }
    .cg-evidence .tomyum-panel__fact > * { white-space: normal; overflow-wrap: anywhere; min-width: 0; }
    .cg-evidence .tomyum-panel__fact-value { overflow: visible; text-overflow: clip; }
    .cg-evidence__kv td:first-child { width: 260px; color: hsl(var(--hsl-c2)); }
    .cg-evidence__histogram > summary { cursor: pointer; }
    .cg-evidence__image { display: block; max-width: 100%; height: auto; border-radius: 6px; }
    @media (max-width: 899px) {
        .cg-lookup { flex-direction: column; align-items: stretch !important; }
        .cg-lookup > label { flex: 1 1 auto !important; }
        .cg-lookup > button { align-self: flex-start; }
        .cg-evidence .tomyum-panel__facts { grid-template-columns: 1fr; }
        .cg-evidence .tomyum-panel__card-head { flex-direction: column; align-items: stretch; }
        .cg-evidence .tomyum-panel__card-head > .tomyum-panel__row { flex-wrap: wrap; }
        .cg-evidence form.tomyum-panel__row { flex-direction: column; align-items: stretch; }
        .cg-evidence form.tomyum-panel__row > label { flex: 1 1 auto !important; }
        .cg-evidence__bar-label { width: 52px !important; }
        .cg-evidence__kv, .cg-evidence__kv tbody, .cg-evidence__kv tr, .cg-evidence__kv td { display: block; width: 100% !important; }
        .cg-evidence__kv td:first-child { font-size: 11px; font-weight: 600; padding-bottom: 0; }
    }
</style>
