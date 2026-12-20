<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers\Solo;

use App\Http\Controllers\Controller as BaseController;
use App\Libraries\ClientCheck;
use App\Models\ScoreToken;
use App\Models\Solo\Score;
use App\Transformers\ScoreTransformer;
use DB;

class ScoresController extends BaseController
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function store($beatmapId, $tokenId)
    {
        $request = \Request::instance();
        // TomYum: no submission while an app that can tap the screen for the player is on (TumThai on Android).
        \App\Libraries\TomYumLazerClient::refuseGestureApps($request, auth()->user(), 'solo submit');
        $clientTokenData = ClientCheck::parseToken($request);
        // TomYum: an impossible play is refused as before; what was sent is kept for staff (after the transaction, which
        // the refusal rolls back).
        $usedToken = null;
        try {
        $score = DB::transaction(function () use ($beatmapId, $request, $tokenId, &$usedToken) {
            $user = auth()->user();
            $scoreToken = ScoreToken::where([
                'beatmap_id' => $beatmapId,
                'user_id' => $user->getKey(),
            ])->lockForUpdate()->findOrFail($tokenId);
            $usedToken = $scoreToken;

            // TomYum: an osu!dan map's play must have finished with the Classic mod too (and a token from
            // before its map joined a course has to meet the same rule).
            \App\Libraries\TomYumDan::refuseLazerWithoutClassic($scoreToken->beatmap_id, $request->input('mods') ?? []);
            // TomYum: and without a pause (osu!dan's leaderboards are for dan plays only).
            \App\Libraries\TomYumDan::refuseLazerPaused($scoreToken->beatmap_id, $request->input('pauses'));
            // TomYum: and following the course's other rules (mode, mods, accuracy).
            \App\Libraries\TomYumDan::refuseLazerBreakingRules(
                $scoreToken->beatmap_id,
                (int) $scoreToken->ruleset_id,
                (bool) $request->input('passed'),
                (array) ($request->input('mods') ?? []),
                (array) ($request->input('statistics') ?? []),
            );

            $beatmapsetApprovedAt = $scoreToken->beatmap?->beatmapset?->approved_date;
            if ($beatmapsetApprovedAt !== null && $scoreToken->created_at->isBefore($beatmapsetApprovedAt)) {
                abort(422, 'beatmapset state has been updated');
            }

            // return existing score otherwise (assuming duplicated submission)
            if ($scoreToken->score_id === null) {
                $params = Score::extractParams($request->all(), $scoreToken);
                $score = Score::createFromJsonOrExplode($params);
                $scoreToken->fill(['score_id' => $score->getKey()])->saveOrExplode();
            } else {
                // assume score exists and is valid
                $score = $scoreToken->score;
            }

            return $score;
        });
        } catch (\App\Exceptions\TomYumImpossibleScoreException $e) {
            \App\Libraries\TomYumScoreEvidence::recordLazer($e, $request, auth()->id());

            throw $e;
        }

        if ($score->wasRecentlyCreated) {
            $validationResult = ClientCheck::validateToken($clientTokenData, scoreId: $score->getKey());

            if ($validationResult !== null && $validationResult !== ClientCheck::SUCCESS) {
                $score->update(['ranked' => false]);
                abort(422, $validationResult);
            }

            $score->queueForProcessing();
            \App\Libraries\TomYumScoreProvenance::recordLazer($score, $usedToken, $request);

            // TomYum: a custom ruleset's ranked pass counts in its rankings straight away (ppy's processor
            // leaves custom rulesets alone, so nothing else refreshes them).
            if ($score->passed && $score->ranked && \App\Libraries\TomYumCustomRulesets::isCustomId($score->ruleset_id)) {
                \App\Libraries\TomYumCustomRulesetScores::rankingsChanged((int) $score->ruleset_id);
                // Its pp, from Pla-ra (the rankings are worked out again once it's in).
                dispatch(new \App\Jobs\TomYumCustomRulesetPp($score->getKey()));
            }
        }

        return json_item($score, new ScoreTransformer(false));
    }
}
