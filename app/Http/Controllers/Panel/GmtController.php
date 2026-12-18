<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers\Panel;

use App\Libraries\TomYumAccount;
use App\Libraries\TomYumAppeals;
use App\Libraries\TomYumCountryStats;
use App\Libraries\TomYumReports;
use App\Models\User;
use App\Models\UserAccountHistory;
use App\Models\UserReport;
use Auth;
use Carbon\Carbon;
use DB;
use Request;

/**
 * GMT panel: restrict/unrestrict, silence, reports, chat logs and score removal. Restrictions and
 * silences are stored the way osu-web models them (user_warnings, account history); TomYum is told
 * to apply them in-game right away and logs every action.
 */
class GmtController extends Controller
{
    /** Silence lengths offered in the panel, in seconds. */
    public const SILENCE_LENGTHS = [
        600 => '10 minutes',
        3600 => '1 hour',
        21600 => '6 hours',
        86400 => '1 day',
        259200 => '3 days',
        604800 => '1 week',
        2592000 => '30 days',
    ];

    /** TomYum game modes (vanilla 0-3, relax +4, autopilot +8). */
    public const MODES = [
        0 => 'osu!',
        1 => 'osu!taiko',
        2 => 'osu!catch',
        3 => 'osu!mania',
        4 => 'osu! relax',
        5 => 'osu!taiko relax',
        6 => 'osu!catch relax',
        8 => 'osu! autopilot',
    ];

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
        $query = trim(Request::input('q') ?? '');
        $matches = [];
        if ($query !== '') {
            $exact = ctype_digit($query) ? User::find((int) $query) : User::lookup($query, 'username');
            if ($exact !== null) {
                return redirect(route('panel.gmt.users.show', ['user' => $exact->getKey()]));
            }
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query).'%';
            $matches = User::where('username', 'like', $like)->orderBy('username')->limit(25)->get();
        }

        // The report queue: open, being handled, or resolved.
        $reportView = Request::input('reports');
        $reportView = isset(TomYumReports::VIEWS[$reportView]) ? $reportView : TomYumReports::OPEN;
        $reports = TomYumReports::list($reportView);
        $entries = $this->moderationLog();

        return ext_view('panel.gmt.index', [
            'query' => $query,
            'matches' => $matches,
            'reports' => $reports,
            'reportView' => $reportView,
            'reportCounts' => TomYumReports::counts(),
            'handlers' => static::userNames(array_filter($reports->map(fn ($r) => $r->tomyumState?->handler_id)->all())),
            'entries' => $entries,
            'actors' => BnController::actorNames($entries),
            'targets' => static::userNames(array_column($entries, 'targetId')),
        ]);
    }

    /** A report in the queue: take it, resolve it (with an optional note) or open it again. */
    public function reportState(string $report)
    {
        $report = UserReport::findOrFail((int) $report);
        $action = (string) Request::input('action');
        $note = presence(mb_substr(trim((string) Request::input('note')), 0, 500));
        $me = Auth::user()->getKey();
        [$status, $summary] = match ($action) {
            'take' => [TomYumReports::TAKEN, 'Took report #'.$report->getKey()],
            'resolve' => [TomYumReports::RESOLVED, 'Resolved report #'.$report->getKey().($note === null ? '' : ": {$note}")],
            'reopen' => [TomYumReports::OPEN, 'Reopened report #'.$report->getKey()],
            default => abort(422),
        };
        TomYumReports::set($report->getKey(), $status, $status === TomYumReports::OPEN ? null : $me, $note);
        $this->staffLog('report.'.$action, $report->user_id, $summary);

        $back = Request::input('back');
        $safeBack = is_string($back) && str_starts_with($back, '/') && !str_starts_with($back, '//') && !str_starts_with($back, '/\\');

        return redirect($safeBack ? $back : route('panel.gmt.index'));
    }

    public function show(string $user)
    {
        $target = User::findOrFail((int) $user);
        $best = Request::input('scores') === 'best';

        $scores = $this->tomyum()->get("/users/{$target->getKey()}/scores", ['best' => $best ? 'true' : 'false', 'limit' => 50]);
        $clientSession = $this->tomyum()->get("/users/{$target->getKey()}/client");
        // TomYum: the lazer guard's session too (TomYum 6a96732+; 404 on an older server).
        $lazerClient = $this->tomyum()->get("/users/{$target->getKey()}/lazer-client");
        $online = $this->tomyum()->get('/online');
        $log = $this->tomyum()->get('/log', ['targetId' => $target->getKey(), 'limit' => 100]);
        // The log is keyed by target id alone: keep the entries about users/scores, not beatmap sets.
        $entries = array_values(array_filter(
            $log->successful() ? $log->json() : [],
            fn ($entry) => str_starts_with($entry['action'], 'user.') || str_starts_with($entry['action'], 'score.'),
        ));

        return ext_view('panel.gmt.user', [
            'target' => $target,
            'userCard' => json_item($target, new \App\Transformers\UserCompactTransformer(), \App\Transformers\UserCompactTransformer::CARD_INCLUDES),
            'canModerate' => static::canModerate($target),
            'silencedUntil' => static::silencedUntil($target),
            'online' => $online->successful() && in_array($target->getKey(), array_column($online->json(), 'userId'), true),
            // TomYum: when they may appeal (restricted players only).
            'appealCooldown' => TomYumAppeals::currentCooldown($target),
            'appealAfter' => TomYumAppeals::appealAfter($target),
            'history' => $target->accountHistories()->with('actor')->orderByDesc('timestamp')->orderByDesc('ban_id')->limit(50)->get(),
            'reports' => TomYumReports::withStates(UserReport::with('reporter')->where('user_id', $target->getKey())->orderByDesc('report_id')->limit(30)->get()),
            'best' => $best,
            'scores' => $scores->successful() ? $scores->json() : [],
            'scoresError' => $scores->successful() ? null : "Couldn't load scores from the game server (HTTP {$scores->status()}).",
            'clientSession' => $clientSession->successful() ? $clientSession->json() : null,
            'lazerClient' => $lazerClient->successful() ? ($lazerClient->json() ?: null) : null,
            'lazerClientMissing' => $lazerClient->notFound(),
            // TomYum: what the client checks reported lately (history only).
            'flagHistory' => \App\Libraries\TomYumFlagHistory::fetch(Auth::user(), [], 10, $target->getKey()),
            // TomYum: the client exception (tomyum_account_flags.ac_exempt_*), as TomYum wrote it.
            'clientExempt' => static::clientExemptState($target),
            'entries' => $entries,
            'actors' => BnController::actorNames($entries),
        ]);
    }

    public function restrict(string $user)
    {
        $target = $this->moderatable($user);
        $reason = $this->reason();
        if ($reason === null) {
            return $this->back($target, 'error', 'Give a reason.');
        }
        if ($target->isRestricted()) {
            return $this->back($target, 'error', 'Already restricted.');
        }

        // TomYum: the offense sets when they may appeal (the Restrictions & Appeals page's cooldowns).
        $offense = Request::input('offense');
        $offense = array_key_exists($offense, TomYumAppeals::OFFENSES) ? $offense : 'other';
        $appealAfter = static::appealDate();

        DB::transaction(function () use ($target, $reason, $offense, $appealAfter) {
            $target->update(['user_warnings' => 1]);
            $this->history($target, UserAccountHistory::TYPES['restriction'], $reason, 0, true);
            TomYumAppeals::restricted($target, $offense, Auth::user()->getKey(), $appealAfter, $reason);
        });
        $after = TomYumAppeals::appealAfter($target->fresh());

        return $this->done(
            $target,
            'user.restrict',
            "Restricted {$target->username} (".TomYumAppeals::OFFENSES[$offense]."): {$reason}",
            'Restricted. They can appeal from '.$after?->format('j M Y').'.',
        );
    }

    /**
     * TomYum: the hardware nuke (admins only): restricts the player and every account seen on the same
     * hardware, following it from account to account (the game server's machine-accounts, up to 3 steps).
     * Each is restricted as the Restrict button does it. Staff accounts are left alone. New accounts from
     * those machines are then refused at their first login (the game server's ban evasion check).
     */
    public function nuke(string $user)
    {
        $this->ensure(static::canUseAdmin(Auth::user()));
        $target = $this->moderatable($user);
        $reason = $this->reason();
        if ($reason === null) {
            return $this->back($target, 'error', 'Give a reason.');
        }

        $response = $this->tomyum()->get("/users/{$target->getKey()}/machine-accounts");
        if (!$response->successful()) {
            return $this->back($target, 'error', 'The game server didn\'t say which accounts share this hardware, so nothing was restricted.');
        }
        $ids = array_column($response->json() ?? [], 'id');
        $accounts = collect([$target])->merge(User::whereIn('user_id', $ids)->get());

        $offense = Request::input('offense');
        $offense = array_key_exists($offense, TomYumAppeals::OFFENSES) ? $offense : 'other';
        $appealAfter = static::appealDate();
        $restricted = [];
        $skipped = [];
        foreach ($accounts as $account) {
            if ($account->isRestricted() || $account->isBot()) {
                continue;
            }
            if ($account->getKey() === Auth::user()->getKey() || $account->isPrivileged() || $account->isGMT() || $account->isNAT()) {
                $skipped[] = $account->username;
                continue;
            }
            $why = $account->is($target) ? $reason : "{$reason} (same hardware as {$target->username})";
            DB::transaction(function () use ($account, $why, $offense, $appealAfter) {
                $account->update(['user_warnings' => 1]);
                $this->history($account, UserAccountHistory::TYPES['restriction'], $why, 0, true);
                TomYumAppeals::restricted($account, $offense, Auth::user()->getKey(), $appealAfter, $why);
            });
            TomYumCountryStats::recalculate($account->country_acronym);
            $this->staffLog('user.restrict', $account->getKey(), "Restricted {$account->username} with the hardware nuke on {$target->username}: {$reason}");
            $this->refreshInGame($account->getKey());
            $restricted[] = $account->username;
        }

        $names = $restricted === [] ? 'none' : implode(', ', $restricted);
        $this->staffLog('user.nuke', $target->getKey(), "Hardware nuke on {$target->username}: restricted ".count($restricted)." account(s) ({$names}): {$reason}");
        $message = count($restricted) === 0
            ? 'Nothing to restrict: every account on this hardware is already restricted.'
            : 'Restricted '.count($restricted).' account(s): '.$names.'. New accounts from this hardware are refused.';
        if ($skipped !== []) {
            $message .= ' Left alone (staff): '.implode(', ', $skipped).'.';
        }

        return $this->back($target, 'success', $message);
    }

    /**
     * TomYum: the ban button (admins only): like Restrict, but they also can't log in on the website or
     * in any client, and their hardware is banned with them (the game server refuses every other account
     * seen on it, and stable gets -3).
     * Nobody really needs this any more, unless you're an Akatsuki dev banning people for no reason, to tell them "we went on your profile and clicked the ban user button" 🙏
     */
    public function ban(string $user)
    {
        $this->ensure(static::canUseAdmin(Auth::user()));
        $target = $this->moderatable($user);
        $reason = $this->reason();
        if ($reason === null) {
            return $this->back($target, 'error', 'Give a reason.');
        }
        if ($target->getKey() === Auth::user()->getKey()) {
            return $this->back($target, 'error', 'You can\'t ban your own account.');
        }
        if ($target->isBot() || $target->isPrivileged() || $target->isGMT() || $target->isNAT()) {
            return $this->back($target, 'error', 'Bots and staff can\'t be banned: take their groups away first, or lock the account.');
        }
        if (TomYumAccount::isBanned($target->getKey())) {
            return $this->back($target, 'error', 'Already banned.');
        }

        $offense = Request::input('offense');
        $offense = array_key_exists($offense, TomYumAppeals::OFFENSES) ? $offense : 'other';
        $appealAfter = static::appealDate();
        DB::transaction(function () use ($target, $reason, $offense, $appealAfter) {
            TomYumAccount::setBanned($target, Auth::user(), $reason);
            if ($target->isRestricted()) {
                $this->history($target, UserAccountHistory::TYPES['note'], "Banned: {$reason}");
            } else {
                $target->update(['user_warnings' => 1]);
                $this->history($target, UserAccountHistory::TYPES['restriction'], "Banned: {$reason}", 0, true);
                TomYumAppeals::restricted($target, $offense, Auth::user()->getKey(), $appealAfter, $reason);
            }
        });
        TomYumCountryStats::recalculate($target->country_acronym);

        try {
            $this->tomyum()->post("/users/{$target->getKey()}/disconnect", ['message' => 'Your account was banned by staff.']);
        } catch (\Throwable $e) {
            log_error($e);
        }

        return $this->done($target, 'user.ban', "Banned {$target->username}: {$reason}", 'Banned: signed out everywhere, no logins, and every account on their hardware is refused at stable login.');
    }

    /** TomYum: lifts a ban and the hardware ban with it. A restriction stays until it's lifted by itself. */
    public function unban(string $user)
    {
        $this->ensure(static::canUseAdmin(Auth::user()));
        $target = $this->moderatable($user);
        $reason = $this->reason();
        if ($reason === null) {
            return $this->back($target, 'error', 'Give a reason.');
        }
        if (!TomYumAccount::isBanned($target->getKey())) {
            return $this->back($target, 'error', 'Not banned.');
        }

        DB::transaction(function () use ($target, $reason) {
            TomYumAccount::setBanned($target, Auth::user(), null);
            $this->history($target, UserAccountHistory::TYPES['note'], "Unbanned: {$reason}");
        });

        return $this->done($target, 'user.unban', "Unbanned {$target->username}: {$reason}", 'Unbanned: they and their hardware can log in again. They\'re still restricted until you unrestrict them.');
    }

    /**
     * TomYum: a restricted player's appeal cooldown: another offense (it starts again from today), or
     * a date set by hand.
     */
    public function appealCooldown(string $user)
    {
        $target = $this->moderatable($user);
        if (!$target->isRestricted()) {
            return $this->back($target, 'error', 'Not restricted.');
        }

        $offense = Request::input('offense');
        $appealAfter = static::appealDate();
        if (array_key_exists($offense, TomYumAppeals::OFFENSES)) {
            $reason = $this->reason();
            if ($reason === null) {
                return $this->back($target, 'error', 'Give a reason for the new offense.');
            }
            TomYumAppeals::restricted($target, $offense, Auth::user()->getKey(), $appealAfter, $reason);
            $this->history($target, UserAccountHistory::TYPES['note'], 'Another offense while restricted ('.TomYumAppeals::OFFENSES[$offense]."): {$reason}");
            $summary = "New offense for {$target->username} (".TomYumAppeals::OFFENSES[$offense]."): {$reason}";
        } elseif ($appealAfter !== null) {
            TomYumAppeals::setDate($target, $appealAfter, Auth::user()->getKey());
            $summary = "Appeal date for {$target->username} set to {$appealAfter->format('j M Y')}";
        } else {
            return $this->back($target, 'error', 'Pick an offense or a date.');
        }
        $this->staffLog('user.appeal-cooldown', $target->getKey(), $summary);

        return $this->back($target, 'success', 'They can appeal from '.TomYumAppeals::appealAfter($target)?->format('j M Y').'.');
    }

    public function unrestrict(string $user)
    {
        $target = $this->moderatable($user);
        $reason = $this->reason();
        if ($reason === null) {
            return $this->back($target, 'error', 'Give a reason.');
        }
        if (!$target->user_warnings) {
            return $this->back($target, 'error', 'Not restricted (a banned account type is changed from the admin panel).');
        }
        if (TomYumAccount::isBanned($target->getKey())) {
            return $this->back($target, 'error', 'They\'re banned: unban them first (admin panel).');
        }

        DB::transaction(function () use ($target, $reason) {
            $target->update(['user_warnings' => 0]);
            $this->history($target, UserAccountHistory::TYPES['note'], "Unrestricted: {$reason}");
        });

        return $this->done($target, 'user.unrestrict', "Unrestricted {$target->username}: {$reason}", 'Unrestricted.');
    }

    public function silence(string $user)
    {
        $target = $this->moderatable($user);
        $reason = $this->reason();
        $seconds = (int) Request::input('length');
        if ($reason === null || !array_key_exists($seconds, static::SILENCE_LENGTHS)) {
            return $this->back($target, 'error', 'Pick a length and give a reason.');
        }

        $this->history($target, UserAccountHistory::TYPES['silence'], $reason, $seconds);
        $length = static::SILENCE_LENGTHS[$seconds];

        return $this->done($target, 'user.silence', "Silenced {$target->username} for {$length}: {$reason}", "Silenced for {$length}.");
    }

    public function unsilence(string $user)
    {
        $target = $this->moderatable($user);
        if (static::silencedUntil($target) === null) {
            return $this->back($target, 'error', 'Not silenced.');
        }
        $reason = $this->reason() ?? 'Lifted early';

        // A silence with no length is newer than the running one, so it ends it (User::isSilenced).
        $this->history($target, UserAccountHistory::TYPES['silence'], "Silence lifted: {$reason}", 0);

        return $this->done($target, 'user.unsilence', "Lifted {$target->username}'s silence: {$reason}", 'Silence lifted.');
    }

    /**
     * TomYum: lets a player play without the client anti-cheat, for a while or until lifted. The server's own checks
     * still apply. The game server stores it and writes the staff log; this only asks it.
     */
    public function clientExempt(string $user)
    {
        $target = $this->moderatable($user);
        $reason = $this->reason();
        if ($reason === null) {
            return $this->back($target, 'error', 'Give a reason.');
        }
        $until = presence(trim((string) Request::input('until')));
        if ($until !== null) {
            try {
                $until = Carbon::createFromFormat('Y-m-d', $until)->endOfDay();
            } catch (\Throwable) {
                return $this->back($target, 'error', 'Pick a valid end date.');
            }
            if (!$until->isFuture()) {
                return $this->back($target, 'error', 'The end date has to be in the future.');
            }
        }

        $response = $this->tomyum()->post("/users/{$target->getKey()}/allow-without-ac", [
            'until' => $until?->toDateString(),
            'reason' => $reason,
        ]);
        if (!$response->successful()) {
            return $this->back($target, 'error', "The game server refused it (HTTP {$response->status()}).");
        }

        return $this->back($target, 'success', "{$target->username} may now play without the client anti-cheat"
            .($until === null ? ' until it is lifted.' : " until {$until->toDateString()}.").' Server checks still apply.');
    }

    public function clientExemptRemove(string $user)
    {
        $target = $this->moderatable($user);
        $response = $this->tomyum()->delete("/users/{$target->getKey()}/allow-without-ac", ['reason' => $this->reason() ?? '']);
        if (!$response->successful() && !$response->notFound()) {
            return $this->back($target, 'error', "The game server refused it (HTTP {$response->status()}).");
        }

        return $this->back($target, 'success', "{$target->username} needs the client anti-cheat again (from their next login).");
    }

    /** @return ?array{since: Carbon, until: ?Carbon, reason: ?string, by: ?User} the player's client exception now, or null */
    private static function clientExemptState(User $target): ?array
    {
        if (!\Schema::hasColumn('tomyum_account_flags', 'ac_exempt_at')) {
            return null;
        }
        $row = \DB::table('tomyum_account_flags')->where('user_id', $target->getKey())->first(['ac_exempt_at', 'ac_exempt_until', 'ac_exempt_reason', 'ac_exempt_by']);
        if ($row?->ac_exempt_at === null) {
            return null;
        }
        $until = $row->ac_exempt_until === null ? null : Carbon::parse($row->ac_exempt_until, 'UTC');
        if ($until !== null && $until->isPast()) {
            return null;
        }
        // TomYum keeps the end as the midnight after the last allowed day: show that day.
        if ($until !== null && $until->format('H:i:s') === '00:00:00') {
            $until = $until->copy()->subSecond();
        }

        return [
            'since' => Carbon::parse($row->ac_exempt_at, 'UTC'),
            'until' => $until,
            'reason' => $row->ac_exempt_reason,
            'by' => $row->ac_exempt_by === null ? null : User::find($row->ac_exempt_by),
        ];
    }

    public function removeScore(string $user, string $score)
    {
        $target = $this->moderatable($user);
        // The score must be this user's (the one checked above): TomYum refuses anyone else's as not found.
        $response = $this->tomyum()->delete('/scores/'.(int) $score, ['reason' => $this->reason() ?? '', 'userId' => $target->getKey()]);
        if ($response->notFound()) {
            return $this->back($target, 'error', 'That score is already gone.');
        }
        if (!$response->successful()) {
            return $this->back($target, 'error', "Removing the score failed (HTTP {$response->status()}).");
        }

        return $this->back($target, 'success', 'Score removed; their best on that map and their stats were recalculated.');
    }

    public function wipe(string $user)
    {
        $target = $this->moderatable($user);
        $reason = $this->reason();
        $mode = Request::input('mode');
        $mode = $mode === 'all' ? null : (int) $mode;
        if ($reason === null || ($mode !== null && !array_key_exists($mode, static::MODES))) {
            return $this->back($target, 'error', 'Pick a mode and give a reason.');
        }

        $response = $this->tomyum()->post("/users/{$target->getKey()}/wipe-scores", ['mode' => $mode, 'reason' => $reason]);
        if (!$response->successful()) {
            return $this->back($target, 'error', "The wipe failed (HTTP {$response->status()}).");
        }

        $which = $mode === null ? 'all modes' : static::MODES[$mode];

        return $this->back($target, 'success', "Wiped {$response->json('removed')} score(s) ({$which}).");
    }

    /**
     * TomYum: show the "restore removed score" form (admins only). Staff paste the row from a backup
     * SQL dump (same shape as TomYum.scores) and optionally the .osr replay; the POST hands it to
     * TomYum's /_admin/scores/restore.
     */
    public function restoreScoreForm()
    {
        $this->ensure(Auth::user()?->isAdmin() ?? false);

        return ext_view('panel.gmt.restore_score', ['preset' => Request::input('preset')]);
    }

    /** Submit the paste. The payload is validated minimally here; TomYum does the real validation. */
    public function restoreScore()
    {
        $this->ensure(Auth::user()?->isAdmin() ?? false);

        $raw = trim((string) Request::input('payload'));
        if ($raw === '') {
            return $this->restoreBack('error', 'Paste the score row from the backup.');
        }
        try {
            $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $this->restoreBack('error', "That isn't valid JSON: {$e->getMessage()}");
        }
        if (!is_array($payload) || !isset($payload['Id'], $payload['UserId'], $payload['BeatmapId'])) {
            return $this->restoreBack('error', 'The payload needs at least Id, UserId and BeatmapId.');
        }

        $reason = trim((string) Request::input('reason'));
        if ($reason === '') {
            return $this->restoreBack('error', 'Give a reason (what happened; why restore).');
        }

        $replayBase64 = null;
        if (Request::hasFile('replay')) {
            $file = Request::file('replay');
            if ($file->getSize() > 10 * 1024 * 1024) {
                return $this->restoreBack('error', 'Replay is too big (max 10 MB).');
            }
            $replayBase64 = base64_encode(file_get_contents($file->getRealPath()));
        }

        $response = $this->tomyum()->post('/scores/restore', [
            'payload' => $payload,
            'replayBase64' => $replayBase64,
            'reason' => $reason,
        ]);
        if ($response->status() === 409) {
            return $this->restoreBack('error', 'A score with that id already exists. Restores don\'t overwrite — remove it first if you really want to replace it.');
        }
        if (!$response->successful()) {
            return $this->restoreBack('error', "The restore failed (HTTP {$response->status()}): ".mb_substr((string) $response->body(), 0, 200));
        }
        $result = $response->json();

        return $this->restoreBack('success', 'Restored score #'.($result['id'] ?? '?').' for user '.($result['userId'] ?? '?').(isset($result['osuWebScoreId']) ? ' (website id '.$result['osuWebScoreId'].')' : '').'.');
    }

    private function restoreBack(string $type, string $message)
    {
        return redirect(route('panel.gmt.scores.restore.form'))->with('panel_status', ['type' => $type, 'message' => $message, 'link' => null]);
    }

    public function chat()
    {
        $userQuery = trim(Request::input('user') ?? '');
        $target = trim(Request::input('target') ?? '');
        $before = Request::input('before');

        $user = null;
        if ($userQuery !== '') {
            $user = ctype_digit($userQuery) ? User::find((int) $userQuery) : User::lookup($userQuery, 'username');
        }

        $params = array_filter([
            'userId' => $user?->getKey(),
            'target' => $target !== '' ? $target : null,
            'before' => $before,
            'limit' => 100,
        ], fn ($value) => $value !== null);
        $messages = ($userQuery !== '' && $user === null) ? null : $this->tomyum()->get('/chat', $params);

        return ext_view('panel.gmt.chat', [
            'userQuery' => $userQuery,
            'user' => $user,
            'target' => $target,
            'messages' => $messages?->successful() ? $messages->json() : [],
            'error' => match (true) {
                $messages === null => "No user called \"{$userQuery}\".",
                !$messages->successful() => "Couldn't load chat from the game server (HTTP {$messages->status()}).",
                default => null,
            },
        ]);
    }

    /** When $user's silence ends (osu-web's own rule), or null. */
    public static function silencedUntil(User $user): ?Carbon
    {
        $last = $user->accountHistories()->bans()->first();
        if ($last === null || $last->period === 0 || $last->ban_status !== UserAccountHistory::TYPES['silence']) {
            return null;
        }
        $end = $last->endTime();

        return $end->isFuture() ? $end : null;
    }

    /** user id => username. */
    public static function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return count($ids) === 0 ? [] : User::whereIn('user_id', $ids)->pluck('username', 'user_id')->all();
    }

    /** Recent restriction, silence and score actions, newest first. */
    private function moderationLog(): array
    {
        $entries = [];
        foreach (['user.', 'score.'] as $prefix) {
            $response = $this->tomyum()->get('/log', ['action' => $prefix, 'limit' => 30]);
            if ($response->successful()) {
                array_push($entries, ...$response->json());
            }
        }
        usort($entries, fn ($a, $b) => $b['id'] <=> $a['id']);

        return array_slice($entries, 0, 30);
    }

    private function moderatable(string $user): User
    {
        $target = User::findOrFail((int) $user);
        $this->ensure(static::canModerate($target));

        return $target;
    }

    /** TomYum: the appeal date picked by hand (a date in the future), else null. */
    private static function appealDate(): ?Carbon
    {
        $date = trim(Request::input('appeal_after') ?? '');
        if ($date === '') {
            return null;
        }
        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $date)->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        return $parsed->isFuture() ? $parsed : null;
    }

    private function reason(): ?string
    {
        $reason = trim(Request::input('reason') ?? '');

        return $reason === '' ? null : mb_substr($reason, 0, 2000);
    }

    private function history(User $target, int $type, string $reason, int $period = 0, bool $permanent = false): void
    {
        UserAccountHistory::create([
            'user_id' => $target->getKey(),
            'banner_id' => Auth::user()->getKey(),
            'ban_status' => $type,
            'reason' => $reason,
            'period' => $period,
            'permanent' => $permanent,
            'timestamp' => Carbon::now(),
        ]);
    }

    /** Logs the action, applies it in-game and goes back to the user page. */
    private function done(User $target, string $action, string $summary, string $message)
    {
        // Restricted players drop out of their country's ranking (and come back when unrestricted).
        if (in_array($action, ['user.restrict', 'user.unrestrict'], true)) {
            TomYumCountryStats::recalculate($target->country_acronym);
        }
        $this->staffLog($action, $target->getKey(), $summary);
        if (!$this->refreshInGame($target->getKey())) {
            $message .= " The game server couldn't be reached, so it applies when they next log in.";
        }

        return $this->back($target, 'success', $message);
    }

    private function back(User $target, string $type, string $message)
    {
        // TomYum: restrict and silence are on the admin panel's account page too; go back there.
        $page = Request::input('from') === 'admin' && static::canUseAdmin(Auth::user()) ? 'panel.admin.users.show' : 'panel.gmt.users.show';
        // TomYum: or back to the page the form was on (circleguard's evidence), this site only.
        $back = Request::input('back');
        $url = is_string($back) && str_starts_with($back, '/') && !str_starts_with($back, '//') && !str_starts_with($back, '/\\') ? $back : route($page, ['user' => $target->getKey()]);

        return redirect($url)
            ->with('panel_status', ['type' => $type, 'message' => $message, 'link' => null]);
    }
}
