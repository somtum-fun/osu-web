<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

namespace App\Http\Controllers\Panel;

use App\Libraries\TomYumClientUnlock;
use App\Models\User;
use Auth;
use Request;

/**
 * Admin panel: review player "Bootloader Unlock" third-party client requests and manage approved partner clients.
 */
class ClientUnlocksController extends Controller
{
    public function __construct()
    {
        parent::__construct();

        $this->middleware(function ($request, $next) {
            $this->ensure(static::canUseAdmin(Auth::user()));

            return $next($request);
        });
    }

    public function index()
    {
        $filter = (string) Request::input('status', TomYumClientUnlock::STATUS_PENDING);
        if ($filter !== 'all' && !array_key_exists($filter, TomYumClientUnlock::STATUSES)) {
            $filter = TomYumClientUnlock::STATUS_PENDING;
        }

        $listing = TomYumClientUnlock::listForAdmin($filter);
        $partnerSessions = TomYumClientUnlock::recentPartnerSessions();
        $approvedClients = TomYumClientUnlock::approvedClients();
        $devUserIds = [];
        foreach ($approvedClients as $c) {
            foreach ((array) ($c['trusted_dev_user_ids'] ?? []) as $uid) {
                if ((int) $uid > 0) {
                    $devUserIds[] = (int) $uid;
                }
            }
            foreach ((array) ($c['dev_builds'] ?? []) as $dev) {
                foreach ((array) ($dev['allowed_user_ids'] ?? []) as $uid) {
                    if ((int) $uid > 0) {
                        $devUserIds[] = (int) $uid;
                    }
                }
            }
        }
        $devUsernames = $devUserIds !== []
            ? User::whereIn('user_id', array_values(array_unique($devUserIds)))->pluck('username', 'user_id')->all()
            : [];

        return ext_view('panel.admin.client_unlocks', [
            'filter' => $filter,
            'counts' => $listing['counts'],
            'rows' => $listing['rows'],
            'approvedClients' => $approvedClients,
            'partnerSessions' => $partnerSessions,
            'devUsernames' => $devUsernames,
        ]);
    }

    public function grant()
    {
        $rawTarget = trim((string) Request::input('target'));
        if ($rawTarget === '') {
            return $this->back('error', 'Enter a username or numeric user ID.');
        }

        $target = ctype_digit($rawTarget)
            ? User::find((int) $rawTarget)
            : User::whereRaw('LOWER(username) = ?', [mb_strtolower($rawTarget)])->first();
        if ($target === null) {
            return $this->back('error', "No player found matching '{$rawTarget}'.");
        }

        return $this->update((int) $target->getKey());
    }

    public function update($userId)
    {
        $target = User::find((int) $userId);
        if ($target === null) {
            return $this->back('error', 'That player could not be found.');
        }

        $status = (string) Request::input('status');
        if (!array_key_exists($status, TomYumClientUnlock::STATUSES)) {
            return $this->back('error', 'Invalid unlock status.');
        }

        $note = trim((string) Request::input('staff_note'));
        $clientName = trim((string) Request::input('client_name'));
        $clientScope = Request::has('client_scope')
            ? TomYumClientUnlock::normalizeScope(Request::input('client_scope'))
            : null;

        TomYumClientUnlock::setStatus(
            (int) $target->getKey(),
            $status,
            (int) Auth::id(),
            $note === '' ? null : $note,
            $clientName === '' ? null : $clientName,
            $clientScope,
        );

        $label = TomYumClientUnlock::STATUSES[$status];
        $scopeText = $clientScope !== null ? ' ['.TomYumClientUnlock::scopeLabel($clientScope).']' : '';
        $this->staffLog('user.client_unlock', (int) $target->getKey(), "Set custom-client unlock to {$status} ({$label}){$scopeText}".($note !== '' ? ": {$note}" : '.'));

        $redirectTo = Request::input('from') === 'user'
            ? route('panel.admin.users.show', ['user' => $target->getKey()])
            : route('panel.admin.client-unlocks.index', ['status' => Request::input('return_filter', $status)]);

        return redirect($redirectTo)->with('panel_status', [
            'type' => 'success',
            'message' => "Updated {$target->username}'s client unlock status to {$label}{$scopeText}.",
            'link' => null,
        ]);
    }

