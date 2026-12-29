<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * TomYum: TumThai's machine hashes (the X-TumThai-Client header, in osu!(stable)'s client hash format) and
 * stable's machine rules for them.
 *
 * TumThai sends the header on every request to a TomYum server, its sign-in included. Another lazer
 * client (or TumThai set to a non-TomYum server) sends none: it can sign in, but can't submit scores while
 * TOMYUM_LAZER_REQUIRE_CLIENT is on. A sign-in or a play whose hashes share a machine with a restricted or
 * banned account is refused as on stable (TomYum decides, so both clients follow one set of rules, and a
 * lazer account is matched against stable accounts too).
 */
class TomYumLazerClient
{
    public const HEADER = 'X-TumThai-Client';

    /**
     * TumThai on Android: the enabled accessibility apps (auto-tappers and macro apps use one), comma separated; absent
     * when there are none.
     */
    public const GESTURES_HEADER = 'X-TumThai-Gestures';

    /** What a TumThai understands beyond osu!lazer (comma separated), e.g. "playstyles": the website's extra playstyles. */
    public const FEATURES_HEADER = 'X-TumThai-Features';

    private const CHECK_FAILED_NOTICE = 'Score submission paused. The server could not verify this game session. Restart the game. If this continues, send staff the exact message and time.';

    /** Whether the request's client says it understands $feature (another lazer client says nothing). */
    public static function knows(string $feature): bool
    {
        $raw = request()?->header(static::FEATURES_HEADER);

        return is_string($raw) && in_array($feature, array_map('trim', explode(',', strtolower($raw))), true);
    }

    /** A machine already checked isn't asked about again for this long (seconds). */
    private const CACHE_SECONDS = 600;

    /** How long a verified client anti-cheat session stays cached between score tokens (seconds, < 95s lapse window). */
    private const GUARD_CACHE_SECONDS = 30;

    /** Whether lazer scores need TumThai's hashes. */
    public static function required(): bool
    {
        return $GLOBALS['cfg']['osu']['scores']['tomyum_require_client'] ?? false;
    }

    /** Whether lazer scores need a live verified TumThai.Extension.dll session (ILazerGuardLookup). */
    public static function guardRequired(): bool
    {
        return (bool) ($GLOBALS['cfg']['osu']['scores']['tomyum_require_guard'] ?? false);
    }

    /**
     * The request's hashes, or null when it sent none or they aren't in stable's format
     * (<code>path_md5:adapters:adapters_md5:uninstall_md5:disk_md5:</code>).
     */
    public static function hashesFrom(Request $request): ?string
    {
        $raw = $request->header(static::HEADER);
        if (!is_string($raw) || $raw === '' || strlen($raw) > 4096) {
            return null;
        }

        // one trailing ':' ends the list (an empty machine id leaves "...::").
        $parts = explode(':', str_ends_with($raw, ':') ? substr($raw, 0, -1) : $raw);
        if (count($parts) !== 5) {
            return null;
        }

        foreach ([0, 2, 3, 4] as $i) {
            if ($parts[$i] !== '' && !preg_match('/\A[0-9a-f]{32}\z/', $parts[$i])) {
                return null;
            }
        }

        // the uninstall id is the one every TumThai has; without it this isn't TumThai.
        return $parts[3] === '' ? null : $raw;
    }

    /**
     * What TomYum says about $user on the machine $hashes came from: null when they may go on, or the
     * notice to show them. When TomYum can't be reached they're let in (as when stable's login is down)
     * and it's logged.
     */
    public static function refusal(User $user, string $hashes): ?string
    {
        $key = 'tomyum_lazer_client:'.$user->getKey().':'.md5($hashes);
        $cached = \Cache::get($key);
        if ($cached !== null) {
            return $cached === '' ? null : $cached;
        }

        try {
            $response = (new TomYumAdmin())->withTimeout(5)->post('/lazer/client-check', [
                'user_id' => $user->getKey(),
                'client_hashes' => $hashes,
            ]);
        } catch (\Throwable $e) {
            log_error($e);

            return null;
        }

        if (!$response->successful()) {
            log_error(new \Exception("TomYum's lazer client check answered {$response->status()} for user {$user->getKey()}"));

            return null;
        }

        $notice = $response->json('allowed') === true
            ? ''
            : (presence($response->json('notice')) ?? 'Please contact staff directly to create an account.');
        // a refusal is asked again sooner, so staff verifying the account (!verify) takes effect quickly.
        \Cache::put($key, $notice, $notice === '' ? static::CACHE_SECONDS : 60);

        return $notice === '' ? null : $notice;
    }

