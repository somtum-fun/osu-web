<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Http\Controllers\Panel\Controller as PanelController;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TomYum: plays kept back for staff review (tomyum_held_scores, written by TomYum). While held, a play's scores row is
 * ranked=0 with no pp, which already keeps it off the search index (leaderboards, profile bests, first places) and off
 * every listing that wants pp; what's left here is the website's own reads: recent plays, the score page, its replay,
 * pins. Staff (the GMT panel) still see everything, to review it.
 *
 * Decisions (approve / reject) are TomYum's: the panel asks it, it updates the row and the score.
 */
class TomYumHeldScores
{
    public const TABLE = 'tomyum_held_scores';

    public const STATUSES = ['held', 'approved', 'rejected', 'expired'];

    private const RULESETS = [0 => 'osu!', 1 => 'taiko', 2 => 'catch', 3 => 'mania'];

    /** The game server's modes: its Relax and Autopilot ones are offsets of osu!'s. */
    private const SERVER_MODES = [
        0 => 'osu!', 1 => 'taiko', 2 => 'catch', 3 => 'mania',
        4 => 'Relax osu!', 5 => 'Relax taiko', 6 => 'Relax catch', 8 => 'Autopilot osu!',
    ];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return static::$ready ??= Schema::hasTable(static::TABLE);
    }

    public static function isHeld(int $scoreId): bool
    {
        if (!static::ready()) {
            return false;
        }

        // Remembered for this request only: Octane keeps statics between requests, and a play stops being held.
        return request_attribute_remember("tomyum_held_score:{$scoreId}", fn () => DB::table(static::TABLE)
            ->where('score_id', $scoreId)
            ->where('status', 'held')
            ->exists());
    }

    /** Whether $viewer may see a held play (its page, its replay): staff reviewing it. */
    public static function canSee(?User $viewer): bool
    {
        return PanelController::canUseGmt($viewer);
    }

    /** 404 for a held play, unless the viewer is staff. */
    public static function ensureVisible(int $scoreId, ?User $viewer): void
    {
        if (static::isHeld($scoreId) && !static::canSee($viewer)) {
            abort(404);
        }
    }

    /** Leaves held plays out of a scores query (the website's own listings: recent plays). */
    public static function excludeHeld(Builder $query): Builder
    {
        if (!static::ready()) {
            return $query;
        }

        $table = $query->getModel()->getTable();

        return $query->whereNotExists(fn ($q) => $q->select(DB::raw(1))
            ->from(static::TABLE)
            ->whereColumn(static::TABLE.'.score_id', "{$table}.id")
            ->where(static::TABLE.'.status', 'held'));
    }

    /** How many plays are in each state (the panel's tabs). */
    public static function counts(): array
    {
        $counts = array_fill_keys(static::STATUSES, 0);
        if (!static::ready()) {
            return $counts;
        }

        foreach (DB::table(static::TABLE)->select('status', DB::raw('COUNT(*) AS n'))->groupBy('status')->get() as $row) {
            $counts[$row->status] = (int) $row->n;
        }

        return $counts;
    }

    /**
     * The panel's list: newest first (oldest first for the queue, which is worked through in order), one page.
     *
     * @return array{rows: list<object>, next: ?string}
     */
    public static function list(string $status, ?int $userId, ?string $reason, ?string $before, int $limit = 50): array
    {
        if (!static::ready()) {
            return ['rows' => [], 'next' => null];
        }

        $oldestFirst = $status === 'held';
        $query = DB::table(static::TABLE.' AS h')
            ->leftJoin('scores AS s', 's.id', '=', 'h.score_id')
            ->leftJoin('osu_beatmaps AS b', 'b.beatmap_id', '=', 'h.beatmap_id')
            ->leftJoin('osu_beatmapsets AS bs', 'bs.beatmapset_id', '=', 'b.beatmapset_id')
            ->leftJoin('phpbb_users AS u', 'u.user_id', '=', 'h.user_id')
            ->leftJoin('phpbb_users AS d', 'd.user_id', '=', 'h.decided_by')
            ->where('h.status', $status)
            ->select([
                'h.*',
                's.data AS score_data', 's.accuracy', 's.total_score', 's.legacy_total_score', 's.max_combo', 's.has_replay',
                's.legacy_score_id', 's.ended_at',
                'b.version AS diff', 'b.difficultyrating AS stars', 'b.beatmapset_id',
                'bs.artist', 'bs.title',
                'u.username', 'u.user_warnings', 'u.country_acronym',
                'd.username AS decided_by_name',
            ]);
        if ($userId !== null) {
            $query->where('h.user_id', $userId);
        }
        if ($reason !== null) {
            $query->whereRaw("JSON_SEARCH(h.reasons, 'one', ?, NULL, '$[*].code') IS NOT NULL", [$reason]);
        }
        // The page cursor: "<held_at unix>-<score id>".
        if ($before !== null && preg_match('/^(\d+)-(\d+)$/', $before, $m) === 1) {
            $at = Carbon::createFromTimestampUTC((int) $m[1]);
            $id = (int) $m[2];
            $query->where(fn ($q) => $oldestFirst
                ? $q->where('h.held_at', '>', $at)->orWhere(fn ($q) => $q->where('h.held_at', $at)->where('h.score_id', '>', $id))
                : $q->where('h.held_at', '<', $at)->orWhere(fn ($q) => $q->where('h.held_at', $at)->where('h.score_id', '<', $id)));
        }
        $rows = $query
            ->orderBy('h.held_at', $oldestFirst ? 'asc' : 'desc')
            ->orderBy('h.score_id', $oldestFirst ? 'asc' : 'desc')
            ->limit($limit + 1)
            ->get()
            ->map(static::describe(...))
            ->all();

        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $last = end($rows);
            $next = Carbon::parse($last->held_at, 'UTC')->getTimestamp().'-'.$last->score_id;
        }

        return ['rows' => $rows, 'next' => $next];
    }

    /** Every reason code in the table, for the filter (few: they're TomYum's checks). */
    public static function reasonCodes(): array
    {
        if (!static::ready()) {
            return [];
        }

        $codes = [];
        foreach (DB::table(static::TABLE)->where('status', 'held')->pluck('reasons') as $json) {
            foreach (json_decode((string) $json, true) ?? [] as $reason) {
                if (is_array($reason) && isset($reason['code'])) {
                    $codes[$reason['code']] = $reason['text'] ?? $reason['code'];
                }
            }
        }
        ksort($codes);

        return $codes;
    }

    /**
     * Held plays only the game server has: stable Relax/Autopilot plays aren't copied to the website, so they have no row
     * in the table. Asked from TomYum (its list of every held play; the ones without a website id). Empty when it can't
     * be reached.
     *
     * @return list<object>
     */
    public static function serverOnly(?User $actor, ?int $userId): array
    {
        try {
            $response = (new TomYumAdmin($actor))->get('/held-scores', array_filter(['userId' => $userId, 'limit' => 200], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            log_error($e);

            return [];
        }
        if (!$response->successful()) {
            return [];
        }

        $field = fn (array $item, string $camel, string $snake) => $item[$camel] ?? $item[$snake] ?? null;
        $rows = [];
        foreach ($response->json('items') ?? [] as $item) {
            if (!is_array($item) || $field($item, 'id', 'id') !== null || $field($item, 'tomyumScoreId', 'tomyum_score_id') === null) {
                continue;
            }
            $rows[] = (object) [
                'tomyum_score_id' => (int) $field($item, 'tomyumScoreId', 'tomyum_score_id'),
                'user_id' => (int) $field($item, 'userId', 'user_id'),
                'beatmap_id' => (int) $field($item, 'beatmapId', 'beatmap_id'),
                'mode' => $field($item, 'mode', 'mode'),
                'mods' => $field($item, 'mods', 'mods'),
                'score' => $field($item, 'score', 'score'),
                'accuracy' => $field($item, 'accuracy', 'accuracy'),
                'would_be_pp' => $field($item, 'wouldBePp', 'would_be_pp'),
                'reasons' => array_values(array_filter(array_map(
                    fn ($r) => is_array($r) ? ['code' => (string) ($r['code'] ?? ''), 'text' => (string) ($r['text'] ?? $r['code'] ?? '')] : null,
                    (array) ($field($item, 'reasons', 'reasons') ?? []),
                ))),
                'held_at' => $field($item, 'heldAt', 'held_at'),
            ];
        }
        if ($rows === []) {
            return [];
        }

        $users = DB::table('phpbb_users')->whereIn('user_id', array_column($rows, 'user_id'))->pluck('username', 'user_id');
        $maps = DB::table('osu_beatmaps AS b')->leftJoin('osu_beatmapsets AS bs', 'bs.beatmapset_id', '=', 'b.beatmapset_id')
            ->whereIn('b.beatmap_id', array_column($rows, 'beatmap_id'))
            ->get(['b.beatmap_id', 'b.version', 'bs.artist', 'bs.title'])->keyBy('beatmap_id');
        foreach ($rows as $row) {
            $row->username = $users[$row->user_id] ?? null;
            $row->mode = static::SERVER_MODES[(int) $row->mode] ?? "mode {$row->mode}";
            $row->accuracy = $row->accuracy === null || (float) $row->accuracy <= 0 ? null : (float) $row->accuracy;
            $map = $maps[$row->beatmap_id] ?? null;
            $row->map = $map === null
                ? "beatmap #{$row->beatmap_id}"
                : (presence($map->artist) === null ? '' : "{$map->artist} - ")."{$map->title} [{$map->version}]";
            // TomYum sends stable's mod bits; the website's way of writing them (HDDT, HDRX).
            $row->mods = match (true) {
                is_int($row->mods) || (is_string($row->mods) && ctype_digit($row->mods)) => implode('', app('mods')->bitsetToIds((int) $row->mods)),
                is_array($row->mods) => implode('', $row->mods),
                default => (string) ($row->mods ?? ''),
            };
        }

        return $rows;
    }

    private static function describe(object $row): object
    {
        $data = json_decode((string) ($row->score_data ?? ''), true) ?? [];
        $row->mods = implode('', array_map(fn ($mod) => $mod['acronym'] ?? '', $data['mods'] ?? []));
        $row->reasons = array_values(array_filter(
            array_map(fn ($reason) => is_array($reason)
                ? ['code' => (string) ($reason['code'] ?? ''), 'text' => (string) ($reason['text'] ?? $reason['code'] ?? '')]
                : ['code' => '', 'text' => (string) $reason], json_decode((string) $row->reasons, true) ?? []),
            fn ($reason) => $reason['text'] !== '',
        ));
        $row->ruleset = static::RULESETS[$row->ruleset_id] ?? (string) $row->ruleset_id;
        $row->map = $row->title === null
            ? "beatmap #{$row->beatmap_id}"
            : (presence($row->artist) === null ? '' : "{$row->artist} - ")."{$row->title} [{$row->diff}]";
        $row->score_missing = $row->score_data === null;

        return $row;
    }
}
