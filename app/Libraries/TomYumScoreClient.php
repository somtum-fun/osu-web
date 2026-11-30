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
 * Lazer plays: the build their score token matched (TomYumLazerBuilds): TumThai, TumThai!Next, or "Lazer" for any
 * other or unmatched build. Stable plays: the client build TomYum recorded with the play, when it did; older plays
 * have none.
 *
 * Shape: ['name' => string, 'build' => ?string] (build null = not recorded).
 */
class TomYumScoreClient
{
    /** Stable builds from these years are the 2012-era legacy client. */
    private const LEGACY_YEARS = [2008, 2015];

    public static function forScore(SoloScore $score): array
    {
        if ($score->legacy_score_id === null) {
            return static::lazer($score->build_id === null || $score->build_id === 0 ? null : $score->build);
        }

        return static::stable(static::recordedStableBuild($score));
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
     * @param ?array{version?: ?string, stream?: ?string} $recorded the client build TomYum recorded for the play
     */
    public static function stable(?array $recorded): array
    {
        $version = presence($recorded['version'] ?? null);
        if ($version === null) {
            return ['name' => 'Stable', 'build' => null];
        }

        if (stripos($version, 'somtum') !== false) {
            $stream = presence($recorded['stream'] ?? null);

            return ['name' => 'Somtum.Client', 'build' => $stream === null ? $version : "{$version} · {$stream}"];
        }

        if (preg_match('/^b?(\d{4})\d{4}/', $version, $m) === 1) {
            $year = (int) $m[1];
            if ($year >= static::LEGACY_YEARS[0] && $year <= static::LEGACY_YEARS[1]) {
                return ['name' => 'Legacy (2012)', 'build' => $version];
            }
        }

        return ['name' => 'Stable', 'build' => $version];
    }

    /**
     * The client build TomYum recorded for a stable play. Not recorded yet (the TomYum side is in progress): every
     * stable play reads as "Stable", "Build not recorded".
     */
    private static function recordedStableBuild(SoloScore $score): ?array
    {
        return null;
    }
}