    /**
     * Option A+ pre-registration machine check for POST /users:
     * when X-TumThai-Client is present (TumThai), checks TomYum's client_hashes / HWID bans before creating the user row;
     * when absent (approved Partner Clients like Morasooma, whose HWID is checked via Partner Guard right after login), returns null.
     */
    public static function registrationRefusal(Request $request): ?string
    {
        $hashes = static::hashesFrom($request);
        if ($hashes === null) {
            return null;
        }

        $key = 'tomyum_lazer_reg_machine:'.md5($hashes);
        $cached = \Cache::get($key);
        if ($cached !== null) {
            return $cached === '' ? null : $cached;
        }

        try {
            $response = (new TomYumAdmin())->withTimeout(5)->post('/lazer/machine-check', [
                'client_hashes' => $hashes,
            ]);
        } catch (\Throwable $e) {
            log_error($e);

            return null;
        }

        if (!$response->successful()) {
            log_error(new \Exception("TomYum's lazer pre-registration machine check answered {$response->status()}"));

            return null;
        }

        $notice = $response->json('allowed') === true
            ? ''
            : (presence($response->json('notice')) ?? 'Please contact staff directly to create an account.');
        \Cache::put($key, $notice, $notice === '' ? static::CACHE_SECONDS : 60);

        return $notice === '' ? null : $notice;
    }