    public function saveClients()
    {
        $action = (string) Request::input('action', 'add');
        $clients = TomYumClientUnlock::approvedClients();

        if ($action === 'remove') {
            $slug = trim((string) Request::input('slug'));
            $clients = array_values(array_filter($clients, fn ($c) => ($c['slug'] ?? '') !== $slug));
            TomYumClientUnlock::saveApprovedClients($clients);
            $this->staffLog('site.client_unlocks', null, "Removed partner client {$slug}.");

            return $this->back('success', "Removed {$slug} from partner clients.");
        }

        if ($action === 'toggle') {
            $slug = trim((string) Request::input('slug'));
            foreach ($clients as &$client) {
                if (($client['slug'] ?? '') === $slug) {
                    $client['enabled'] = empty($client['enabled']);
                    break;
                }
            }
            unset($client);
            TomYumClientUnlock::saveApprovedClients($clients);
            $this->staffLog('site.client_unlocks', null, "Toggled partner client {$slug}.");

            return $this->back('success', "Updated {$slug}.");
        }

        if ($action === 'toggle_guarded_bypass') {
            $slug = trim((string) Request::input('slug'));
            foreach ($clients as &$client) {
                if (($client['slug'] ?? '') === $slug) {
                    $client['bypass_unlock_when_guarded'] = empty($client['bypass_unlock_when_guarded']);
                    break;
                }
            }
            unset($client);
            TomYumClientUnlock::saveApprovedClients($clients);
            $this->staffLog('site.client_unlocks', null, "Toggled guarded-bypass for partner client {$slug}.");

            return $this->back('success', "Updated guarded bypass setting for {$slug}.");
        }

        if ($action === 'toggle_track_releases' || $action === 'toggle_auto_approve') {
            $slug = trim((string) Request::input('slug'));
            $field = $action === 'toggle_track_releases' ? 'track_releases' : 'auto_approve_releases';
            foreach ($clients as &$client) {
                if (($client['slug'] ?? '') === $slug) {
                    $client[$field] = empty($client[$field]);
                    if ($field === 'auto_approve_releases' && !empty($client[$field])) {
                        $client['track_releases'] = true;
                    }
                    break;
                }
            }
            unset($client);
            TomYumClientUnlock::saveApprovedClients($clients);
            $this->staffLog('site.client_unlocks', null, "Toggled {$field} for partner client {$slug}.");

            return $this->back('success', "Updated GitHub release tracking setting for {$slug}.");
        }

        if ($action === 'inspect_upload') {
            $slug = trim((string) Request::input('slug'));
            $label = mb_substr(trim((string) Request::input('build_label', 'private-build')), 0, 80);
            $allowedTargets = trim((string) Request::input('allowed_users', ''));
            $files = Request::file('build_files');
            $fileList = is_array($files) ? $files : ($files !== null ? [$files] : []);
            $result = TomYumClientUnlock::inspectUploadedBuild($fileList, $label);
            $result['slug'] = $slug;
            $result['allowed_users'] = $allowedTargets;

            return redirect(route('panel.admin.client-unlocks.index'))
                ->with('partner_release_preview', $result)
                ->with('panel_status', [
                    'type' => $result['ok'] ? 'success' : 'error',
                    'message' => $result['ok']
                        ? "Inspected uploaded private build ({$result['tag']}): ".count($result['version_hashes']).' version hash(es), '.count($result['ruleset_hashes']).' ruleset SHA-256(s).'
                        : ($result['error'] ?? 'Private build inspection failed.'),
                    'link' => null,
                ]);
        }

        if ($action === 'update_trusted_devs') {
            $slug = trim((string) Request::input('slug'));
            $rawUsers = trim((string) Request::input('trusted_devs', ''));
            $trustedIds = TomYumClientUnlock::resolveUserTargets($rawUsers);

            if ($rawUsers !== '' && $trustedIds === []) {
                return $this->back('error', "Could not find any player matching '{$rawUsers}'.");
            }

            $found = false;
            foreach ($clients as &$client) {
                if (($client['slug'] ?? '') === $slug) {
                    $client['trusted_dev_user_ids'] = $trustedIds;
                    if (isset($client['shared_dev_user_ids'])) {
                        $client['shared_dev_user_ids'] = array_values(array_intersect($client['shared_dev_user_ids'], $trustedIds));
                    }
                    $found = true;
                    break;
                }
            }
            unset($client);

            if (!$found) {
                return $this->back('error', "Partner client '{$slug}' not found.");
            }

            TomYumClientUnlock::saveApprovedClients($clients);
            $summary = $trustedIds === [] ? 'none (disabled)' : 'user ID(s) '.implode(', ', $trustedIds);
            $this->staffLog('site.client_unlocks', null, "Updated trusted auto-whitelist developer accounts on {$slug} to {$summary}.");

            return $this->back('success', $trustedIds === []
                ? "Disabled automatic dev-build whitelisting on {$slug}."
                : "Updated trusted auto-whitelist developer accounts on {$slug} ({$summary}).");
        }

        if ($action === 'add_dev_build') {
            $slug = trim((string) Request::input('slug'));
            $vHashes = TomYumClientUnlock::normalizeVersionHashes(Request::input('version_hash'));
            $rHashes = TomYumClientUnlock::normalizeSha256Hashes(Request::input('ruleset_hash'));
            $label = mb_substr(trim((string) Request::input('label', 'Private dev build')), 0, 80);
            $rawUsers = trim((string) Request::input('allowed_users', ''));
            $allowedIds = TomYumClientUnlock::resolveUserTargets($rawUsers);

            if ($vHashes === []) {
                return $this->back('error', 'Enter a valid 32-hex osu.Game.dll MD5 version_hash for the private build.');
            }
            if ($rawUsers !== '' && $allowedIds === []) {
                return $this->back('error', "Could not find any player matching '{$rawUsers}'.");
            }

            $addedCount = 0;
            foreach ($clients as &$client) {
                if (($client['slug'] ?? '') !== $slug) {
                    continue;
                }
                $devBuilds = is_array($client['dev_builds'] ?? null) ? $client['dev_builds'] : [];
                $rHash = $rHashes[0] ?? '';
                foreach ($vHashes as $vh) {
                    $devBuilds = array_values(array_filter($devBuilds, fn ($d) => strtolower((string) ($d['version_hash'] ?? '')) !== $vh));
                    $devBuilds[] = [
                        'label' => $label !== '' ? $label : 'Private dev build',
                        'version_hash' => $vh,
                        'ruleset_hash' => $rHash,
                        'allowed_user_ids' => $allowedIds,
                        'added_at' => \Carbon\Carbon::now()->toIso8601String(),
                    ];
                    $addedCount++;
                }
                $client['dev_builds'] = $devBuilds;
                break;
            }
            unset($client);

            if ($addedCount === 0) {
                return $this->back('error', "Partner client '{$slug}' not found.");
            }

            TomYumClientUnlock::saveApprovedClients($clients);
            $scopeMsg = $allowedIds === [] ? 'all users' : 'user ID(s) '.implode(', ', $allowedIds);
            $this->staffLog('site.client_unlocks', null, "Added {$addedCount} private dev build hash(es) ({$label}) to {$slug} for {$scopeMsg}.");

            return $this->back('success', "Whitelisted private build '{$label}' on {$slug} for {$scopeMsg}.");
        }

        if ($action === 'remove_dev_build') {
            $slug = trim((string) Request::input('slug'));
            $vh = strtolower(trim((string) Request::input('version_hash')));
            foreach ($clients as &$client) {
                if (($client['slug'] ?? '') === $slug) {
                    foreach ($client['dev_builds'] ?? [] as $dev) {
                        if (isset($dev['shared_by']) && $dev['version_hash'] === $vh) {
                            $client['removed_shared_hashes'][] = $vh;
                        }
                    }
                    $client['dev_builds'] = array_values(array_filter(
                        (array) ($client['dev_builds'] ?? []),
                        fn ($d) => strtolower((string) ($d['version_hash'] ?? '')) !== $vh
                    ));
                    break;
                }
            }
            unset($client);
            TomYumClientUnlock::saveApprovedClients($clients);
            $this->staffLog('site.client_unlocks', null, "Removed private dev build {$vh} from {$slug}.");

            return $this->back('success', "Removed private build {$vh} from {$slug}.");
        }

        if ($action === 'check_release') {
            $slug = trim((string) Request::input('slug'));
            $repo = TomYumClientUnlock::normalizeGithubRepo(Request::input('github_repo'));
            if ($repo === null) {
                foreach ($clients as $c) {
                    if (($c['slug'] ?? '') === $slug && !empty($c['github_repo'])) {
                        $repo = TomYumClientUnlock::normalizeGithubRepo($c['github_repo']);
                        break;
                    }
                }
            }
            if ($repo === null) {
                return $this->back('error', "Set a GitHub repo (owner/repo) for {$slug} before checking releases.");
            }

            $result = TomYumClientUnlock::inspectGithubRelease($repo);
            $result['slug'] = $slug;

            return redirect(route('panel.admin.client-unlocks.index'))
                ->with('partner_release_preview', $result)
                ->with('panel_status', [
                    'type' => $result['ok'] ? 'success' : 'error',
                    'message' => $result['ok']
                        ? "Inspected {$repo} {$result['tag']} — found ".count($result['version_hashes']).' version hash(es) and '.count($result['ruleset_hashes']).' ruleset SHA-256(s).'
                        : ($result['error'] ?? 'Release check failed.'),
                    'link' => null,
                ]);
        }

        if ($action === 'approve_release') {
            $slug = trim((string) Request::input('slug'));
            $addVersion = TomYumClientUnlock::normalizeVersionHashes(Request::input('add_version_hashes'));
            $addRuleset = TomYumClientUnlock::normalizeSha256Hashes(Request::input('add_ruleset_hashes'));
            $tag = trim((string) Request::input('release_tag'));
            foreach ($clients as &$client) {
                if (($client['slug'] ?? '') === $slug) {
                    $client['version_hashes'] = array_values(array_unique(array_merge(
                        TomYumClientUnlock::normalizeVersionHashes($client['version_hashes'] ?? []),
                        $addVersion
                    )));
                    $client['ruleset_hashes'] = array_values(array_unique(array_merge(
                        TomYumClientUnlock::normalizeSha256Hashes($client['ruleset_hashes'] ?? []),
                        $addRuleset
                    )));
                    if ($tag !== '') {
                        $client['last_approved_tag'] = $tag;
                    }
                    if (($client['pending_release']['tag'] ?? null) === $tag) {
                        unset($client['pending_release']);
                    }
                    break;
                }
            }
            unset($client);
            TomYumClientUnlock::saveApprovedClients($clients);
            $this->staffLog('site.client_unlocks', null, "Approved release {$tag} for partner client {$slug} (+".count($addVersion).' version hashes, +'.count($addRuleset).' ruleset hashes).');

            return $this->back('success', "Approved {$tag} for {$slug}: added ".count($addVersion).' version hash(es) and '.count($addRuleset).' ruleset hash(es) (kept previous hashes).');
        }

        if ($action === 'update_hashes') {
            $slug = trim((string) Request::input('slug'));
            $hashes = TomYumClientUnlock::normalizeVersionHashes(Request::input('version_hashes'));
            $rulesetHashes = TomYumClientUnlock::normalizeSha256Hashes(Request::input('ruleset_hashes'));
            $githubRepo = TomYumClientUnlock::normalizeGithubRepo(Request::input('github_repo'));
            foreach ($clients as &$client) {
                if (($client['slug'] ?? '') === $slug) {
                    $client['version_hashes'] = $hashes;
                    if (Request::has('ruleset_hashes')) {
                        $client['ruleset_hashes'] = $rulesetHashes;
                    }
                    if (Request::has('github_repo')) {
                        $client['github_repo'] = $githubRepo ?? '';
                    }
                    if (Request::has('note')) {
                        $client['note'] = mb_substr(trim((string) Request::input('note')), 0, 200);
                    }
                    break;
                }
            }
            unset($client);
            TomYumClientUnlock::saveApprovedClients($clients);
            $this->staffLog('site.client_unlocks', null, "Updated hashes for partner client {$slug} (".count($hashes).' version, '.count($rulesetHashes).' ruleset).');

            return $this->back('success', 'Saved '.count($hashes).' version hash(es) and '.count($rulesetHashes)." ruleset hash(es) for {$slug}.");
        }

        $name = trim((string) Request::input('name'));
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string) Request::input('slug'))) ?? '');
        $note = trim((string) Request::input('note'));
        $hashes = TomYumClientUnlock::normalizeVersionHashes(Request::input('version_hashes'));
        $rulesetHashes = TomYumClientUnlock::normalizeSha256Hashes(Request::input('ruleset_hashes'));
        $githubRepo = TomYumClientUnlock::normalizeGithubRepo(Request::input('github_repo'));
        if ($name === '' || $slug === '') {
            return $this->back('error', 'Enter both a client name and a short slug (a-z, 0-9, -, _).');
        }

        foreach ($clients as $existing) {
            if (($existing['slug'] ?? '') === $slug) {
                return $this->back('error', "Partner client slug '{$slug}' already exists.");
            }
        }

        $clients[] = [
            'name' => mb_substr($name, 0, 64),
            'slug' => mb_substr($slug, 0, 32),
            'enabled' => Request::boolean('enabled', true),
            'bypass_unlock_when_guarded' => Request::boolean('bypass_unlock_when_guarded', false),
            'note' => mb_substr($note, 0, 200),
            'version_hashes' => $hashes,
            'ruleset_hashes' => $rulesetHashes,
            'github_repo' => $githubRepo ?? '',
        ];
        TomYumClientUnlock::saveApprovedClients($clients);
        $this->staffLog('site.client_unlocks', null, "Added partner client {$name} ({$slug}).");

        return $this->back('success', "Added partner client {$name} ({$slug}).");
    }

    private function back(string $type, string $message)
    {
        return redirect(route('panel.admin.client-unlocks.index'))->with('panel_status', ['type' => $type, 'message' => $message, 'link' => null]);
    }
}
