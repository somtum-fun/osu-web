<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers;

use App\Enums\Ruleset;
use App\Models\Beatmap;
use App\Models\Beatmapset;
use App\Models\ScoreReplayStats;
use App\Models\Solo\Score;
use App\Transformers\ScoreTransformer;
use App\Transformers\UserCompactTransformer;
use Illuminate\Auth\AuthenticationException;

class ScoresController extends Controller
{
    const REPLAY_DOWNLOAD_COUNT_INTERVAL = 86400; // 1 day

    public function __construct()
    {
        parent::__construct();

        $this->middleware('auth', ['except' => [
            'download',
            'index',
            'show',
        ]]);

        $this->middleware('require-scopes:public');
    }

    private static function parseIdOrFail(string $id): int
    {
        if (ctype_digit($id)) {
            $ret = (int) $id;

            if ($ret > 0) {
                return $ret;
            }
        }

        abort(404, osu_trans('errors.scores.invalid_id'));
    }

    public function download($rulesetOrId, $legacyId = null)
    {
        $currentUser = \Auth::user();
        if (!is_api_request() && $currentUser === null) {
            throw new AuthenticationException('User is not logged in.');
        }

        // TomYum: a Relax/Autopilot play (lazer asks by the id the website gave it).
        if ($legacyId === null && ($tomyumId = \App\Libraries\TomYumModeScores::tomyumId($rulesetOrId)) !== null) {
            return app(TomYumScoresController::class)->download($tomyumId);
        }
        // TomYum: the same play by the number on its page (/scores/rx/{id}/download), for API clients.
        if (($tomyumId = \App\Libraries\TomYumModeScores::prefixedId($rulesetOrId, $legacyId)) !== null) {
            return app(TomYumScoresController::class)->download($tomyumId);
        }

        if ($legacyId === null) {
            $score = Score::where('has_replay', true)->findOrFail(static::parseIdOrFail($rulesetOrId));
        } else {
            // don't limit downloading replays of restricted users for review purpose
            $score = Score::where([
                'has_replay' => true,
                'legacy_score_id' => static::parseIdOrFail($legacyId),
                'ruleset_id' => Beatmap::MODES[$rulesetOrId] ?? abort(404, 'unknown ruleset name'),
            ])->firstOrFail();
        }

        // TomYum: a play held for review: only staff (reviewing it) get its replay.
        \App\Libraries\TomYumHeldScores::ensureVisible($score->getKey(), $currentUser);

        if (!is_api_request() && !from_app_url()) {
            return ujs_redirect(route('scores.show', ['score' => $score->getKey()]));
        }

        $file = $score->replayFile()?->get();
        if ($file === null) {
            abort(404);
        }

        if (
            $currentUser !== null
            && !$currentUser->isRestricted()
            && $currentUser->getKey() !== $score->user_id
            && ($currentUser->token()?->client->isPasswordClient() ?? false)
        ) {
            $countLock = \Cache::lock(
                "view:score_replay:{$score->getKey()}:{$currentUser->getKey()}",
                static::REPLAY_DOWNLOAD_COUNT_INTERVAL,
            );

            if ($countLock->get()) {
                $score->user->statistics($score->getMode(), true)->increment('replay_popularity');

                $currentMonth = format_month_column(new \DateTime());
                $score->user->replaysWatchedCounts()
                    ->firstOrCreate(['year_month' => $currentMonth], ['count' => 0])
                    ->incrementInstance('count');

                if (($legacyBestId = $score->legacy_best_id) !== null) {
                    $score->legacyReplayViewCount()
                        ->firstOrCreate(['score_id' => $legacyBestId], ['play_count' => 0])
                        ->incrementInstance('play_count');
                }

                ScoreReplayStats
                    ::firstOrCreate(['score_id' => $score->getKey()], ['user_id' => $score->user_id])
                    ->incrementInstance('watch_count');
            }
        }

        return response()->streamDownload(
            function () use ($file) {
                echo $file;
            },
            "solo-replay-{$score->getMode()}_{$score->beatmap_id}_{$score->getKey()}.osr",
            ['Content-Type' => 'application/x-osu-replay'],
        );
    }