    /**
     * For a play: aborts when lazer scores need TumThai and this request didn't come from it (unless the player is
     * unlocked for an approved Partner Client on official modes 0..3), or when its machine is refused.
     */
    public static function assertMayPlay(Request $request, User $user): void
    {
        // Only new solo and playlist starts pass through here. Existing plays can still submit.
        $drain = storage_path('app/spectator-drain-until');
        if (is_file($drain)) {
            $until = (int) @file_get_contents($drain);
            $remaining = $until - time();
            if ($remaining > 0 && $remaining <= 180) {
                abort(503, 'Replay service is restarting. Please try again shortly.', ['Retry-After' => (string) $remaining]);
            }
        }

        static::refuseGestureApps($request, $user, 'token');

        $hashes = static::hashesFrom($request);
        if ($hashes === null) {
            $unlockRow = TomYumClientUnlock::forUser($user);
            if ($unlockRow !== null && $unlockRow->status === TomYumClientUnlock::STATUS_LIVEPLAY) {
                static::refuse('Liveplay verification is required on your account before custom-client scores can be submitted. Please open a support ticket on Discord.');
            }

            $versionHash = $request->input('version_hash');
            $cleanVersionHash = is_string($versionHash) ? strtolower(trim($versionHash)) : '';
            $partner = TomYumClientUnlock::matchPartnerClient($cleanVersionHash !== '' ? $cleanVersionHash : null, $user);

            // An already allowed API date may still be a new build on the first play.
            if ($partner === null && preg_match('/\A[a-f0-9]{32}\z/', $cleanVersionHash)) {
                TomYumMorasoomaBuilds::sync((int) $user->getKey());
                $partner = TomYumClientUnlock::matchPartnerClient($cleanVersionHash, $user);
            }

            if ($partner !== null) {
                $rulesetId = $request->input('ruleset_id');
                if (TomYumCustomRulesets::isCustomId($rulesetId)) {
                    static::refuse('Custom ruleset scores can only be submitted from TumThai. Approved Partner Clients support official modes (osu!, taiko, catch, mania).');
                }

                $isTrustedDevCandidate = ($partner['matched_via'] ?? '') === 'trusted_dev';

                // Phase 2 (and trusted-developer auto-whitelist): partner client running signed Somtum Partner Guard + matching
                // guard-measured hashes can submit official modes without manual Bootloader Unlock.
                if (!empty($partner['bypass_unlock_when_guarded']) || $isTrustedDevCandidate) {
                    $guardResult = static::guardedPartnerCheck($user, $partner, $cleanVersionHash);
                    if ($guardResult['guard'] === 'flagged') {
                        static::refuse($guardResult['notice'] ?? self::CHECK_FAILED_NOTICE);
                    }
                    if ($guardResult['allowed']) {
                        return;
                    }
                }

                if (isset($partner['shared_api_version'])) {
                    static::refuse('This shared build needs a verified Morasooma session with matching game and ruleset files.');
                }

                // Phase 1 fallback (only for already-whitelisted release/dev hashes, never for an unverified new dev hash):
                if (!$isTrustedDevCandidate && TomYumClientUnlock::isUnlocked($user, TomYumClientUnlock::SCOPE_LAZER)) {
                    return;
                }

                if (static::required()) {
                    if (!empty($partner['bypass_unlock_when_guarded'])) {
                        static::refuse(TomYumClientUnlock::selfServiceEnabled()
                            ? 'Waiting for Somtum anti-cheat verification on '.$partner['name'].'. Wait a few seconds after signing in and retry, or request Custom Client Access at '.url('/home/account/client-unlock').'.'
                            : 'Waiting for Somtum anti-cheat verification on '.$partner['name'].'. Wait a few seconds after signing in and retry.');
                    }

                    static::refuse(TomYumClientUnlock::selfServiceEnabled()
                        ? 'Scores here can only be submitted from TumThai (or an approved Partner Client after unlocking Custom Client Access at '.url('/home/account/client-unlock').').'
                        : 'Scores here can only be submitted from TumThai (or an approved Partner Client).');
                }

                return;
            }

            if (TomYumClientUnlock::isUnlocked($user, TomYumClientUnlock::SCOPE_LAZER)) {
                $rulesetId = $request->input('ruleset_id');
                if (TomYumCustomRulesets::isCustomId($rulesetId)) {
                    static::refuse('Custom ruleset scores can only be submitted from TumThai. Approved Partner Clients support official modes (osu!, taiko, catch, mania).');
                }

                if (static::required()) {
                    static::refuse('Your account is unlocked for custom clients, but this client build isn\'t an approved Partner Client release yet.');
                }

                return;
            }

            if (static::required()) {
                static::refuse(TomYumClientUnlock::selfServiceEnabled()
                    ? 'Scores here can only be submitted from TumThai (or an approved Partner Client after unlocking Custom Client Access at '.url('/home/account/client-unlock').').'
                    : 'Scores here can only be submitted from TumThai (or an approved Partner Client).');
            }

            return;
        }

        $notice = static::refusal($user, $hashes);
        if ($notice !== null) {
            static::refuse($notice);
        }

        if (static::guardRequired()) {
            $versionHash = $request->input('version_hash');
            $filesHash = $request->input('files_hash');
            $fileStatus = TomYumLazerFiles::status(
                is_string($versionHash) ? $versionHash : null,
                is_string($filesHash) ? $filesHash : null,
            );

            // Packed iOS builds ship without TumThai.Extension.dll; desktop and Android releases all report to LazerGuard.
            if ($fileStatus !== 'ios') {
                $guardNotice = static::guardRefusal($user, $hashes);
                if ($guardNotice !== null) {
                    static::refuse($guardNotice);
                }
            }
        }
    }

    /**
     * Checks whether $user has a live verified lazer client anti-cheat session for score-token creation.
     * Never blocks when TomYum itself is unreachable (same fail-open rule as machine refusal); never caches
     * an 'unknown'/'unverified' answer so a sign-in seconds earlier doesn't block the player's next attempt.
     */
    public static function guardRefusal(User $user, string $hashes): ?string
    {
        $key = 'tomyum_lazer_guard:'.$user->getKey().':'.md5($hashes);
        if (\Cache::get($key) === 'verified') {
            return null;
        }

        try {
            $response = (new TomYumAdmin())->withTimeout(5)->post('/lazer/client-check', [
                'user_id' => $user->getKey(),
                'client_hashes' => $hashes,
            ]);
        } catch (\Throwable $e) {
            log_error($e);

            return null;
        }

        if (!$response->successful()) {
            log_error(new \Exception("TomYum's lazer guard check answered {$response->status()} for user {$user->getKey()}"));

            return null;
        }

        if ($response->json('allowed') !== true) {
            return presence($response->json('notice')) ?? 'Please contact staff directly to create an account.';
        }

        $guard = (string) ($response->json('guard') ?? 'unknown');
        if ($guard === 'verified') {
            \Cache::put($key, 'verified', static::GUARD_CACHE_SECONDS);

            return null;
        }

        \Log::warning('tomyum lazer guard refused score token', [
            'user_id' => $user->getKey(),
            'guard' => $guard,
        ]);

        return $guard === 'flagged'
            ? (presence($response->json('notice')) ?? self::CHECK_FAILED_NOTICE)
            : 'The client check is not active yet. Wait a moment after signing in, then try again. If it still fails, restart your game or check for an update at '.url('/home/download').'.';
    }

