<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Models\User;
use Carbon\Carbon;
use DB;
use Illuminate\Support\Facades\Schema;

/**
 * TomYum: "Bootloader Unlock" third-party osu!lazer client access requests and staff review state.
 *
 * Players must link an unrestricted osu! (osu.ppy.sh) account (no restriction seen in the last 12 months)
 * and a Discord account, and accept strict custom-client rules (mandatory replay, no osu!dan, unpinned
 * custom rulesets disabled, and immediate liveplay requirement on any anti-cheat/Circleguard trigger).
 */
class TomYumClientUnlock
{
    public const TABLE = 'tomyum_client_unlock_requests';
    public const SETTINGS_KEY = 'client_unlock_approved_clients_json';

    /** Minimum age (in months) of a linked osu.ppy.sh account for self-service unlock requests. */
    public const MIN_OSU_ACCOUNT_MONTHS = 6;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_LIVEPLAY = 'liveplay_required';
    public const STATUS_REVOKED = 'revoked';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending staff review',
        self::STATUS_APPROVED => 'Unlocked (strict rules)',
        self::STATUS_LIVEPLAY => 'Liveplay required',
        self::STATUS_REVOKED => 'Locked / Revoked',
    ];

    public const SCOPE_LAZER = 'lazer';
    public const SCOPE_STABLE = 'stable';
    public const SCOPE_BOTH = 'both';

    public const SCOPES = [
        self::SCOPE_LAZER => 'osu!(lazer)',
        self::SCOPE_STABLE => 'osu!(stable)',
        self::SCOPE_BOTH => 'Both (lazer + osu!stable)',
    ];

    public static function selfServiceEnabled(): bool
    {
        return (bool) ($GLOBALS['cfg']['osu']['scores']['tomyum_client_unlock_self_service'] ?? false);
    }

    public static function normalizeScope(mixed $raw): string
    {
        $clean = is_string($raw) ? strtolower(trim($raw)) : '';

        return array_key_exists($clean, static::SCOPES) ? $clean : static::SCOPE_LAZER;
    }

    public static function scopeLabel(mixed $raw): string
    {
        $scope = static::normalizeScope($raw);

        return static::SCOPES[$scope] ?? $scope;
    }

    public static function scopeAllows(mixed $rowScope, string $needed): bool
    {
        $scope = static::normalizeScope($rowScope);

        return $scope === static::SCOPE_BOTH || $scope === $needed;
    }

    public const CLIENT_CHOICES = [
        'Morasooma' => 'Morasooma (osu!lazer fork)',
        'osu!lazer (official)' => 'osu!lazer (official ppy build)',
        'Torii' => 'Torii (osu!lazer fork)',
        'g0v0' => 'g0v0 (osu!lazer fork)',
        'Other' => 'Other osu!lazer client',
    ];

    public static function tableReady(): bool
    {
        try {
            return Schema::hasTable(static::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Checks whether $user meets the identity prerequisites to submit a custom-client unlock request.
     * Players whitelisted on this server (tomyum_account_flags.whitelisted_at) qualify automatically.
     *
     * @return array{eligible: bool, whitelisted: bool, connections: array, blockers: string[]}
     */
    public static function eligibility(User $user): array
    {
        $connections = TomYumConnections::status($user);
        $whitelisted = TomYumAccount::isWhitelisted($user);
        $blockers = [];

        if ($user->isRestricted()) {
            $blockers[] = 'Restricted accounts cannot request custom-client score submission.';
        }

        if (!$whitelisted) {
            $osu = $connections['osu_bancho'] ?? ['linked' => false];
            if (empty($osu['linked'])) {
                $blockers[] = 'Link your official osu! (osu.ppy.sh) account in Connections first.';
            } elseif (!empty($osu['restricted']) || !empty($osu['restricted_recently'])) {
                $blockers[] = 'Your linked osu! (osu.ppy.sh) account is restricted (or was restricted within the last 12 months).';
            } elseif (isset($osu['age_months']) && is_int($osu['age_months']) && $osu['age_months'] < static::MIN_OSU_ACCOUNT_MONTHS) {
                $blockers[] = 'Your linked osu! (osu.ppy.sh) account must be at least '.static::MIN_OSU_ACCOUNT_MONTHS.' months old.';
            }

            $discord = $connections['discord'] ?? ['linked' => false];
            if (empty($discord['linked'])) {
                $blockers[] = 'Link your Discord account in Connections so staff can reach you if a liveplay is needed.';
            }
        }

        return [
            'eligible' => $blockers === [],
            'whitelisted' => $whitelisted,
            'connections' => $connections,
            'blockers' => $blockers,
        ];
    }

    public static function forUser(User|int $user): ?object
    {
        if (!static::tableReady()) {
            return null;
        }

        $userId = $user instanceof User ? (int) $user->getKey() : $user;

        return DB::table(static::TABLE)->where('user_id', $userId)->first();
    }

    /**
     * Whether $user is unlocked for approved third-party custom clients in $scope ('lazer' or 'stable'):
     * explicitly approved by Admin for that scope (or 'both'), or whitelisted on this server (unless explicitly revoked or pending liveplay).
     */
    public static function isUnlocked(User|int $user, string $scope = self::SCOPE_LAZER): bool
    {
        $row = static::forUser($user);
        if ($row !== null) {
            return $row->status === static::STATUS_APPROVED
                && static::scopeAllows($row->client_scope ?? static::SCOPE_LAZER, $scope);
        }

        return TomYumAccount::isWhitelisted($user);
    }

    public static function submitRequest(User $user, string $clientName, string $reason): string|null
    {
        if (!static::tableReady()) {
            return 'Client unlock requests are not available right now.';
        }

        $check = static::eligibility($user);
        if (!$check['eligible']) {
            return $check['blockers'][0];
        }

        $existing = static::forUser($user);
        if ($existing !== null && $existing->status === static::STATUS_LIVEPLAY) {
            return 'Your account currently requires a liveplay review before custom-client access can be restored. Contact staff via ticket.';
        }

        $now = Carbon::now();
        $payload = [
            'client_name' => mb_substr(trim($clientName), 0, 64),
            'status' => static::STATUS_PENDING,
            'reason' => trim($reason) === '' ? null : mb_substr(trim($reason), 0, 1500),
            'accepted_terms_at' => $now,
            'updated_at' => $now,
        ];

        if ($existing === null) {
            DB::table(static::TABLE)->insert($payload + [
                'user_id' => $user->getKey(),
                'created_at' => $now,
            ]);
        } else {
            DB::table(static::TABLE)->where('user_id', $user->getKey())->update($payload);
        }

        return null;
    }

    public static function cancelOrRelock(User $user): void
    {
        if (!static::tableReady()) {
            return;
        }

        $existing = static::forUser($user);
        if ($existing === null) {
            return;
        }

        // Never let a player self-clear a staff-flagged liveplay_required state by deleting their row.
        if ($existing->status === static::STATUS_LIVEPLAY) {
            return;
        }

        DB::table(static::TABLE)->where('user_id', $user->getKey())->delete();
    }

    public static function setStatus(int $userId, string $status, int $actorId, ?string $staffNote = null, ?string $clientName = null, ?string $clientScope = null): void
    {
        if (!static::tableReady() || !array_key_exists($status, static::STATUSES)) {
            return;
        }

        $now = Carbon::now();
        $existing = DB::table(static::TABLE)->where('user_id', $userId)->first();
        $note = $staffNote !== null && trim($staffNote) !== '' ? mb_substr(trim($staffNote), 0, 1500) : null;
        $hasScopeCol = Schema::hasColumn(static::TABLE, 'client_scope');
        $normalizedScope = $clientScope !== null ? static::normalizeScope($clientScope) : null;

        if ($existing === null) {
            $insert = [
                'user_id' => $userId,
                'client_name' => $clientName !== null && trim($clientName) !== '' ? mb_substr(trim($clientName), 0, 64) : 'Custom client',
                'status' => $status,
                'staff_note' => $note,
                'reviewed_by' => $actorId,
                'reviewed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($hasScopeCol) {
                $insert['client_scope'] = $normalizedScope ?? static::SCOPE_LAZER;
            }
            DB::table(static::TABLE)->insert($insert);
        } else {
            $update = [
                'status' => $status,
                'staff_note' => $note,
                'reviewed_by' => $actorId,
                'reviewed_at' => $now,
                'updated_at' => $now,
            ];
            if ($clientName !== null && trim($clientName) !== '') {
                $update['client_name'] = mb_substr(trim($clientName), 0, 64);
            }
            if ($hasScopeCol && $normalizedScope !== null) {
                $update['client_scope'] = $normalizedScope;
            }
            DB::table(static::TABLE)->where('user_id', $userId)->update($update);
        }
    }

    /**
     * @return array{counts: array<string, int>, rows: array<int, object>}
     */
    public static function listForAdmin(string $filter = 'pending'): array
    {
        $counts = [
            self::STATUS_PENDING => 0,
            self::STATUS_APPROVED => 0,
            self::STATUS_LIVEPLAY => 0,
            self::STATUS_REVOKED => 0,
            'all' => 0,
        ];

        if (!static::tableReady()) {
            return ['counts' => $counts, 'rows' => []];
        }

        foreach (DB::table(static::TABLE)->select('status', DB::raw('COUNT(*) AS c'))->groupBy('status')->get() as $row) {
            if (isset($counts[$row->status])) {
                $counts[$row->status] = (int) $row->c;
            }
            $counts['all'] += (int) $row->c;
        }

        $query = DB::table(static::TABLE.' AS r')
            ->leftJoin('phpbb_users AS u', 'u.user_id', '=', 'r.user_id')
            ->leftJoin('phpbb_users AS rev', 'rev.user_id', '=', 'r.reviewed_by')
            ->select([
                'r.*',
                'u.username',
                'u.user_warnings',
                'rev.username AS reviewer_username',
            ])
            ->orderByDesc('r.updated_at');

        if ($filter !== 'all' && isset($counts[$filter])) {
            $query->where('r.status', $filter);
        }

        $rows = $query->limit(200)->get()->all();

        foreach ($rows as $row) {
            $userModel = User::find((int) $row->user_id);
            $row->whitelisted = TomYumAccount::isWhitelisted((int) $row->user_id);
            $row->connections = $userModel !== null
                ? TomYumConnections::status($userModel, false)
                : ['discord' => ['linked' => false], 'osu_bancho' => ['linked' => false]];
        }

        return ['counts' => $counts, 'rows' => $rows];
    }

    /**
     * Parses comma/space/newline-separated 32-hex MD5 version_hashes into a deduplicated lowercase list.
     *
     * @return string[]
     */
    public static function normalizeVersionHashes(mixed $raw): array
    {
        if (is_array($raw)) {
            $raw = implode(',', $raw);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower(trim($raw))) ?: [] as $part) {
            if (preg_match('/\A[0-9a-f]{32}\z/', $part) === 1 && !in_array($part, $out, true)) {
                $out[] = $part;
            }
        }

        return $out;
    }

    /**
     * Parses comma/space/newline-separated 64-hex SHA-256 hashes (e.g. osu.Game.Rulesets.Osu.dll) into a deduplicated lowercase list.
     *
     * @return string[]
     */
    public static function normalizeSha256Hashes(mixed $raw): array
    {
        if (is_array($raw)) {
            $raw = implode(',', $raw);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $out = [];
        foreach (preg_split('/[\s,;]+/', strtolower(trim($raw))) ?: [] as $part) {
            if (preg_match('/\A[0-9a-f]{64}\z/', $part) === 1 && !in_array($part, $out, true)) {
                $out[] = $part;
            }
        }

        return $out;
    }

    /** Normalizes a GitHub "owner/repo" string (accepts full https://github.com/owner/repo URLs too), or returns null. */
    public static function normalizeGithubRepo(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $clean = trim($raw);
        if (preg_match('#\Ahttps?://github\.com/([A-Za-z0-9._-]+/[A-Za-z0-9._-]+?)(?:\.git|/releases.*|/)?\z#i', $clean, $m) === 1) {
            $clean = $m[1];
        }

        return preg_match('/\A[A-Za-z0-9._-]{1,64}\/[A-Za-z0-9._-]{1,64}\z/', $clean) === 1 ? $clean : null;
    }

    /**
     * Parses LazerGuard's signed env context ("k=v;k=v") into a lowercase key => value map.
     *
     * @return array<string, string>
     */
    public static function parseGuardEnv(?string $env): array
    {
        if (!is_string($env) || trim($env) === '') {
            return [];
        }

        $out = [];
        foreach (explode(';', $env) as $part) {
            $eq = strpos($part, '=');
            if ($eq === false || $eq <= 0) {
                continue;
            }
            $k = strtolower(trim(substr($part, 0, $eq)));
            $v = trim(substr($part, $eq + 1));
            if ($k !== '' && $v !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * Builds a TumThai/osu!(stable)-compatible 5-part client_hashes string
     * (`path_md5::adapters_md5:uninstall_md5:machine_md5:`) from Partner Guard's signed `env` fields, or null.
     *
     * @param array<string, string> $env
     */
    public static function partnerClientHashesFromEnv(array $env): ?string
    {
        $pPath = strtolower(trim($env['p_path'] ?? ''));
        $pAdp = strtolower(trim($env['p_adp'] ?? ''));
        $pUid = strtolower(trim($env['p_uid'] ?? ''));
        $pMid = strtolower(trim($env['p_mid'] ?? ''));

        if (
            preg_match('/\A[0-9a-f]{32}\z/', $pPath) !== 1
            || preg_match('/\A[0-9a-f]{32}\z/', $pAdp) !== 1
            || preg_match('/\A[0-9a-f]{32}\z/', $pUid) !== 1
            || ($pMid !== '' && preg_match('/\A[0-9a-f]{32}\z/', $pMid) !== 1)
        ) {
            return null;
        }

        return "{$pPath}::{$pAdp}:{$pUid}:{$pMid}:";
    }

    /**
     * Fetches the latest GitHub Release for $repo, extracts osu.Game.dll MD5 + osu.Game.Rulesets.Osu.dll SHA-256
     * (from checksums JSON asset or desktop .zip archive), and verifies whether third-party assist locks appear intact.
     *
     * @return array{ok: bool, error?: string, repo: string, tag?: string, url?: string, published_at?: string, version_hashes: string[], ruleset_hashes: string[], lock_status: string, lock_detail: string, notes: string[]}
     */
    public static function inspectGithubRelease(string $repo): array
    {
        $cleanRepo = static::normalizeGithubRepo($repo);
        if ($cleanRepo === null) {
            return ['ok' => false, 'error' => 'Invalid GitHub repo (expected owner/repo).', 'repo' => $repo, 'version_hashes' => [], 'ruleset_hashes' => [], 'lock_status' => 'unknown', 'lock_detail' => '', 'notes' => []];
        }

        try {
            $resp = \Illuminate\Support\Facades\Http::timeout(12)
                ->withHeaders([
                    'User-Agent' => 'somtum-partner-checker/1.0',
                    'Accept' => 'application/vnd.github+json',
                ])
                ->get("https://api.github.com/repos/{$cleanRepo}/releases/latest");
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'GitHub API request failed: '.$e->getMessage(), 'repo' => $cleanRepo, 'version_hashes' => [], 'ruleset_hashes' => [], 'lock_status' => 'unknown', 'lock_detail' => '', 'notes' => []];
        }

        if (!$resp->successful() || !is_array($release = $resp->json())) {
            return ['ok' => false, 'error' => "GitHub API returned HTTP {$resp->status()} for {$cleanRepo}.", 'repo' => $cleanRepo, 'version_hashes' => [], 'ruleset_hashes' => [], 'lock_status' => 'unknown', 'lock_detail' => '', 'notes' => []];
        }

        $tag = (string) ($release['tag_name'] ?? '');
        $url = (string) ($release['html_url'] ?? "https://github.com/{$cleanRepo}/releases");
        $publishedAt = (string) ($release['published_at'] ?? '');
        $body = (string) ($release['body'] ?? '');
        $assets = is_array($release['assets'] ?? null) ? $release['assets'] : [];

        $versionHashes = [];
        $rulesetHashes = [];
        $notes = [];
        $lockStatus = 'unchecked';
        $lockDetail = 'No desktop archive inspected.';

        // 1. Check for any explicitly published somtum-hashes.json / checksums JSON asset (informational only —
        // never auto-merged into version_hashes without binary verification).
        foreach ($assets as $asset) {
            $name = strtolower((string) ($asset['name'] ?? ''));
            $dlUrl = (string) ($asset['browser_download_url'] ?? '');
            $size = (int) ($asset['size'] ?? 0);
            if ($dlUrl !== '' && $size > 0 && $size <= 512 * 1024 && (str_contains($name, 'hash') || str_contains($name, 'checksum')) && str_ends_with($name, '.json')) {
                try {
                    $j = \Illuminate\Support\Facades\Http::timeout(10)->withHeaders(['User-Agent' => 'somtum-partner-checker/1.0'])->get($dlUrl)->json();
                    if (is_array($j)) {
                        $claimedV = static::normalizeVersionHashes($j['version_hashes'] ?? $j['hashes'] ?? []);
                        $claimedR = static::normalizeSha256Hashes($j['ruleset_hashes'] ?? []);
                        $notes[] = "Manifest {$asset['name']} claims ".count($claimedV).' version hash(es) and '.count($claimedR).' ruleset hash(es) (only archive-verified hashes are auto-queued).';
                    }
                } catch (\Throwable) {
                }
            }
        }

        // 2. Note any 32-hex MD5s in release notes without trusting them blindly.
        if (preg_match_all('/\b([0-9a-f]{32})\b/i', $body, $m32) && $m32[1] !== []) {
            $notes[] = 'Release notes mention '.count(array_unique(array_map('strtolower', $m32[1]))).' MD5(s) (not auto-trusted without binary download).';
        }

        // 3. Download desktop .zip / Velopack *-full.nupkg assets (win/linux/mac/portable <= 450 MB, up to 5) to independently hash
        // osu.Game.dll + osu.Game.Rulesets.Osu.dll across every desktop runner and check third-party lock references.
        $zipAssets = [];
        foreach ($assets as $asset) {
            $name = strtolower((string) ($asset['name'] ?? ''));
            $size = (int) ($asset['size'] ?? 0);
            $dlUrl = (string) ($asset['browser_download_url'] ?? '');
            $isZipOrFullNupkg = str_ends_with($name, '.zip') || str_ends_with($name, '-full.nupkg');
            if ($dlUrl === '' || !$isZipOrFullNupkg || $size <= 1024 || $size > 450 * 1024 * 1024) {
                continue;
            }
            if (
                str_ends_with($name, '-full.nupkg')
                || str_contains($name, 'linux')
                || str_contains($name, 'win')
                || str_contains($name, 'osx')
                || str_contains($name, 'mac')
                || str_contains($name, 'intel')
                || str_contains($name, 'silicon')
                || str_contains($name, 'portable')
            ) {
                $zipAssets[] = $asset;
                if (count($zipAssets) >= 5) {
                    break;
                }
            }
        }

        if ($zipAssets !== [] && class_exists(\ZipArchive::class)) {
            foreach ($zipAssets as $chosenZip) {
                $tmp = tempnam(sys_get_temp_dir(), 'partner_rel_');
                if (!is_string($tmp)) {
                    continue;
                }
                try {
                    $dl = \Illuminate\Support\Facades\Http::timeout(120)
                        ->withHeaders(['User-Agent' => 'somtum-partner-checker/1.0'])
                        ->sink($tmp)
                        ->get((string) $chosenZip['browser_download_url']);

                    if ($dl->successful()) {
                        $zip = new \ZipArchive();
                        if ($zip->open($tmp) === true) {
                            $gameBytes = null;
                            $osuRulesetBytes = null;
                            for ($i = 0; $i < $zip->numFiles; $i++) {
                                $entry = (string) $zip->getNameIndex($i);
                                $base = strtolower(basename($entry));
                                if ($base === 'osu.game.dll' && $gameBytes === null) {
                                    $gameBytes = $zip->getFromIndex($i);
                                } elseif ($base === 'osu.game.rulesets.osu.dll' && $osuRulesetBytes === null) {
                                    $osuRulesetBytes = $zip->getFromIndex($i);
                                }
                                if ($gameBytes !== null && $osuRulesetBytes !== null) {
                                    break;
                                }
                            }
                            $zip->close();

                            if (is_string($gameBytes) && $gameBytes !== '') {
                                $md5 = md5($gameBytes);
                                $versionHashes[] = $md5;
                                $notes[] = "Verified osu.Game.dll MD5 from {$chosenZip['name']}: {$md5}";
                            }
                            if (is_string($osuRulesetBytes) && $osuRulesetBytes !== '') {
                                $sha = hash('sha256', $osuRulesetBytes);
                                $rulesetHashes[] = $sha;
                                $notes[] = "Verified osu.Game.Rulesets.Osu.dll SHA-256 ({$chosenZip['name']}): {$sha}";

                                if ($lockStatus === 'unchecked') {
                                    $hasAim = str_contains($osuRulesetBytes, 'AimAssistController');
                                    $hasRelax = str_contains($osuRulesetBytes, 'RelaxController');
                                    $has3pRef = str_contains($osuRulesetBytes, 'IsThirdPartyServer');
                                    if (!$hasAim && !$hasRelax) {
                                        $lockStatus = 'ok';
                                        $lockDetail = 'No custom AimAssist/Relax controllers present in osu.Game.Rulesets.Osu.dll.';
                                    } elseif ($has3pRef) {
                                        $lockStatus = 'ok';
                                        $lockDetail = 'Found IsThirdPartyServer reference in osu.Game.Rulesets.Osu.dll (spot-check AimAssistController/RelaxController IL on major updates).';
                                    } else {
                                        $lockStatus = 'warn';
                                        $lockDetail = 'WARNING: AimAssistController/RelaxController found in osu.Game.Rulesets.Osu.dll WITHOUT IsThirdPartyServer reference! Inspect manually before approving.';
                                    }
                                }
                            }
                        }
                    } else {
                        $notes[] = "Could not download {$chosenZip['name']} (HTTP {$dl->status()})";
                    }
                } catch (\Throwable $e) {
                    $notes[] = "Archive check skipped ({$chosenZip['name']}): {$e->getMessage()}";
                } finally {
                    @unlink($tmp);
                }
            }
        }

        // 4. Derive Android stand-in MD5 if an APK asset is present and tag looks like a version.
        // Morasooma builds Android with `-p:Version=${VERSION#v}` (e.g. `2026.1213.0-Android` or `2026.1223.2-somtum-Android`),
        // while standard lazer tags use `<ver>-lazer-Android`.
        foreach ($assets as $asset) {
            if (str_ends_with(strtolower((string) ($asset['name'] ?? '')), '.apk')) {
                $cleanSemver = ltrim(trim($tag), 'vV');
                if ($cleanSemver !== '' && preg_match('/\A\d{4}\.\d{3,4}\.\d+(?:-[A-Za-z0-9._-]+)?\z/', $cleanSemver) === 1) {
                    $semverMd5 = md5($cleanSemver.'-Android');
                    $versionHashes[] = $semverMd5;
                    $notes[] = "Derived Android stand-in MD5 ({$cleanSemver}-Android): {$semverMd5}";
                }
                if (preg_match('/(\d{4}\.\d{3,4}\.\d+)/', $tag, $mv) === 1 && $cleanSemver !== $mv[1].'-lazer') {
                    $androidMd5 = md5($mv[1].'-lazer-Android');
                    $versionHashes[] = $androidMd5;
                    $notes[] = "Derived Android stand-in MD5 ({$mv[1]}-lazer-Android): {$androidMd5}";
                }
                break;
            }
        }

        return [
            'ok' => true,
            'repo' => $cleanRepo,
            'tag' => $tag,
            'url' => $url,
            'published_at' => $publishedAt,
            'version_hashes' => array_values(array_unique($versionHashes)),
            'ruleset_hashes' => array_values(array_unique($rulesetHashes)),
            'lock_status' => $lockStatus,
            'lock_detail' => $lockDetail,
            'notes' => $notes,
        ];
    }

    /**
     * Finds the enabled Partner Client matching a score-token request's `version_hash` (osu.Game.dll MD5),
     * checking official `version_hashes` first and per-developer/tester unpublished `dev_builds` second when $user is given.
     *
     * @return array{name: string, slug: string, enabled: bool, note: string, version_hashes?: string[]}|null
     */
    public static function matchPartnerClient(?string $versionHash, User|int|null $user = null): ?array
    {
        $clean = strtolower(trim((string) $versionHash));
        if (preg_match('/\A[0-9a-f]{32}\z/', $clean) !== 1) {
            return null;
        }

        $userId = $user instanceof User ? (int) $user->getKey() : (is_int($user) ? $user : 0);

        foreach (static::approvedClients() as $client) {
            if (empty($client['enabled'])) {
                continue;
            }
            $hashes = static::normalizeVersionHashes($client['version_hashes'] ?? []);
            if (in_array($clean, $hashes, true)) {
                return $client + ['matched_via' => 'release'];
            }

            foreach ((array) ($client['dev_builds'] ?? []) as $dev) {
                if (!is_array($dev)) {
                    continue;
                }
                $devVh = strtolower(trim((string) ($dev['version_hash'] ?? '')));
                if ($devVh === '' || $devVh !== $clean) {
                    continue;
                }
                $allowedIds = array_values(array_filter(array_map('intval', (array) ($dev['allowed_user_ids'] ?? [])), fn ($id) => $id > 0));
                if ($allowedIds !== [] && ($userId <= 0 || !in_array($userId, $allowedIds, true))) {
                    continue;
                }

                $matched = $client;
                $matched['matched_via'] = 'dev_build';
                if (isset($dev['shared_by'])) {
                    if (empty($client['bypass_unlock_when_guarded']) || ($client['slug'] ?? '') !== 'morasooma'
                        || !preg_match('/\A[a-f0-9]{64}\z/', $dev['ruleset_hash'] ?? '')) {
                        continue;
                    }
                    $matched['shared_api_version'] = (int) ($dev['api_version'] ?? 0);
                }
                $matched['dev_build_label'] = (string) ($dev['label'] ?? 'dev build');
                $devRh = strtolower(trim((string) ($dev['ruleset_hash'] ?? '')));
                if (preg_match('/\A[0-9a-f]{64}\z/', $devRh) === 1) {
                    $matched['ruleset_hashes'] = [$devRh];
                }

                return $matched;
            }
        }

        // Trusted partner developers (`trusted_dev_user_ids`): allow guardedPartnerCheck to verify and auto-whitelist
        // their unpublished dev build on the fly (scoped strictly to their user_id) once Partner Guard reports 0x0 verified.
        if ($userId > 0) {
            foreach (static::approvedClients() as $client) {
                if (empty($client['enabled'])) {
                    continue;
                }
                $trustedDevs = array_values(array_filter(array_map('intval', (array) ($client['trusted_dev_user_ids'] ?? [])), fn ($id) => $id > 0));
                if (in_array($userId, $trustedDevs, true) && !in_array($userId, $client['shared_dev_user_ids'] ?? [], true)) {
                    $matched = $client;
                    $matched['matched_via'] = 'trusted_dev';
                    $matched['ruleset_hashes'] = [];

                    return $matched;
                }
            }
        }

        return null;
    }

    /**
     * Automatically persists a Partner Guard-verified unpublished build into `dev_builds` scoped strictly to `$userId`
     * when `$userId` is listed in the partner client's `trusted_dev_user_ids`.
     */
    public static function recordAutoWhitelistedDevBuild(string $slug, int $userId, string $versionHash, string $rulesetHash = '', ?string $clientLabel = null): bool
    {
        $cleanSlug = strtolower(trim($slug));
        $cleanVh = strtolower(trim($versionHash));
        $cleanRh = strtolower(trim($rulesetHash));

        if (
            $cleanSlug === ''
            || $userId <= 0
            || preg_match('/\A[0-9a-f]{32}\z/', $cleanVh) !== 1
            || ($cleanRh !== '' && preg_match('/\A[0-9a-f]{64}\z/', $cleanRh) !== 1)
        ) {
            return false;
        }

        $clients = static::approvedClients();
        $saved = false;

        foreach ($clients as &$client) {
            if (strtolower((string) ($client['slug'] ?? '')) !== $cleanSlug || empty($client['enabled'])) {
                continue;
            }

            $trustedDevs = array_values(array_filter(array_map('intval', (array) ($client['trusted_dev_user_ids'] ?? [])), fn ($id) => $id > 0));
            if (!in_array($userId, $trustedDevs, true) || in_array($userId, $client['shared_dev_user_ids'] ?? [], true)) {
                return false;
            }

            $globalV = static::normalizeVersionHashes($client['version_hashes'] ?? []);
            $globalR = static::normalizeSha256Hashes($client['ruleset_hashes'] ?? []);
            if (in_array($cleanVh, $globalV, true) && ($globalR === [] || $cleanRh === '' || in_array($cleanRh, $globalR, true))) {
                return false;
            }

            $devBuilds = is_array($client['dev_builds'] ?? null) ? $client['dev_builds'] : [];
            foreach ($devBuilds as &$existing) {
                if (!is_array($existing) || strtolower((string) ($existing['version_hash'] ?? '')) !== $cleanVh) {
                    continue;
                }
                $existingRh = strtolower(trim((string) ($existing['ruleset_hash'] ?? '')));
                if ($existingRh !== '' && $cleanRh !== '' && $existingRh !== $cleanRh) {
                    continue;
                }
                $allowed = array_values(array_filter(array_map('intval', (array) ($existing['allowed_user_ids'] ?? [])), fn ($id) => $id > 0));
                if ($allowed === [] || in_array($userId, $allowed, true)) {
                    return false;
                }
                $allowed[] = $userId;
                $existing['allowed_user_ids'] = array_values(array_unique($allowed));
                $client['dev_builds'] = $devBuilds;
                $saved = true;
                break 2;
            }
            unset($existing);

            $cleanLabel = trim((string) ($clientLabel ?? ''));
            $label = $cleanLabel !== ''
                ? mb_substr("Auto-whitelisted ({$cleanLabel})", 0, 80)
                : "Auto-whitelisted (user #{$userId})";

            $devBuilds[] = [
                'label' => $label,
                'version_hash' => $cleanVh,
                'ruleset_hash' => $cleanRh,
                'allowed_user_ids' => [$userId],
                'auto_whitelisted' => true,
                'added_at' => Carbon::now()->toIso8601String(),
            ];

            // Cap auto-whitelisted history at 25 entries per partner while keeping all manually added entries intact.
            $manual = [];
            $auto = [];
            foreach ($devBuilds as $entry) {
                if (!empty($entry['auto_whitelisted'])) {
                    $auto[] = $entry;
                } else {
                    $manual[] = $entry;
                }
            }
            if (count($auto) > 25) {
                $auto = array_slice($auto, -25);
            }
            $client['dev_builds'] = array_merge($manual, $auto);
            $saved = true;
            break;
        }
        unset($client);

        if ($saved) {
            static::saveApprovedClients($clients);
            \Log::info('tomyum partner dev build auto-whitelisted', [
                'slug' => $cleanSlug,
                'user_id' => $userId,
                'version_hash' => $cleanVh,
                'ruleset_hash' => $cleanRh,
            ]);
        }

        return $saved;
    }

    /**
     * Resolves comma/space-separated usernames or numeric user IDs into deduplicated positive integer user IDs.
     *
     * @return int[]
     */
    public static function resolveUserTargets(mixed $raw): array
    {
        if (is_array($raw)) {
            $raw = implode(',', $raw);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $ids = [];
        foreach (preg_split('/[,;\n]+/', $raw) ?: [] as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if (ctype_digit($token)) {
                $uid = (int) $token;
                if ($uid > 0 && User::whereKey($uid)->exists()) {
                    $ids[] = $uid;
                }
                continue;
            }
            $found = User::whereRaw('LOWER(username) = ?', [mb_strtolower($token)])->value('user_id');
            if ($found !== null && (int) $found > 0) {
                $ids[] = (int) $found;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Inspects an uploaded local private build archive (.zip / *-full.nupkg) or direct osu.Game.dll (+ osu.Game.Rulesets.Osu.dll)
     * before any GitHub release exists, verifying third-party lock references identically to inspectGithubRelease().
     *
     * @param array<int, \Illuminate\Http\UploadedFile|null> $uploadedFiles
     * @return array{ok: bool, error?: string, tag: string, version_hashes: string[], ruleset_hashes: string[], lock_status: string, lock_detail: string, notes: string[]}
     */
    public static function inspectUploadedBuild(array $uploadedFiles, string $label = 'private-build'): array
    {
        $versionHashes = [];
        $rulesetHashes = [];
        $notes = [];
        $lockStatus = 'unchecked';
        $lockDetail = 'No osu.Game.Rulesets.Osu.dll inspected.';

        $checkRulesetLock = function (string $osuRulesetBytes, string $sourceName) use (&$rulesetHashes, &$notes, &$lockStatus, &$lockDetail): void {
            if ($osuRulesetBytes === '') {
                return;
            }
            $sha = hash('sha256', $osuRulesetBytes);
            $rulesetHashes[] = $sha;
            $notes[] = "Verified osu.Game.Rulesets.Osu.dll SHA-256 ({$sourceName}): {$sha}";

            $hasAim = str_contains($osuRulesetBytes, 'AimAssistController');
            $hasRelax = str_contains($osuRulesetBytes, 'RelaxController');
            $has3pRef = str_contains($osuRulesetBytes, 'IsThirdPartyServer');
            if (!$hasAim && !$hasRelax) {
                if ($lockStatus !== 'warn') {
                    $lockStatus = 'ok';
                    $lockDetail = 'No custom AimAssist/Relax controllers present in osu.Game.Rulesets.Osu.dll.';
                }
            } elseif ($has3pRef) {
                if ($lockStatus !== 'warn') {
                    $lockStatus = 'ok';
                    $lockDetail = 'Found IsThirdPartyServer reference in osu.Game.Rulesets.Osu.dll.';
                }
            } else {
                $lockStatus = 'warn';
                $lockDetail = 'WARNING: AimAssistController/RelaxController found WITHOUT IsThirdPartyServer reference!';
            }
        };

        foreach ($uploadedFiles as $file) {
            if ($file === null || !$file->isValid()) {
                continue;
            }
            $origName = (string) $file->getClientOriginalName();
            $lowerName = strtolower($origName);
            $realPath = $file->getRealPath();
            if (!is_string($realPath) || $realPath === '' || !is_file($realPath)) {
                continue;
            }

            if ($lowerName === 'osu.game.dll') {
                $bytes = @file_get_contents($realPath);
                if (is_string($bytes) && $bytes !== '') {
                    $md5 = md5($bytes);
                    $versionHashes[] = $md5;
                    $notes[] = "Verified uploaded osu.Game.dll MD5: {$md5}";
                }
            } elseif ($lowerName === 'osu.game.rulesets.osu.dll') {
                $bytes = @file_get_contents($realPath);
                if (is_string($bytes) && $bytes !== '') {
                    $checkRulesetLock($bytes, $origName);
                }
            } elseif ((str_ends_with($lowerName, '.zip') || str_ends_with($lowerName, '.nupkg')) && class_exists(\ZipArchive::class)) {
                $zip = new \ZipArchive();
                if ($zip->open($realPath) === true) {
                    $gameBytes = null;
                    $osuRulesetBytes = null;
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $entry = (string) $zip->getNameIndex($i);
                        $base = strtolower(basename($entry));
                        if ($base === 'osu.game.dll' && $gameBytes === null) {
                            $gameBytes = $zip->getFromIndex($i);
                        } elseif ($base === 'osu.game.rulesets.osu.dll' && $osuRulesetBytes === null) {
                            $osuRulesetBytes = $zip->getFromIndex($i);
                        }
                        if ($gameBytes !== null && $osuRulesetBytes !== null) {
                            break;
                        }
                    }
                    $zip->close();

                    if (is_string($gameBytes) && $gameBytes !== '') {
                        $md5 = md5($gameBytes);
                        $versionHashes[] = $md5;
                        $notes[] = "Verified osu.Game.dll MD5 from {$origName}: {$md5}";
                    }
                    if (is_string($osuRulesetBytes) && $osuRulesetBytes !== '') {
                        $checkRulesetLock($osuRulesetBytes, $origName);
                    }
                } else {
                    $notes[] = "Could not open {$origName} as a ZIP/nupkg archive.";
                }
            } else {
                $notes[] = "Skipped unrecognized file {$origName} (upload a .zip, *-full.nupkg, osu.Game.dll, or osu.Game.Rulesets.Osu.dll).";
            }
        }

        $versionHashes = array_values(array_unique($versionHashes));
        $rulesetHashes = array_values(array_unique($rulesetHashes));
        if ($versionHashes === [] && $rulesetHashes === []) {
            return [
                'ok' => false,
                'error' => 'No osu.Game.dll or osu.Game.Rulesets.Osu.dll found in the uploaded file(s).',
                'tag' => $label,
                'version_hashes' => [],
                'ruleset_hashes' => [],
                'lock_status' => 'unknown',
                'lock_detail' => '',
                'notes' => $notes,
            ];
        }

        return [
            'ok' => true,
            'repo' => 'local upload',
            'tag' => $label !== '' ? $label : 'private-build',
            'url' => '#',
            'published_at' => Carbon::now()->toIso8601String(),
            'version_hashes' => $versionHashes,
            'ruleset_hashes' => $rulesetHashes,
            'lock_status' => $lockStatus,
            'lock_detail' => $lockDetail,
            'notes' => $notes,
        ];
    }

    /**
     * Fetches recent live/cached Partner Guard sessions from TomYum (`GET /_admin/lazer/partner-sessions`)
     * so staff can see unpublished partner dev builds (such as a Morasooma dev testing PR #10) and whitelist them in 1 click.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function recentPartnerSessions(int $limit = 25): array
    {
        try {
            $resp = (new TomYumAdmin())->withTimeout(4)->get('/lazer/partner-sessions', ['limit' => $limit]);
            if (!$resp->successful()) {
                return [];
            }
            $rawSessions = $resp->json('sessions');
            if (!is_array($rawSessions)) {
                return [];
            }
        } catch (\Throwable) {
            return [];
        }

        $clientsBySlug = [];
        foreach (static::approvedClients() as $c) {
            $s = strtolower(trim((string) ($c['slug'] ?? '')));
            if ($s !== '') {
                $clientsBySlug[$s] = $c;
            }
        }

        $out = [];
        foreach ($rawSessions as $row) {
            if (!is_array($row)) {
                continue;
            }
            $env = static::parseGuardEnv(is_string($row['env'] ?? null) ? $row['env'] : null);
            $partnerSlug = strtolower(trim((string) ($row['partner'] ?? ($env['partner'] ?? ''))));
            $gameMd5 = strtolower(trim((string) ($env['game_md5'] ?? '')));
            $osuRSha = strtolower(trim((string) ($env['osu_r_sha'] ?? '')));
            $uid = (int) ($row['user_id'] ?? 0);

            $whitelistState = 'unwhitelisted';
            if ($partnerSlug !== '' && isset($clientsBySlug[$partnerSlug]) && preg_match('/\A[0-9a-f]{32}\z/', $gameMd5) === 1) {
                $partner = $clientsBySlug[$partnerSlug];
                $platformLower = strtolower(trim((string) ($row['platform'] ?? '')));
                $isPackedMobile = in_array($platformLower, ['android', 'ios'], true);
                if (
                    ($row['guard'] ?? '') === 'verified'
                    && (int) ($row['findings'] ?? 0) === 0
                    && $uid > 0
                    && ($isPackedMobile || preg_match('/\A[0-9a-f]{64}\z/', $osuRSha) === 1)
                ) {
                    $trustedDevs = array_map('intval', (array) ($partner['trusted_dev_user_ids'] ?? []));
                    if (in_array($uid, $trustedDevs, true) && static::recordAutoWhitelistedDevBuild($partnerSlug, $uid, $gameMd5, $isPackedMobile ? '' : $osuRSha, (string) ($env['client'] ?? ''))) {
                        foreach (static::approvedClients() as $reloaded) {
                            $rs = strtolower(trim((string) ($reloaded['slug'] ?? '')));
                            if ($rs !== '') {
                                $clientsBySlug[$rs] = $reloaded;
                            }
                        }
                        $partner = $clientsBySlug[$partnerSlug] ?? $partner;
                    }
                }
                $globalV = static::normalizeVersionHashes($partner['version_hashes'] ?? []);
                $globalR = static::normalizeSha256Hashes($partner['ruleset_hashes'] ?? []);
                $rulesetOk = $globalR === [] || $osuRSha === '' || in_array($osuRSha, $globalR, true);
                if (in_array($gameMd5, $globalV, true) && $rulesetOk) {
                    $whitelistState = 'global';
                } else {
                    foreach ((array) ($partner['dev_builds'] ?? []) as $dev) {
                        if (!is_array($dev) || strtolower((string) ($dev['version_hash'] ?? '')) !== $gameMd5) {
                            continue;
                        }
                        $devRh = strtolower(trim((string) ($dev['ruleset_hash'] ?? '')));
                        if ($devRh !== '' && $osuRSha !== '' && $devRh !== $osuRSha) {
                            continue;
                        }
                        $allowed = array_map('intval', (array) ($dev['allowed_user_ids'] ?? []));
                        if ($allowed === [] || in_array($uid, $allowed, true)) {
                            $whitelistState = 'dev';
                            break;
                        }
                    }
                }
            }

            $out[] = [
                'user_id' => $uid,
                'username' => (string) ($row['username'] ?? ('User #'.$uid)),
                'partner' => $partnerSlug !== '' ? $partnerSlug : 'unknown',
                'client_label' => (string) ($env['client'] ?? $partnerSlug),
                'platform' => (string) ($row['platform'] ?? 'unknown'),
                'guard' => (string) ($row['guard'] ?? 'unknown'),
                'build_id' => (string) ($row['build_id'] ?? ''),
                'findings' => (int) ($row['findings'] ?? 0),
                'game_md5' => $gameMd5,
                'osu_r_sha' => $osuRSha,
                'last_report_at' => (string) ($row['last_report_at'] ?? ($row['started_at'] ?? '')),
                'ended' => !empty($row['ended']),
                'lapsed' => !empty($row['lapsed']),
                'whitelist_state' => $whitelistState,
            ];
        }

        return $out;
    }

    /**
     * Checks configured GitHub repositories for partner clients with `track_releases` enabled.
     * When `auto_approve_releases` is enabled and the release passes third-party lock verification (`lock_status === 'ok'`),
     * automatically appends the verified archive hashes; otherwise records `pending_release` for 1-click admin approval.
     *
     * @return array<int, string> Summary log lines.
     */
    public static function syncTrackedReleases(bool $forceInspect = false): array
    {
        // Also sweep any online trusted partner developers (`trusted_dev_user_ids`) so their verified sessions
        // are auto-whitelisted even before their first score submission.
        static::recentPartnerSessions(50);

        $clients = static::approvedClients();
        if ($clients === []) {
            return [];
        }

        $changed = false;
        $logs = [];
        $nowIso = Carbon::now()->toIso8601String();

        foreach ($clients as &$client) {
            if (empty($client['enabled']) || empty($client['track_releases'])) {
                continue;
            }
            $repo = static::normalizeGithubRepo($client['github_repo'] ?? null);
            if ($repo === null) {
                continue;
            }

            try {
                $headResp = \Illuminate\Support\Facades\Http::timeout(15)
                    ->withHeaders([
                        'Accept' => 'application/vnd.github+json',
                        'User-Agent' => 'somtum-partner-checker/1.0',
                    ])
                    ->get("https://api.github.com/repos/{$repo}/releases/latest");

                $client['last_checked_at'] = $nowIso;
                $changed = true;

                if (!$headResp->successful() || !is_array($relMeta = $headResp->json())) {
                    $logs[] = "{$client['slug']} ({$repo}): GitHub HTTP {$headResp->status()}";
                    continue;
                }

                $latestTag = trim((string) ($relMeta['tag_name'] ?? ''));
                if ($latestTag === '') {
                    continue;
                }

                $lastApproved = (string) ($client['last_approved_tag'] ?? '');
                $pendingTag = (string) (($client['pending_release']['tag'] ?? '') ?: '');
                if (!$forceInspect && ($latestTag === $lastApproved || $latestTag === $pendingTag)) {
                    $logs[] = "{$client['slug']} ({$repo}): up to date ({$latestTag})";
                    continue;
                }

                $inspected = static::inspectGithubRelease($repo);
                if (empty($inspected['ok'])) {
                    $logs[] = "{$client['slug']} ({$repo} {$latestTag}): inspect failed";
                    continue;
                }

                $newV = static::normalizeVersionHashes($inspected['version_hashes'] ?? []);
                $newR = static::normalizeSha256Hashes($inspected['ruleset_hashes'] ?? []);

                if (!empty($client['auto_approve_releases']) && ($inspected['lock_status'] ?? '') === 'ok' && $newV !== []) {
                    $client['version_hashes'] = array_values(array_unique(array_merge(
                        static::normalizeVersionHashes($client['version_hashes'] ?? []),
                        $newV
                    )));
                    $client['ruleset_hashes'] = array_values(array_unique(array_merge(
                        static::normalizeSha256Hashes($client['ruleset_hashes'] ?? []),
                        $newR
                    )));
                    $client['last_approved_tag'] = $latestTag;
                    unset($client['pending_release']);
                    $msg = "Auto-approved {$repo} {$latestTag} for {$client['slug']} (+".count($newV).' version, +'.count($newR).' ruleset hashes).';
                    \Log::info('tomyum partner release auto-approved', ['slug' => $client['slug'], 'repo' => $repo, 'tag' => $latestTag]);
                    $logs[] = $msg;
                } else {
                    $client['pending_release'] = [
                        'repo' => $repo,
                        'tag' => $latestTag,
                        'url' => (string) ($inspected['url'] ?? ''),
                        'version_hashes' => $newV,
                        'ruleset_hashes' => $newR,
                        'lock_status' => (string) ($inspected['lock_status'] ?? 'unknown'),
                        'lock_detail' => (string) ($inspected['lock_detail'] ?? ''),
                        'detected_at' => $nowIso,
                    ];
                    $logs[] = "Queued {$repo} {$latestTag} for {$client['slug']} review (lock={$inspected['lock_status']}).";
                }
            } catch (\Throwable $e) {
                $logs[] = "{$client['slug']} ({$repo}): {$e->getMessage()}";
            }
        }
        unset($client);

        if ($changed) {
            static::saveApprovedClients($clients);
        }

        return $logs;
    }

    /**
     * Partner clients approved by staff in tomyum_site_settings.
     *
     * @return array<int, array{name: string, slug: string, enabled: bool, note: string}>
     */
    public static function approvedClients(): array
    {
        try {
            $raw = DB::table('tomyum_site_settings')->where('name', static::SETTINGS_KEY)->value('value');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
        } catch (\Throwable) {
        }

        return [];
    }

    /**
     * @param array<int, array{name: string, slug: string, enabled: bool, note: string}> $clients
     */
    public static function saveApprovedClients(array $clients): void
    {
        $json = json_encode(array_values($clients), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $now = Carbon::now();

        if (DB::table('tomyum_site_settings')->where('name', static::SETTINGS_KEY)->exists()) {
            DB::table('tomyum_site_settings')->where('name', static::SETTINGS_KEY)->update([
                'value' => $json,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('tomyum_site_settings')->insert([
                'name' => static::SETTINGS_KEY,
                'value' => $json,
                'updated_at' => $now,
            ]);
        }
    }
}
