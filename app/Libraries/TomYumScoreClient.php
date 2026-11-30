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
 * Shape: ['name' => string, 'build' => ?string] (build null = not recorded; the hover text).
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
     * A stable play's label from the raw client build string TomYum recorded (null: not recorded).
     *
     * Somtum.Client builds carry "somtum" (b20261118.1somtum17 = stable40, b20261118somtum17cuttingedge =
     * cuttingedge). Legacy builds are the 2008-2015 ones (b337, b1844.test, b20140909.11cuttingedge: "cuttingedge"
     * alone doesn't make a Somtum.Client build). Anything else is plain stable.
     */
    public static function stable(?string $version): array
    {
        $version = presence($version);
        if ($version === null) {
            return ['name' => 'Stable', 'build' => null];
        }

        if (stripos($version, 'somtum') !== false) {
            $stream = str_ends_with(strtolower($version), 'cuttingedge') ? 'cuttingedge' : 'stable40';

            return ['name' => 'Somtum.Client', 'build' => "{$version} · {$stream}"];
        }

        $legacy = preg_match('/^b?(\d{4})\d{4}(?!\d)/', $version, $m) === 1
            ? (int) $m[1] >= static::LEGACY_YEARS[0] && (int) $m[1] <= static::LEGACY_YEARS[1]
            // Before date-named builds: b337, b1844.test.
            : preg_match('/^b\d{1,5}(?!\d)/', $version) === 1;

        return ['name' => $legacy ? 'Legacy (2012)' : 'Stable', 'build' => $version];
    }

    /**
     * The raw client build string TomYum recorded for a stable play. Not recorded yet (the TomYum side is in
     * progress): every stable play reads as "Stable", "Build not recorded".
     */
    private static function recordedStableBuild(SoloScore $score): ?string
    {
        return null;
    }
}