    /**
     * Get Scores
     *
     * Returns all passed scores. Up to 1000 scores will be returned in order of oldest to latest.
     * Most recent scores will be returned if `cursor_string` parameter is not specified.
     *
     * Obtaining new scores that arrived after the last request can be done by passing `cursor_string`
     * parameter from the previous request.
     *
     * ---
     *
     * ### Response Format
     *
     * Field         | Type                          | Notes
     * ------------- | ----------------------------- | -----
     * scores        | [Score](#score)[]             | |
     * cursor_string | [CursorString](#cursorstring) | Same value as the request will be returned if there's no new scores
     *
     * @group Scores
     *
     * @queryParam ruleset The [Ruleset](#ruleset) to get scores for.
     * @queryParam cursor_string Next set of scores
     */
    public function index()
    {
        $params = \Request::all();
        $cursor = cursor_from_params($params);
        $isOldScores = false;
        if (isset($cursor['id']) && ($idFromCursor = get_int($cursor['id'])) !== null) {
            $currentMaxId = Score::max('id');
            $idDistance = $currentMaxId - $idFromCursor;
            if ($idDistance > $GLOBALS['cfg']['osu']['scores']['index_max_id_distance']) {
                abort(422, 'cursor is too old');
            }
            $isOldScores = $idDistance > 10_000;
        }

        $rulesetId = null;
        if (isset($params['ruleset'])) {
            $rulesetId = Beatmap::modeInt(get_string($params['ruleset']));

            if ($rulesetId === null) {
                abort(422, 'invalid ruleset parameter');
            }
        }

        return \Cache::remember(
            'score_index:'.($rulesetId ?? '').':'.json_encode($cursor),
            $isOldScores ? 600 : 5,
            function () use ($cursor, $isOldScores, $rulesetId) {
                $cursorHelper = Score::makeDbCursorHelper('old');
                $scoresQuery = Score::forListing()->limit(1_000);
                if ($rulesetId !== null) {
                    $scoresQuery->where('ruleset_id', $rulesetId);
                }
                if ($cursor === null || $cursorHelper->prepare($cursor) === null) {
                    // fetch the latest scores when no or invalid cursor is specified
                    // and reverse result to match the other query (latest score last)
                    $scores = array_reverse($scoresQuery->orderByDesc('id')->get()->all());
                } else {
                    $scores = $scoresQuery->cursorSort($cursorHelper, $cursor)->get()->all();
                }

                if ($isOldScores) {
                    $filteredScores = $scores;
                } else {
                    $filteredScores = [];
                    foreach ($scores as $score) {
                        // only return up to but not including the earliest unprocessed scores
                        if ($score->isProcessed()) {
                            $filteredScores[] = $score;
                        } else {
                            break;
                        }
                    }
                }

                return [
                    'scores' => json_collection($filteredScores, new ScoreTransformer(false)),
                    // return previous cursor if no result, assuming there's no new scores yet
                    ...cursor_for_response($cursorHelper->next($filteredScores) ?? $cursor),
                ];
            },
        );
    }

    /**
     * TomYum: a play's pp as Reprise counts it, for Reprise Lazer's results screen: {pp, ranked}. On a map that gives
     * pp, the play's (a Relax/Autopilot play's from TomYum); on one that doesn't, what it would be worth if it did
     * (ranked: false). pp is null while it's still being worked out (the client asks again) or for a fail.
     */
    public function tomyumPp($scoreId)
    {
        $score = Score::whereKey(static::parseIdOrFail($scoreId))
            ->visibleUsers()
            ->where('preserve', true)
            ->whereHas('beatmap')
            ->firstOrFail();
        \App\Libraries\TomYumHeldScores::ensureVisible($score->getKey(), auth('api')->user() ?? auth()->user());
        $beatmap = $score->beatmap;
        $ranked = in_array($beatmap->approved, [Beatmapset::STATES['ranked'], Beatmapset::STATES['approved']], true);
        // A custom lazer ruleset's play: its pp is Pla-ra's (scores.pp, null without pp); ranked when it counts on the
        // ruleset's boards (TomYumCustomRulesetScores goes by scores.ranked).
        if (\App\Libraries\TomYumCustomRulesets::isCustomId($score->ruleset_id)) {
            return ['pp' => $score->pp === null ? null : (float) $score->pp, 'ranked' => (bool) $score->ranked];
        }
        // Relax with Perfect timing or unranked companion mods (e.g. DA / custom DC speed on Catch/Taiko) is unranked.
        $acronyms = array_column($score->data->mods, 'acronym');
        $variant = in_array('RX', $acronyms, true) || in_array('AP', $acronyms, true);
        if (\App\Libraries\TomYumRankedModSettings::hasUnrankedRelaxSettings($score->data->mods)
            || ($variant && !Score::relaxCompanionModsRanked((int) $score->ruleset_id, $score->data->mods))) {
            return ['pp' => null, 'ranked' => false];
        }

        // A Relax/Autopilot play: its pp is TomYum's (Reprise's own rules); null until TomYum has taken it in.
        $tomyumId = null;
        $tomyumPp = null;
        if ($variant) {
            $admin = new \App\Libraries\TomYumAdmin();
            $response = $admin->get("/mode-scores/by-website/{$score->getKey()}");
            if ($response->successful() && ($tomyumId = $response->json('id')) !== null) {
                $tomyumPp = $admin->get("/mode-scores/{$tomyumId}")->json('score.pp');
            }
        }

        if ($ranked) {
            $pp = $variant ? ($tomyumId === null ? null : (float) $tomyumPp) : $score->pp;
        } else {
            $pp = $variant
                ? ($tomyumId === null ? null : \App\Libraries\TomYumModeScores::ppIfRanked(['mode' => (int) $tomyumId], $score->passed, $beatmap))
                : \App\Libraries\TomYumModeScores::ppIfRanked(['website' => $score->getKey()], $score->passed, $beatmap);
        }

        return ['pp' => $pp, 'ranked' => $ranked];
    }

