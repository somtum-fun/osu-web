<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Libraries\TomYumHeldScores;
use App\Libraries\TomYumScoreEvidence;
use App\Models\User;
use Auth;
use Request;

/**
 * TomYum: the plays kept back for review (GMT panel). The list is read from the website's table; approving or rejecting
 * one is the game server's (it shows or removes the play, writes the staff log and updates the row).
 */
class HeldScoresController extends Controller
{
    private const MAX_BULK = 100;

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
        $status = Request::input('status');
        $status = in_array($status, TomYumHeldScores::STATUSES, true) ? $status : 'held';
        $name = presence(trim((string) Request::input('player')));
        $player = $name === null ? null : (ctype_digit($name) ? User::find((int) $name) : User::lookupWithHistory($name, 'username'));
        $reason = presence(Request::input('reason'));
        $page = $name !== null && $player === null
            ? ['rows' => [], 'next' => null]
            : TomYumHeldScores::list($status, $player?->getKey(), $reason, presence(Request::input('before')));

        // Held on the game server only (stable Relax/Autopilot): counted on the waiting tab, listed there.
        $server = TomYumHeldScores::serverOnly(Auth::user(), null);
        $counts = TomYumHeldScores::counts();
        $counts['held'] += count($server);
        $serverRows = $status === 'held' && $reason === null && ($name === null || $player !== null)
            ? array_values(array_filter($server, fn ($row) => $player === null || $row->user_id === $player->getKey()))
            : [];

        return ext_view('panel.held.index', [
            'ready' => TomYumHeldScores::ready(),
            'status' => $status,
            'counts' => $counts,
            'name' => $name,
            'player' => $player,
            'reason' => $reason,
            'reasons' => TomYumHeldScores::reasonCodes(),
            'rows' => $page['rows'],
            'serverRows' => $serverRows,
            'next' => $page['next'],
            'problem' => $name !== null && $player === null ? "There's no player called \"{$name}\"." : null,
        ]);
    }

    public function decide(string $score)
    {
        return $this->decideOne('/held-scores/'.(int) $score, "play #{$score}");
    }

    /** A held play only the game server has (stable Relax/Autopilot), by its id there. */
    public function decideServer(string $score)
    {
        return $this->decideOne('/held-scores/tomyum/'.(int) $score, "game server play #{$score}");
    }

    private function decideOne(string $path, string $what)
    {
        $action = Request::input('action');
        if (!in_array($action, ['approve', 'reject'], true)) {
            return $this->back('error', 'Pick approve or reject.');
        }
        $reason = presence(trim((string) Request::input('reason')));
        if ($action === 'reject' && $reason === null) {
            return $this->back('error', 'Give a reason to reject a play.');
        }

        $response = $this->tomyum()->post("{$path}/{$action}", ['reason' => $reason ?? '']);
        if ($response->notFound()) {
            return $this->back('error', 'That play is no longer held (someone else decided, or it expired).');
        }
        if (!$response->successful()) {
            return $this->back('error', "The game server refused it (HTTP {$response->status()}).");
        }

        return $this->back('success', $action === 'approve'
            ? "Approved {$what}: it's shown now, with its pp."
            : "Rejected {$what}: it's removed.");
    }

    public function bulk()
    {
        $action = Request::input('action');
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) Request::input('ids', [])), fn ($id) => $id > 0)));
        $serverIds = array_values(array_unique(array_filter(array_map('intval', (array) Request::input('tomyum_ids', [])), fn ($id) => $id > 0)));
        $reason = presence(trim((string) Request::input('reason')));
        if (!in_array($action, ['approve', 'reject'], true) || ($ids === [] && $serverIds === [])) {
            return $this->back('error', 'Tick some plays and pick approve or reject.');
        }
        if (count($ids) + count($serverIds) > static::MAX_BULK) {
            return $this->back('error', 'At most '.static::MAX_BULK.' plays at once.');
        }
        if ($action === 'reject' && $reason === null) {
            return $this->back('error', 'Give a reason to reject plays.');
        }

        $response = $this->tomyum()->post('/held-scores/bulk', ['ids' => $ids, 'tomyumIds' => $serverIds, 'action' => $action, 'reason' => $reason ?? '']);
        if (!$response->successful()) {
            return $this->back('error', "The game server refused it (HTTP {$response->status()}).");
        }
        $done = $response->json('done') ?? count($ids);
        $skipped = count($ids) + count($serverIds) - (int) $done;

        return $this->back('success', ($action === 'approve' ? 'Approved' : 'Rejected')." {$done} play(s)"
            .($skipped > 0 ? " ({$skipped} were no longer held)" : '').'.');
    }

    /** Impossible submissions kept as evidence: refused for the player, kept for staff (never approved). */
    public function evidence()
    {
        $status = Request::input('status') === 'dismissed' ? 'dismissed' : 'open';
        $name = presence(trim((string) Request::input('player')));
        $player = $name === null ? null : (ctype_digit($name) ? User::find((int) $name) : User::lookupWithHistory($name, 'username'));
        $code = presence(Request::input('code'));
        $code = $code !== null && isset(TomYumScoreEvidence::CODES[$code]) ? $code : null;
        $before = ctype_digit((string) Request::input('before')) ? (int) Request::input('before') : null;
        $page = $name !== null && $player === null
            ? ['rows' => [], 'next' => null]
            : TomYumScoreEvidence::list($status, $player?->getKey(), $code, $before);

        return ext_view('panel.held.evidence', [
            'ready' => TomYumScoreEvidence::ready(),
            'status' => $status,
            'counts' => TomYumScoreEvidence::counts(),
            'heldWaiting' => TomYumHeldScores::counts()['held'],
            'name' => $name,
            'player' => $player,
            'code' => $code,
            'rows' => $page['rows'],
            'next' => $page['next'],
            'problem' => $name !== null && $player === null ? "There's no player called \"{$name}\"." : null,
        ]);
    }

    public function dismissEvidence(string $evidence)
    {
        $response = $this->tomyum()->post('/score-evidence/'.(int) $evidence.'/dismiss', ['reason' => presence(trim((string) Request::input('reason'))) ?? '']);
        if ($response->notFound()) {
            return $this->back('error', 'That record is gone or already dismissed.');
        }
        if (!$response->successful()) {
            return $this->back('error', "The game server refused it (HTTP {$response->status()}).");
        }

        return $this->back('success', "Dismissed record #{$evidence}.");
    }

    /** A stable record's replay, from the game server (lazer refusals have none). */
    public function evidenceReplay(string $evidence)
    {
        $response = $this->tomyum()->get('/score-evidence/'.(int) $evidence.'/replay');
        abort_unless($response->successful(), 404);

        return response($response->body(), 200, [
            'Content-Type' => 'application/x-osu-replay',
            'Content-Disposition' => 'attachment; filename="evidence-'.(int) $evidence.'.osr"',
        ]);
    }

    private function back(string $type, string $message)
    {
        // Back to the list as it was (tab, filters, page), this site only.
        $back = Request::input('back');
        $url = is_string($back) && str_starts_with($back, '/') && !str_starts_with($back, '//') && !str_starts_with($back, '/\\') ? $back : route('panel.gmt.held.index');

        return redirect($url)->with('panel_status', ['type' => $type, 'message' => $message, 'link' => null]);
    }
}