    /**
     * Checks whether $user has an active verified Partner Guard session matching $partner and $versionHash.
     * Verifies:
     *  1) Live LazerGuard level === 'verified' (never 'flagged'/'unverified'/'unknown'),
     *  2) Guard session's partner slug matches $partner['slug'],
     *  3) Guard-measured game_md5 (from signed env) matches the submitted $versionHash,
     *  4) On desktop, if $partner['ruleset_hashes'] is configured, guard-measured osu_r_sha matches one of them.
     *
     * @return array{allowed: bool, guard: string, notice: ?string}
     */
    public static function guardedPartnerCheck(User $user, array $partner, string $versionHash): array
    {
        $slug = strtolower(trim((string) ($partner['slug'] ?? '')));
        $cleanVersion = strtolower(trim($versionHash));
        if ($slug === '' || $cleanVersion === '') {
            return ['allowed' => false, 'guard' => 'unknown', 'notice' => null];
        }

        $rulesetHashes = TomYumClientUnlock::normalizeSha256Hashes($partner['ruleset_hashes'] ?? []);
        $cacheKey = 'tomyum_partner_guard:'.$user->getKey().':'.$slug.':'.$cleanVersion.':'.md5(implode(',', $rulesetHashes));
        $shared = isset($partner['shared_api_version']);
        // Shared builds require a fresh verification for each play. Reuse it only within this request.
        if (($shared ? request()->attributes->get($cacheKey) : \Cache::get($cacheKey)) === 'verified') {
            return ['allowed' => true, 'guard' => 'verified', 'notice' => null];
        }

        try {
            $response = (new TomYumAdmin())->withTimeout(5)->get('/lazer/guard-check/'.$user->getKey());
        } catch (\Throwable $e) {
            log_error($e);

            return ['allowed' => false, 'guard' => 'unknown', 'notice' => null];
        }

        if (!$response->successful()) {
            return ['allowed' => false, 'guard' => 'unknown', 'notice' => null];
        }

        $guard = (string) ($response->json('guard') ?? 'unknown');
        if ($guard === 'flagged') {
            return [
                'allowed' => false,
                'guard' => 'flagged',
                'notice' => presence($response->json('notice')) ?? self::CHECK_FAILED_NOTICE,
            ];
        }

        if ($guard !== 'verified') {
            return ['allowed' => false, 'guard' => $guard, 'notice' => null];
        }

        if ($shared) {
            $measured = TomYumMorasoomaBuilds::measuredBuild($response->json(), forApprovedPlay: true);
            if ($measured === null || $measured['api_version'] !== $partner['shared_api_version']
                || $rulesetHashes !== [$measured['ruleset_hash']]) {
                return ['allowed' => false, 'guard' => 'unverified', 'notice' => null];
            }
        }

        $sessionPartner = strtolower(trim((string) ($response->json('partner') ?? '')));
        if ($sessionPartner !== $slug) {
            \Log::warning('tomyum partner guard slug mismatch', [
                'user_id' => $user->getKey(),
                'expected' => $slug,
                'actual' => $sessionPartner,
            ]);

            return ['allowed' => false, 'guard' => 'unverified', 'notice' => null];
        }

        $env = TomYumClientUnlock::parseGuardEnv(is_string($response->json('env')) ? $response->json('env') : null);
        $measuredGameMd5 = strtolower($env['game_md5'] ?? '');
        if ($measuredGameMd5 === '' || $measuredGameMd5 !== $cleanVersion) {
            \Log::warning('tomyum partner guard game_md5 mismatch', [
                'user_id' => $user->getKey(),
                'partner' => $slug,
                'submitted' => $cleanVersion,
                'measured' => $measuredGameMd5,
            ]);

            return ['allowed' => false, 'guard' => 'unverified', 'notice' => null];
        }

        $platform = strtolower((string) ($response->json('platform') ?? ''));
        $isPackedMobile = in_array($platform, ['android', 'ios'], true);
        $measuredRulesetSha = strtolower($env['osu_r_sha'] ?? '');
        $isTrustedDevCandidate = ($partner['matched_via'] ?? '') === 'trusted_dev';

        if (!$isPackedMobile) {
            if ($isTrustedDevCandidate) {
                if (preg_match('/\A[0-9a-f]{64}\z/', $measuredRulesetSha) !== 1) {
                    \Log::warning('tomyum partner guard trusted_dev missing ruleset_hash', [
                        'user_id' => $user->getKey(),
                        'partner' => $slug,
                    ]);

                    return ['allowed' => false, 'guard' => 'unverified', 'notice' => null];
                }
            } elseif ($rulesetHashes !== []) {
                if ($measuredRulesetSha === '' || !in_array($measuredRulesetSha, $rulesetHashes, true)) {
                    \Log::warning('tomyum partner guard ruleset_hash mismatch', [
                        'user_id' => $user->getKey(),
                        'partner' => $slug,
                        'measured' => $measuredRulesetSha,
                    ]);

                    return ['allowed' => false, 'guard' => 'unverified', 'notice' => null];
                }
            }
        }

        // Record & enforce unified Somtum HWID / client_hashes reported in RAM by Partner Guard (p_path/p_adp/p_uid/p_mid).
        $partnerHashes = TomYumClientUnlock::partnerClientHashesFromEnv($env);
        if ($partnerHashes !== null) {
            $machineRefusal = static::refusal($user, $partnerHashes);
            if ($machineRefusal !== null) {
                return [
                    'allowed' => false,
                    'guard' => 'flagged',
                    'notice' => $machineRefusal,
                ];
            }
        }

        if ($isTrustedDevCandidate) {
            TomYumClientUnlock::recordAutoWhitelistedDevBuild(
                $slug,
                (int) $user->getKey(),
                $measuredGameMd5,
                $isPackedMobile ? '' : $measuredRulesetSha,
                $env['client'] ?? null,
            );
        }

        if ($shared) {
            request()->attributes->set($cacheKey, 'verified');
        } else {
            \Cache::put($cacheKey, 'verified', static::GUARD_CACHE_SECONDS);
        }

        return ['allowed' => true, 'guard' => 'verified', 'notice' => null];
    }

