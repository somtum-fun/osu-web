<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Build;
use App\Models\Solo\Score as SoloScore;

/**
 * TomYum: which client set a play, for the score page's "Played on" (name, plus the exact build when hovered).
 *
 * Lazer plays use the matched release, native osu!droid data or the recorded Morasooma session.
 * Stable plays use the client build TomYum recorded with the play, when available.
 *
 * Shape: ['name' => string, 'build' => ?string] (build null = not recorded; the hover text).
 */
class TomYumScoreClient
{
    /** Stable builds from these years are the legacy client ("Legacy (<year>)"). */
    private const LEGACY_YEARS = [2008, 2015];

    public static function forScore(SoloScore $score): array
    {
        if ($score->legacy_score_id === null) {
            if ($score->build_id !== null && $score->build_id !== 0) {
                return static::lazer($score->build);
            }

            // Native osu!droid submissions use the solo score format. TumThai can play DR
            // too, so require the Android plugin's extra hit counts before labelling it.
            $raw = $score->getRawOriginal('data');
            if ($score->ruleset_id === 0 && is_string($raw) && str_contains($raw, '"droid_statistics"')) {
                $data = json_decode($raw, true);
                if (is_array($data['droid_statistics'] ?? null)
                    && is_array($data['mods'] ?? null)
                    && in_array('DR', array_column($data['mods'], 'acronym'), true)) {
                    return ['name' => 'osu!droid', 'build' => null];
                }
            }

            return static::recordedMorasooma($score) ?? static::lazer(null);
        }

        $recorded = static::recordedStableBuild($score);

        return static::stable($recorded['build'] ?? null, $recorded['kind'] ?? null);
    }

    private static function recordedMorasooma(SoloScore $score): ?array
    {
        if (!$score->getKey()) {
            return null;
        }

        // Partner builds have no osu_builds entry. Only use the snapshot saved with this play.
        $row = $score->getConnection()->table(TomYumScoreProvenance::TABLE)
            ->where('score_source', 'lazer')
            ->where('score_id', $score->getKey())
            ->where('user_id', $score->user_id)
            ->where('client_family', 'partner:morasooma')
            ->first(['ac_snapshot_json']);
        if ($row === null) {
            return null;
        }

        // Only expose the version, never the raw client label or other session metadata.
        $env = json_decode((string) $row->ac_snapshot_json, true)['env'] ?? null;
        $label = is_string($env) ? TomYumClientUnlock::parseGuardEnv($env)['client'] ?? '' : '';
        $matched = preg_match('/\AMorasooma (\d{4}\.\d{3,4}\.\d{1,6}(?:-[a-zA-Z0-9._-]{1,32})?)\z/', $label, $matches);

        return ['name' => 'Morasooma', 'build' => $matched === 1 ? $matches[1] : null];
    }

    public static function lazer(?Build $build): array
    {
        $name = match ($build?->stream_id) {
            TomYumLazerBuilds::STREAMS['lazer'] => 'TumThai',
            TomYumLazerBuilds::STREAMS['lazer_next'] => 'TumThai!Next',
            default => 'Lazer',
        };

        return ['name' => $name, 'build' => presence($build?->version)];
    }

    /**
     * A stable play's label from the client build TomYum recorded (tomyum_score_clients; null: not recorded) and
     * the kind it decided (somtum-client, legacy or stable).
     *
     * TomYum's kind wins: rebuilt legacy clients carry "somtum" in their version too. Without a kind it is worked
     * out the same way, legacy first: a 2008-2015 build (b337, b1844.test, b20140909.11cuttingedge) is legacy,
     * labelled with its year when the name has a date; then "somtum" means our stable client, Somtum.Client, shown as "Stable client" (b20261118.1somtum17 =
     * stable40, b20261118somtum17cuttingedge = cuttingedge); anything else is plain stable.
     */
    public static function stable(?string $build, ?string $kind = null): array
    {
        $build = presence($build);
        if ($build === null) {
            return ['name' => 'Stable', 'build' => null];
        }

        $year = preg_match('/^b?(\d{4})\d{4}(?!\d)/', $build, $m) === 1 ? (int) $m[1] : null;
        $kind ??= match (true) {
            $year !== null && $year >= static::LEGACY_YEARS[0] && $year <= static::LEGACY_YEARS[1] => 'legacy',
            // Before date-named builds: b337, b1844.test.
            $year === null && preg_match('/^b\d{1,5}(?!\d)/', $build) === 1 => 'legacy',
            stripos($build, 'somtum') !== false => 'somtum-client',
            default => 'stable',
        };

        return match ($kind) {
            'somtum-client' => [
                'name' => 'Stable client',
                'build' => $build.' · '.(str_ends_with(strtolower($build), 'cuttingedge') ? 'cuttingedge' : 'stable40'),
            ],
            'legacy' => ['name' => $year === null ? 'Legacy' : "Legacy ({$year})", 'build' => $build],
            default => ['name' => 'Stable', 'build' => $build],
        };
    }

    /** The client build and kind TomYum recorded for a stable play (new plays only; older ones have none). */
    private static function recordedStableBuild(SoloScore $score): ?array
    {
        $row = \DB::table('tomyum_score_clients')->where('score_id', $score->getKey())->first(['build', 'kind']);

        return $row === null ? null : ['build' => $row->build, 'kind' => $row->kind];
    }
}
