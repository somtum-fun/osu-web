<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers;

use App\Libraries\TomYumAdmin;
use App\Libraries\TomYumModeScores;
use App\Models\Solo\Score;

/**
 * TomYum: replay renders (o!rdr, through the game server, which the Discord bot's Render button and /render
 * use too) from score pages: ask for one with the player's skin, then follow it until the video's there.
 */
class TomYumRendersController extends Controller
{
    public function __construct()
    {
        parent::__construct();

        $this->middleware('auth', ['except' => ['watch']]);
    }

    /** POST /scores/{score}/render: a website score, or a Relax/Autopilot play (numbered from TomYumModeScores::ID_OFFSET). */
    public function store($scoreId)
    {
        $id = get_int($scoreId) ?? abort(404);
        $tomyumId = TomYumModeScores::tomyumId($id);
        if ($tomyumId === null) {
            Score::whereKey($id)->visibleUsers()->where('preserve', true)->firstOrFail();
            \App\Libraries\TomYumHeldScores::ensureVisible($id, \Auth::user());
        }
        if (static::hasDroidMod($id, $tomyumId)) {
            return response()->json([
                'render' => null,
                'error' => "o!rdr doesn't support osu!droid mod replays.",
            ]);
        }

        $response = (new TomYumAdmin(\Auth::user()))->post('/renders', [
            'scoreKey' => $tomyumId === null ? "web:{$id}" : "mode:{$tomyumId}",
            'requestedBy' => \Auth::id(),
        ]);
        abort_unless($response->successful(), 503, 'The game server is unavailable.');

        return $response->json();
    }

    private static function hasDroidMod(int $id, ?int $tomyumId): bool
    {
        if ($tomyumId === null) {
            return static::scoreHasDroid(Score::find($id));
        }

        $response = (new TomYumAdmin(\Auth::user()))->get("/mode-scores/{$tomyumId}");
        if (!$response->successful()) {
            return false;
        }
        $score = $response->json('score') ?? [];
        if (isset($score['osuWebScoreId']) && static::scoreHasDroid(Score::find((int) $score['osuWebScoreId']))) {
            return true;
        }
        foreach (app('mods')->bitsetToIds((int) ($score['mods'] ?? 0)) as $acronym) {
            if (strcasecmp((string) $acronym, 'DR') === 0) {
                return true;
            }
        }

        return false;
    }

    private static function scoreHasDroid(?Score $score): bool
    {
        if ($score === null) {
            return false;
        }
        $data = json_decode((string) $score->getRawOriginal('data'), true);
        foreach ($data['mods'] ?? [] as $mod) {
            $acronym = is_array($mod) ? ($mod['acronym'] ?? '') : (is_string($mod) ? $mod : '');
            if (strcasecmp((string) $acronym, 'DR') === 0) {
                return true;
            }
        }

        return false;
    }

    /** GET /scores/{score}/render: the play's rendered video, for the player under the score (anyone may watch). */
    public function watch($scoreId)
    {
        $id = get_int($scoreId) ?? abort(404);
        $tomyumId = TomYumModeScores::tomyumId($id);
        $response = (new TomYumAdmin(\Auth::user()))->get('/renders/watch', array_filter([
            'scoreKey' => $tomyumId === null ? "web:{$id}" : "mode:{$tomyumId}",
            // The viewer's own skin's render first, and whether it is theirs (their Render button goes then).
            'viewerId' => \Auth::id(),
        ], fn ($value) => $value !== null));
        abort_unless($response->successful(), 404);

        return $response->json();
    }

    /** GET /renders/{render}: where a render is (polled by the score page). */
    public function show($renderId)
    {
        $response = (new TomYumAdmin(\Auth::user()))->get('/renders/'.(get_int($renderId) ?? abort(404)));
        abort_unless($response->successful(), 404);

        return $response->json();
    }
}