    /** Convenience check used by TomYumLazerFiles after assertMayPlay has already populated the 30s cache. */
    public static function isGuardedPartnerVerified(User $user, array $partner, string $versionHash): bool
    {
        if (empty($partner['bypass_unlock_when_guarded']) && ($partner['matched_via'] ?? '') !== 'trusted_dev') {
            return false;
        }

        return static::guardedPartnerCheck($user, $partner, $versionHash)['allowed'];
    }

    /**
     * A play from a phone with an app on that can tap the screen for the player (TumThai's GESTURES_HEADER) isn't
     * submitted: at the play's start (no score token, so it's played unranked) and again when it ends (one turned on
     * mid-play). Logged for anti-cheat. Some people need accessibility apps, so the game itself isn't blocked.
     */
    public static function refuseGestureApps(Request $request, User $user, string $where): void
    {
        $raw = $request->header(static::GESTURES_HEADER);
        if (!is_string($raw) || trim($raw) === '') {
            return;
        }

        $apps = mb_substr(trim($raw), 0, 400);
        \Log::info('tomyum lazer gesture apps', ['where' => $where, 'user_id' => $user->getKey(), 'apps' => $apps]);
        static::refuse("An accessibility app is turned on ({$apps}). Turn it off in Android's Settings > Accessibility to submit scores.");
    }

    /** Ends the request with 403 and {"error": $message}, which TumThai shows as why the play won't be submitted. */
    private static function refuse(string $message): never
    {
        abort(response()->json(['error' => $message], 403));
    }
}
