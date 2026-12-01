<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Exceptions\TomYumImpossibleScoreException;
use App\Models\Build;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TomYum: impossible lazer submissions kept for staff (tomyum_score_evidence, shared with the game server, which writes
 * stable's). The player is refused as before; this only keeps the raw submission and what broke, capped per player and
 * deduplicated, for 14 days. The game server logs the records in the staff log and deletes them when they expire; the
 * panel lists them and staff dismiss them there.
 */
class TomYumScoreEvidence
{
    public const TABLE = 'tomyum_score_evidence';

    /** Kept this long, then the game server deletes them. */
    public const DAYS = 14;

    /** Per player: open records at once, and new ones per UTC day. Over either the play is only refused. */
    public const MAX_OPEN = 20;

    public const MAX_PER_DAY = 10;

    /** The raw submission is cut here (a real one is a few KB). */
    public const MAX_PAYLOAD = 65536;

    /**
     * Keeps an impossible lazer submission. Never throws: the refusal is what matters, the record is best effort.
     */
    public static function recordLazer(TomYumImpossibleScoreException $e, Request $request, int $userId): void
    {
        try {
            if (!Schema::hasTable(static::TABLE)) {
                return;
            }
            $score = $e->score;

            $open = DB::table(static::TABLE)->where('user_id', $userId)->where('status', 'open')->count();
            $today = DB::table(static::TABLE)->where('user_id', $userId)->where('created_at', '>=', Carbon::now('UTC')->startOfDay())->count();
            if ($open >= static::MAX_OPEN || $today >= static::MAX_PER_DAY) {
                return;
            }

            $body = $request->all();
            $canonical = json_encode(static::sorted($body), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
            if (strlen($payload) > static::MAX_PAYLOAD) {
                $payload = substr($payload, 0, static::MAX_PAYLOAD)."\n… (cut at ".static::MAX_PAYLOAD.' bytes)';
            }

            DB::table(static::TABLE)->insertOrIgnore([
                'user_id' => $userId,
                'client' => 'lazer',
                'ruleset_id' => (int) ($score?->ruleset_id ?? $request->input('ruleset_id') ?? 0),
                'game_mode' => null,
                'beatmap_id' => $score?->beatmap_id,
                'beatmap_md5' => $score?->beatmap?->checksum,
                'reason' => mb_substr($e->getMessage(), 0, 512),
                'code' => $e->evidenceCode,
                'details' => json_encode($e->details, JSON_PARTIAL_OUTPUT_ON_ERROR),
                'payload' => $payload,
                'payload_sha256' => hash('sha256', "{$score?->beatmap_id}|{$canonical}"),
                'client_info' => static::clientInfo($score?->build_id),
                'ip' => $request->ip(),
                'has_replay' => false,
                'created_at' => Carbon::now('UTC'),
                'expires_at' => Carbon::now('UTC')->addDays(static::DAYS),
            ]);
        } catch (\Throwable $error) {
            log_error($error);
        }
    }

    /** Codes' labels for the panel's filter (stable's are the game server's). */
    public const CODES = [
        'lazer.accuracy' => 'Accuracy or rank doesn\'t match the hits',
        'lazer.bonus' => 'Too many bonus hits',
        'lazer.combo' => 'Impossible combo',
        'lazer.counts' => 'Impossible hit counts',
        'lazer.length' => 'Passed faster than the map',
        'lazer.score' => 'Impossible score',
        'lazer.speed' => 'Impossible speed setting',
        'stable.map' => 'More than the map has room for',
        'stable.mods' => 'Mods no client sends',
        'stable.values' => 'Values no client sends',
    ];

    public static function ready(): bool
    {
        return Schema::hasTable(static::TABLE);
    }

    /** @return array{open: int, dismissed: int} */
    public static function counts(): array
    {
        $counts = ['open' => 0, 'dismissed' => 0];
        if (!static::ready()) {
            return $counts;
        }
        foreach (DB::table(static::TABLE)->select('status', DB::raw('COUNT(*) AS n'))->groupBy('status')->get() as $row) {
            $counts[$row->status] = (int) $row->n;
        }

        return $counts;
    }

    /**
     * One page of records, newest first.
     *
     * @return array{rows: list<object>, next: ?int}
     */
    public static function list(string $status, ?int $userId, ?string $code, ?int $before, int $limit = 50): array
    {
        if (!static::ready()) {
            return ['rows' => [], 'next' => null];
        }
        $query = DB::table(static::TABLE.' AS e')
            ->leftJoin('osu_beatmaps AS b', 'b.beatmap_id', '=', 'e.beatmap_id')
            ->leftJoin('osu_beatmapsets AS bs', 'bs.beatmapset_id', '=', 'b.beatmapset_id')
            ->leftJoin('phpbb_users AS u', 'u.user_id', '=', 'e.user_id')
            ->leftJoin('phpbb_users AS d', 'd.user_id', '=', 'e.decided_by')
            ->where('e.status', $status)
            ->select(['e.*', 'b.version AS diff', 'bs.artist', 'bs.title', 'u.username', 'u.user_warnings', 'd.username AS decided_by_name']);
        if ($userId !== null) {
            $query->where('e.user_id', $userId);
        }
        if ($code !== null) {
            $query->where('e.code', $code);
        }
        if ($before !== null) {
            $query->where('e.id', '<', $before);
        }
        $rows = $query->orderByDesc('e.id')->limit($limit + 1)->get()->map(function ($row) {
            $row->details = array_values(array_filter((array) (json_decode((string) $row->details, true) ?? []), 'is_array'));
            $row->map = $row->title === null
                ? ($row->beatmap_id === null ? ($row->beatmap_md5 === null ? 'unknown map' : "map {$row->beatmap_md5}") : "beatmap #{$row->beatmap_id}")
                : (presence($row->artist) === null ? '' : "{$row->artist} - ")."{$row->title} [{$row->diff}]";
            $row->mods = static::mods($row);
            $row->code_label = static::CODES[$row->code] ?? $row->code;

            return $row;
        })->all();

        $next = null;
        if (count($rows) > $limit) {
            array_pop($rows);
            $next = (int) end($rows)->id;
        }

        return ['rows' => $rows, 'next' => $next];
    }

    /** The mods as sent: lazer's acronyms, or stable's bits from its score line (field 13 of the colon-separated line). */
    private static function mods(object $row): string
    {
        if ($row->client === 'lazer') {
            $body = json_decode((string) $row->payload, true);

            return is_array($body) ? implode('', array_column(array_filter((array) ($body['mods'] ?? []), 'is_array'), 'acronym')) : '';
        }
        $fields = explode(':', strtok((string) $row->payload, "\n") ?: '');

        return isset($fields[13]) && ctype_digit($fields[13]) ? implode('', app('mods')->bitsetToIds((int) $fields[13])) : '';
    }

    /** The TumThai build the play's token matched (TomYumLazerBuilds), when it did. */
    private static function clientInfo(?int $buildId): ?string
    {
        if ($buildId === null || $buildId === 0) {
            return null;
        }
        $build = Build::find($buildId);

        return $build === null ? null : mb_substr(TomYumScoreClient::lazer($build)['name'].' '.$build->version, 0, 255);
    }

    /** Keys sorted all the way down: the same submission sent twice dedupes even if a client orders it differently. */
    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(static::sorted(...), $value);
    }
}
