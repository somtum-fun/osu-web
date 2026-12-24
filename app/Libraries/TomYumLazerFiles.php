<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * TomYum: TumThai's game files. With a score token request TumThai sends files_hash, one digest over its game files
 * (osu.Game/Online/TumThaiGameFiles.cs), worked out again for each play; each release records one per platform
 * (tomyum_lazer_build_files, from the manifest's files_hashes). A digest no release has means changed files.
 *
 * Android packs its files and sends none: its plays are known by the Android stand-in version_hash and let through.
 * Logged always; refused only with osu.scores.tomyum_require_files (TOMYUM_LAZER_REQUIRE_FILES).
 * The digest is reported by the client: it catches edited files, not a client made to lie.
 */
class TomYumLazerFiles
{
    public const PLATFORMS = ['windows_x64', 'linux_x64', 'linux_arm64', 'macos_arm64', 'macos_x64', 'ios_arm64'];

    private const CACHE_KEY = 'tomyum_lazer_build_files:v1';

    private const PACKED_IOS_CACHE_KEY = 'tomyum_lazer_build_files:ios_packed:v1';

    private const CACHE_SECONDS = 300;

    /** @return array<string, string> platform => digest, from a manifest entry's files_hashes. */
    public static function fromManifest(array $entry): array
    {
        $files = [];
        foreach ((array) ($entry['files_hashes'] ?? []) as $platform => $hash) {
            $hash = strtolower((string) $hash);
            if (in_array($platform, static::PLATFORMS, true) && preg_match('/\A[0-9a-f]{64}\z/', $hash) === 1) {
                $files[$platform] = $hash;
            }
        }

        return $files;
    }

    /** @return array<string, string> platform => osu.Game.dll MD5, from a manifest entry's version_hashes. */
    public static function versionHashesFromManifest(array $entry): array
    {
        $hashes = [];
        foreach ((array) ($entry['version_hashes'] ?? []) as $platform => $hash) {
            $hash = strtolower((string) $hash);
            if (in_array($platform, static::PLATFORMS, true) && preg_match('/\A[0-9a-f]{32}\z/', $hash) === 1) {
                $hashes[$platform] = $hash;
            }
        }

        return $hashes;
    }

    /**
     * @param array<string, string> $files         platform => files_hash (sha256)
     * @param array<string, string> $versionHashes platform => version_hash (md5)
     */
    public static function record(int $buildId, array $files, array $versionHashes = []): void
    {
        $hasVersionHash = $versionHashes !== [] && Schema::hasColumn('tomyum_lazer_build_files', 'version_hash');

        foreach ($files as $platform => $hash) {
            $row = ['build_id' => $buildId, 'platform' => $platform, 'files_hash' => $hash];
            $update = ['files_hash'];
            if ($hasVersionHash && isset($versionHashes[$platform])) {
                $row['version_hash'] = $versionHashes[$platform];
                $update[] = 'version_hash';
            }
            \DB::table('tomyum_lazer_build_files')->upsert(
                [$row],
                ['build_id', 'platform'],
                $update,
            );
        }

        if ($hasVersionHash) {
            foreach ($versionHashes as $platform => $versionHash) {
                if (!isset($files[$platform])) {
                    \DB::table('tomyum_lazer_build_files')->upsert(
                        [['build_id' => $buildId, 'platform' => $platform, 'files_hash' => null, 'version_hash' => $versionHash]],
                        ['build_id', 'platform'],
                        ['version_hash'],
                    );
                }
            }
        }

        \Cache::forget(static::CACHE_KEY);
        \Cache::forget(static::PACKED_IOS_CACHE_KEY);
    }

    public static function required(): bool
    {
        return (bool) ($GLOBALS['cfg']['osu']['scores']['tomyum_require_files'] ?? false);
    }

    /**
     * What a play's files say: 'ok' (a release's), 'android' / 'ios' (none to check), 'missing' (nothing sent) or 'changed'.
     */
    public static function status(?string $versionHash, ?string $filesHash): string
    {
        $cleanVersionHash = strtolower(trim((string) $versionHash));
        $build = TomYumLazerBuilds::lookup($versionHash);
        if ($build['version'] !== null) {
            if ($cleanVersionHash === md5("{$build['version']}-Android")) {
                return 'android';
            }
            if ($cleanVersionHash === md5("{$build['version']}-iOS")) {
                return 'ios';
            }
        }

        $filesHash = strtolower(trim((string) $filesHash));
        if ($filesHash === '') {
            if ($cleanVersionHash !== '' && isset(static::iosPackedVersionHashes()[$cleanVersionHash])) {
                return 'ios';
            }

            return 'missing';
        }

        return isset(static::known()[$filesHash]) ? 'ok' : 'changed';
    }

    /**
     * At a score token request (solo, playlist, multiplayer): logs what the play's files say, and with the setting on
     * refuses one whose files aren't a release's. TumThai shows the message under "Score will not be submitted".
     */
    public static function assertUnchanged(Request $request, User $user, string $where): void
    {
        $sent = $request->input('files_hash');
        $versionHash = $request->input('version_hash');
        $status = static::status(is_string($versionHash) ? $versionHash : null, is_string($sent) ? $sent : null);
        $custom = $request->input('custom_rulesets');

        $context = [
            'where' => $where,
            'user_id' => $user->getKey(),
            'status' => $status,
            'files_hash' => is_string($sent) ? substr($sent, 0, 64) : null,
            'version_hash' => is_string($versionHash) ? substr($versionHash, 0, 64) : null,
            'build' => static::buildFor(is_string($sent) ? $sent : null),
            'custom_rulesets' => is_string($custom) ? substr($custom, 0, 2000) : null,
            'enforced' => static::required(),
        ];

        // Any custom ruleset DLL loaded in TumThai's process runs inside the main AppDomain even during official
        // osu!/taiko/catch/mania plays, so every loaded entry must match a staff-pinned SHA-256.
        if (is_string($custom) && trim($custom) !== '') {
            $unpinned = static::firstUnpinnedCustomRuleset($custom);
            if ($unpinned !== null) {
                \Log::warning('tomyum lazer unpinned custom ruleset', $context + ['unpinned_ruleset' => $unpinned]);

                if (static::required()) {
                    abort(response()->json([
                        'error' => "An unverified custom ruleset ({$unpinned}) is loaded in your rulesets folder. Remove it or update in Settings > Custom rulesets to submit scores.",
                    ], 403));
                }
            }
        }

        if (in_array($status, ['ok', 'android', 'ios'], true)) {
            \Log::info('tomyum lazer files', $context);

            return;
        }

        // Approved Partner Client on official modes 0..3: allowed when unlocked (Phase 1) or running verified Partner Guard (Phase 2).
        if (
            TomYumLazerClient::hashesFrom($request) === null
            && !TomYumCustomRulesets::isCustomId($request->input('ruleset_id'))
        ) {
            $cleanVersionHash = is_string($versionHash) ? strtolower(trim($versionHash)) : '';
            $partner = TomYumClientUnlock::matchPartnerClient($cleanVersionHash !== '' ? $cleanVersionHash : null, $user);
            if (
                $partner !== null
                && (TomYumClientUnlock::isUnlocked($user, TomYumClientUnlock::SCOPE_LAZER) || TomYumLazerClient::isGuardedPartnerVerified($user, $partner, $cleanVersionHash))
            ) {
                \Log::info('tomyum lazer files', $context + ['status' => 'partner', 'partner_client' => $partner['slug']]);

                return;
            }
        }

        \Log::warning('tomyum lazer files', $context);

        if (static::required()) {
            abort(response()->json(['error' => 'Your game files don\'t match a TumThai release. Reinstall TumThai from '.url('/home/download').' (or the launcher) to submit scores.'], 403));
        }
    }

    /**
     * Returns the assembly name of the first entry in TumThai's `custom_rulesets` ("Assembly:sha256,...") whose SHA-256
     * is not among staff-enabled custom rulesets, or null when every loaded custom ruleset is pinned.
     */
    public static function firstUnpinnedCustomRuleset(string $customRulesets): ?string
    {
        $pinned = [];
        foreach (TomYumCustomRulesets::enabled() as $ruleset) {
            if (is_string($ruleset->sha256) && $ruleset->sha256 !== '') {
                $pinned[strtolower($ruleset->sha256)] = true;
            }
        }

        foreach (explode(',', $customRulesets) as $entry) {
            $trimmed = trim($entry);
            if ($trimmed === '') {
                continue;
            }
            $parts = explode(':', $trimmed, 2);
            $name = substr(preg_replace('/[^A-Za-z0-9._-]/', '', $parts[0] ?? '') ?: 'unknown', 0, 80);
            $sha = strtolower(trim($parts[1] ?? ''));
            if ($sha === '' || !isset($pinned[$sha])) {
                return $name;
            }
        }

        return null;
    }

    /** At sign-in: what TumThai's files were when it started (X-TumThai-Files), logged only. */
    public static function logSignIn(Request $request, User $user): void
    {
        $sent = $request->header('X-TumThai-Files');
        $sent = is_string($sent) ? strtolower(trim($sent)) : '';
        $status = $sent === '' ? 'missing' : (isset(static::known()[$sent]) ? 'ok' : 'changed');

        \Log::info('tomyum lazer files at sign-in', [
            'user_id' => $user->getKey(),
            'status' => $status,
            'files_hash' => $sent === '' ? null : substr($sent, 0, 64),
            'build' => static::buildFor($sent),
        ]);
    }

    /** The release a digest belongs to ("stream version platform"), for the log. */
    private static function buildFor(?string $hash): ?string
    {
        return static::known()[strtolower(trim((string) $hash))] ?? null;
    }

    /** @return array<string, string> digest => "build_id platform", for every recorded release. */
    private static function known(): array
    {
        return \Cache::remember(static::CACHE_KEY, static::CACHE_SECONDS, fn () => \DB::table('tomyum_lazer_build_files')
            ->whereNotNull('files_hash')
            ->where('files_hash', '<>', '')
            ->get(['build_id', 'platform', 'files_hash'])
            ->mapWithKeys(fn ($row) => [strtolower($row->files_hash) => "{$row->build_id} {$row->platform}"])
            ->all());
    }

    /** @return array<string, int> version_hash => build_id for packed ios_arm64 builds without a files_hash. */
    private static function iosPackedVersionHashes(): array
    {
        return \Cache::remember(static::PACKED_IOS_CACHE_KEY, static::CACHE_SECONDS, function () {
            if (!Schema::hasColumn('tomyum_lazer_build_files', 'version_hash')) {
                return [];
            }

            return \DB::table('tomyum_lazer_build_files')
                ->where('platform', 'ios_arm64')
                ->whereNotNull('version_hash')
                ->where('version_hash', '<>', '')
                ->where(fn ($q) => $q->whereNull('files_hash')->orWhere('files_hash', ''))
                ->pluck('build_id', 'version_hash')
                ->mapWithKeys(fn ($buildId, $vh) => [strtolower((string) $vh) => (int) $buildId])
                ->all();
        });
    }
}
