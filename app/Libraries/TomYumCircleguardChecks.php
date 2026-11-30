<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Solo\Score;
use App\Models\User;
use DB;
use Illuminate\Support\Facades\Schema;

/**
 * TomYum: what circleguard found on each play, as the game server's circleguard plugin kept it when the check ran
 * (tomyum_circleguard_checks; flagged plays' moments and image in tomyum_circleguard_evidence). Read-only here.
 */
class TomYumCircleguardChecks
{
    /** The plugin numbers Relax/Autopilot plays (TomYum's own) from here (its ModeScores.IdOffset). */
    public const MODE_SCORE_OFFSET = 10_000_000_000;

    public const ACTIONS = [
        'none' => 'nothing',
        'reported' => 'reported',
        'restricted' => 'restricted',
        'unchecked' => "couldn't check",
    ];

    public const PASSES = [0 => '/scan', 1 => 'this server', 2 => "osu!'s top plays"];

    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('tomyum_circleguard_checks');
    }

    /** A player's checks, newest first ($flaggedOnly: reported, restricted or with evidence). */
    public static function forUser(int $userId, bool $flaggedOnly = false, int $limit = 200): array
    {
        if (!static::ready()) {
            return [];
        }
        $query = DB::table('tomyum_circleguard_checks')
            ->select(['id', 'score_id', 'beatmap_id', 'ruleset', 'mods', 'stable', 'map', 'accuracy', 'pp', 'pass', 'risk', 'restrict_risk', 'ml_probability', 'action', 'requested_by', 'reasons', 'has_evidence', 'created_at'])
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->limit($limit);
        if ($flaggedOnly) {
            $query->where(fn ($q) => $q->whereIn('action', ['reported', 'restricted'])->orWhere('has_evidence', true));
        }

        return array_map(static::decode(...), $query->get()->all());
    }

    /** How many checks a player has, and how many of them reported or restricted. */
    public static function counts(int $userId): array
    {
        if (!static::ready()) {
            return ['all' => 0, 'flagged' => 0];
        }
        $row = DB::table('tomyum_circleguard_checks')
            ->where('user_id', $userId)
            ->selectRaw("COUNT(*) AS `all`, SUM(action IN ('reported', 'restricted')) AS flagged")
            ->first();

        return ['all' => (int) ($row->all ?? 0), 'flagged' => (int) ($row->flagged ?? 0)];
    }

    /** One check with its evidence (moments, reference, histogram; not the image), or null. */
    public static function find(int $id): ?object
    {
        if (!static::ready()) {
            return null;
        }
        $check = DB::table('tomyum_circleguard_checks')->find($id);
        if ($check === null) {
            return null;
        }
        $check = static::decode($check);
        $check->verdict = json_decode($check->verdict ?? 'null', true) ?? [];
        $evidence = DB::table('tomyum_circleguard_evidence')
            ->select(['moments', 'moments_total', 'reference', 'frametime_histogram', 'image_bytes', 'created_at'])
            ->where('check_id', $id)
            ->first();
        $check->evidence = $evidence === null ? null : (object) [
            'moments' => json_decode($evidence->moments, true) ?? [],
            'moments_total' => (int) $evidence->moments_total,
            'reference' => json_decode($evidence->reference ?? 'null', true),
            'histogram' => json_decode($evidence->frametime_histogram ?? 'null', true) ?? [],
            'image_bytes' => (int) $evidence->image_bytes,
        ];

        return $check;
    }

    /** The other checks of the same score (both passes, /scan), oldest first. */
    public static function sameScore(object $check): array
    {
        return array_map(static::decode(...), DB::table('tomyum_circleguard_checks')
            ->select(['id', 'pass', 'risk', 'action', 'has_evidence', 'created_at', 'requested_by'])
            ->where('score_id', $check->score_id)
            ->where('id', '<>', $check->id)
            ->orderBy('id')
            ->limit(20)
            ->get()->all());
    }

    /** A check's PNG, or null. */
    public static function image(int $id): ?string
    {
        if (!static::ready()) {
            return null;
        }

        return DB::table('tomyum_circleguard_evidence')->where('check_id', $id)->value('image');
    }

    /** Where a play's page and replay are: [page url, .osr download url]. */
    public static function scoreLinks(int $scoreId): array
    {
        if ($scoreId >= static::MODE_SCORE_OFFSET) {
            $tomyumId = $scoreId - static::MODE_SCORE_OFFSET;

            return [route('scores.tomyum', ['score' => $tomyumId]), route('scores.tomyum.download', ['score' => $tomyumId])];
        }

        return [route('scores.show', ['score' => $scoreId]), route('scores.download', ['score' => $scoreId])];
    }

    /**
     * The top play a check compared with: who and where. osu!'s and Akatsuki's plays (the plugin marks their names)
     * link out; ours link to the score, its replay and the player (by the score, else by name).
     */
    public static function reference(?array $reference): ?array
    {
        if ($reference === null) {
            return null;
        }
        $name = (string) ($reference['username'] ?? '');
        $scoreId = (int) ($reference['score_id'] ?? 0);
        $base = [
            'name' => $name,
            'score_id' => $scoreId,
            'distance' => (float) ($reference['distance'] ?? 0),
            'matched' => (bool) ($reference['matched'] ?? false),
            'overlaid' => (bool) ($reference['overlaid'] ?? false),
            'page' => null,
            'download' => null,
            'user' => null,
            'source' => 'here',
        ];
        if (str_ends_with($name, ' (osu!)')) {
            return ['source' => 'osu!', 'page' => "https://osu.ppy.sh/scores/osu/{$scoreId}"] + $base;
        }
        if (str_ends_with($name, ' (akatsuki)')) {
            return ['source' => 'Akatsuki'] + $base;
        }
        [$page, $download] = static::scoreLinks($scoreId);
        $userId = $scoreId < static::MODE_SCORE_OFFSET ? Score::whereKey($scoreId)->value('user_id') : null;
        $user = $userId !== null ? User::find($userId) : User::lookup($name, 'username');

        return ['page' => $page, 'download' => $download, 'user' => $user] + $base;
    }

    private static function decode(object $row): object
    {
        $row->reasons = json_decode($row->reasons ?? '[]', true) ?? [];
        if (isset($row->score_id)) {
            $row->score_id = (int) $row->score_id;
        }

        return $row;
    }
}
