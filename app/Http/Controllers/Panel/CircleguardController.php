<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Libraries\TomYumCircleguardChecks;
use App\Libraries\TomYumReports;
use App\Models\User;
use App\Models\UserReport;
use Auth;
use Request;

/**
 * TomYum: circleguard's evidence for staff. A player's checks (every play circleguard looked at: verdict, play, what fired,
 * when) and one check's evidence (the cursor path image with the flagged moments, the measured values, a copied replay's
 * original), as the game server kept them when the check ran. The moderation here is the GMT panel's own (restrict /
 * unrestrict, the report queue); nothing new.
 */
class CircleguardController extends Controller
{
    public function __construct()
    {
        parent::__construct();

        $this->middleware(function ($request, $next) {
            $this->ensure(static::canUseGmt(Auth::user()));

            return $next($request);
        });
    }

    public function index()
    {
        $name = presence(trim((string) Request::input('player')));
        $player = $name === null ? null : (ctype_digit($name) ? User::find((int) $name) : User::lookupWithHistory($name, 'username'));
        $flagged = Request::boolean('flagged');

        return ext_view('panel.circleguard.index', [
            'name' => $name,
            'player' => $player,
            'flagged' => $flagged,
            'ready' => TomYumCircleguardChecks::ready(),
            'checks' => $player === null ? [] : TomYumCircleguardChecks::forUser($player->getKey(), $flagged),
            'counts' => $player === null ? null : TomYumCircleguardChecks::counts($player->getKey()),
            'problem' => $name !== null && $player === null ? "There's no player called \"{$name}\"." : null,
        ]);
    }

    public function show(string $check)
    {
        $check = TomYumCircleguardChecks::find((int) $check) ?? abort(404);
        $target = User::find($check->user_id);
        // The BanchoBot report this check filed (its comments name the score), for the report queue's take/resolve.
        $reports = $target === null ? collect() : TomYumReports::withStates(
            UserReport::with('reporter')
                ->where('user_id', $target->getKey())
                ->where('comments', 'like', "%score {$check->score_id}%")
                ->orderByDesc('report_id')
                ->limit(10)
                ->get(),
        );

        return ext_view('panel.circleguard.show', [
            'check' => $check,
            'target' => $target,
            'nameMatches' => $target !== null && $target->username === $check->username,
            'canModerate' => $target !== null && static::canModerate($target),
            'scoreLinks' => TomYumCircleguardChecks::scoreLinks($check->score_id),
            'reference' => TomYumCircleguardChecks::reference($check->evidence?->reference),
            'others' => TomYumCircleguardChecks::sameScore($check),
            'reports' => $reports,
        ]);
    }

    public function image(string $check)
    {
        $png = TomYumCircleguardChecks::image((int) $check) ?? abort(404);

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=86400',
            'Content-Disposition' => 'inline; filename="circleguard-'.(int) $check.'.png"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