    public function show($rulesetOrSoloId, $legacyId = null)
    {
        // TomYum: a Relax/Autopilot play, on its own page (or as json for lazer's results screen).
        // TomYum: also by the number on its page (/scores/rx/{id}, "ap" too), so API v2 clients can use that.
        $tomyumId = \App\Libraries\TomYumModeScores::prefixedId($rulesetOrSoloId, $legacyId);
        if ($tomyumId !== null || ($legacyId === null && ($tomyumId = \App\Libraries\TomYumModeScores::tomyumId($rulesetOrSoloId)) !== null)) {
            return is_json_request()
                ? (\App\Libraries\TomYumModeScores::one($tomyumId)[0] ?? abort(404))
                : ujs_redirect(route('scores.tomyum', ['score' => $tomyumId]));
        }

        if ($legacyId === null) {
            $scoreQuery = Score::whereKey(static::parseIdOrFail($rulesetOrSoloId));
        } else {
            $scoreQuery = Score::where([
                'ruleset_id' => Ruleset::tryFromName($rulesetOrSoloId) ?? abort(404, 'unknown ruleset name'),
                'legacy_score_id' => static::parseIdOrFail($legacyId),
            ]);
        }
        if (\Auth::user()?->isAdmin() !== true) {
            $scoreQuery->visibleUsers();
        }
        $score = $scoreQuery->whereHas('beatmap')->firstOrFail();
        // TomYum: a play held for review isn't shown until it's approved (staff see it, to review it).
        \App\Libraries\TomYumHeldScores::ensureVisible($score->getKey(), \Auth::user());

        // TomYum: a lazer Relax/Autopilot play is its mode's (TomYum's, with its pp and place): its page
        // is there. lazer's own requests (json) still get the website's score.
        if (!is_json_request() && !$score->isLegacy()) {
            $acronyms = array_column($score->data->mods, 'acronym');
            if (in_array('RX', $acronyms, true) || in_array('AP', $acronyms, true)) {
                $response = (new \App\Libraries\TomYumAdmin(\Auth::user()))->get("/mode-scores/by-website/{$score->getKey()}");
                if ($response->successful() && ($tomyumId = $response->json('id')) !== null) {
                    return ujs_redirect(route('scores.tomyum', ['score' => $tomyumId]));
                }
            }
        }

        $userIncludes = array_map(function ($include) {
            return "user.{$include}";
        }, UserCompactTransformer::CARD_INCLUDES);

        $scoreJson = json_item($score, new ScoreTransformer(), array_merge([
            'beatmap.max_combo',
            'beatmap.owners',
            'beatmap.user',
            'beatmapset',
            // TomYum: who made an imported map on osu! (its mappers have no accounts here).
            'beatmapset.tomyum_mappers',
            'rank_global',
            'replay_views',
            'room_summary',
            'tomyum_client',
        ], $userIncludes));

        if (is_json_request()) {
            return $scoreJson;
        }

        // TomYum: on a map without pp, what the play would be worth if it were ranked (greyed out on the page).
        $scoreJson['tomyum_pp_if_ranked'] = \App\Libraries\TomYumRankedModSettings::hasUnrankedRelaxSettings($score->data->mods)
            ? null
            : \App\Libraries\TomYumModeScores::ppIfRanked(['website' => $score->getKey()], $score->passed, $score->beatmap);

        // TomYum: the play's comments.
        $commentable = $score;
        $commentBundle = \App\Libraries\CommentBundle::forEmbed($commentable);

        return ext_view('scores.show', compact('score', 'scoreJson', 'commentBundle', 'commentable'));
    }
}
