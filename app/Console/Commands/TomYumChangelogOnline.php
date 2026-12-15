<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Console\Commands;

use App\Libraries\TomYumChangelog;
use App\Libraries\TomYumDownloads;
use App\Models\Build;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis as LaravelRedis;
use Illuminate\Support\Facades\Schema;

/**
 * TomYum: how many players are online on each client stream, for the changelog ("N users online"
 * next to a stream, and the chart builds:update-propagation-history draws from it). osu-web counts a
 * stream's players on its versions (osu_builds.users); a stream's whole count goes on its newest
 * version and the others are set to 0.
 *
 *   - TumThai (lazer) and TumThai!Next (tachyon): the players in lazer's presence feed
 *     (tomyum:lazer-presence, written by TomYum's spectator build), split by each session's
 *     X-Osu-Version-Hash (osu.Game.dll MD5 on desktop, "{version}-Android" MD5 on Android).
 *   - Somtum Patcher (stable40), Legacy, and our own stable client's Stable and Cutting Edge: the fields
 *     of the same name in tomyum:changelog-online,
 *     written by TomYum (see TomYum docs/changelog-online.md; the key expires, so a stopped server's
 *     counts don't stay). No field: 0, so the stream shows no count.
 *
 * The other streams (Web / Wiki, Server, Discord, Somtum Launcher) have no players to count.
 */
class TomYumChangelogOnline extends Command
{
    /** TomYum's counts by stream name (only the client streams). */
    public const COUNTS_KEY = 'tomyum:changelog-online';

    public const LAZER_PRESENCE_KEY = 'tomyum:lazer-presence';

    /** The streams this counts. */
    private const STREAMS = ['lazer', 'tachyon', 'stable40', 'legacy', 'stable', 'cuttingedge'];

    /** Shipped TumThai!Next desktop hashes without their own osu_builds row (2026.1026.3-next, .4-next). */
    private const EXTRA_TACHYON_HASHES = [
        '19da9055c677078ccda2532eb0084e5e',
        'c133c2a843be265c71fa524173ad86da',
    ];

    protected $signature = 'tomyum:changelog-online';

    protected $description = 'Puts the players online on each client stream on its newest changelog version.';

    public function handle(): void
    {
        $redis = LaravelRedis::connection('default');
        $counts = array_fill_keys(static::STREAMS, 0);
        foreach ($redis->hGetAll(static::COUNTS_KEY) ?: [] as $stream => $count) {
            if (in_array($stream, static::STREAMS, true) && ctype_digit((string) $count)) {
                $counts[$stream] = (int) $count;
            }
        }

        $manifest = TomYumDownloads::manifest();
        $this->syncManifestBuildHashes($manifest);
        $lazerHashes = $this->lazerHashes($manifest);
        $tachyonHashes = $this->tachyonHashes($manifest);

        // No presence feed: nobody on lazer, or the spectator server is down. Either way, 0.
        $lazerCounts = static::classifyPresenceCounts(
            $redis->hGetAll(static::LAZER_PRESENCE_KEY) ?: [],
            $lazerHashes,
            $tachyonHashes,
        );
        $counts['tachyon'] += $lazerCounts['tachyon'];
        $counts['lazer'] += $lazerCounts['lazer'];

        foreach ($counts as $stream => $count) {
            $streamId = TomYumChangelog::STREAMS[$stream][0];
            $newest = Build::where('stream_id', $streamId)->where('private', false)
                ->orderByDesc('date')->orderByDesc('build_id')->first();
            if ($newest === null) {
                continue;
            }

            Build::where('stream_id', $streamId)->where('build_id', '<>', $newest->getKey())->where('users', '<>', 0)->update(['users' => 0]);
            // osu-web only counts versions players may log in with (allow_bancho); the newest is the one.
            if ($newest->users !== $count || !$newest->allow_bancho) {
                $newest->update(['users' => $count, 'allow_bancho' => true]);
            }
            $this->line("{$stream}: {$count} on {$newest->version}");
        }
    }

    /**
     * Stamps osu.Game.dll's MD5 from manifest.json onto any matching changelog version whose hash
     * hasn't been recorded yet, so older TumThai!Next releases keep their hash after newer ones ship.
     */
    private function syncManifestBuildHashes(array $manifest): void
    {
        foreach (['lazer' => 6, 'lazer_next' => 15] as $key => $streamId) {
            $version = (string) ($manifest[$key]['version'] ?? '');
            $hash = strtolower((string) ($manifest[$key]['version_hash'] ?? ''));
            if ($version !== '' && preg_match('/^[0-9a-f]{32}$/', $hash) === 1) {
                Build::where('stream_id', $streamId)
                    ->where('version', $version)
                    ->whereNull('hash')
                    ->update(['hash' => hex2bin($hash)]);
            }

            $macHash = strtolower((string) ($manifest[$key]['version_hash_macos'] ?? ''));
            if ($version !== '' && preg_match('/^[0-9a-f]{32}$/', $macHash) === 1 && $macHash !== $hash) {
                Build::where('stream_id', $streamId)
                    ->where('version', $version)
                    ->whereNull('last_hash')
                    ->update(['last_hash' => hex2bin($macHash)]);
            }
        }
    }

    /** @return array<string, true> Lowercase MD5 hashes sent in X-Osu-Version-Hash by TumThai builds. */
    private function lazerHashes(array $manifest): array
    {
        return $this->streamHashes(
            TomYumChangelog::STREAMS['lazer'][0],
            (array) ($manifest['lazer'] ?? []),
        );
    }

    /** @return array<string, true> Lowercase MD5 hashes sent in X-Osu-Version-Hash by TumThai!Next builds. */
    private function tachyonHashes(array $manifest): array
    {
        $hashes = array_fill_keys(static::EXTRA_TACHYON_HASHES, true);
        foreach (['2026.1026.3-next', '2026.1026.4-next'] as $unloggedVersion) {
            $hashes[md5("{$unloggedVersion}-Android")] = true;
        }

        return $hashes + $this->streamHashes(
            TomYumChangelog::STREAMS['tachyon'][0],
            (array) ($manifest['lazer_next'] ?? []),
        );
    }

    /**
     * Collects all known version_hash MD5s for a TumThai stream from osu_builds, per-platform
     * tomyum_lazer_build_files, and the live manifest entry.
     *
     * @return array<string, true>
     */
    private function streamHashes(int $streamId, array $manifestEntry): array
    {
        $hashes = [];
        $builds = Build::where('stream_id', $streamId)->get(['build_id', 'version', 'hash', 'last_hash']);
        $buildIds = [];

        foreach ($builds as $build) {
            $buildIds[] = $build->getKey();
            if (is_string($build->hash) && strlen($build->hash) === 16) {
                $hashes[strtolower(bin2hex($build->hash))] = true;
            }
            if (is_string($build->last_hash) && strlen($build->last_hash) === 16) {
                $hashes[strtolower(bin2hex($build->last_hash))] = true;
            }
            if (is_string($build->version) && $build->version !== '') {
                $hashes[md5("{$build->version}-Android")] = true;
                $hashes[md5("{$build->version}-iOS")] = true;
            }
        }

        if ($buildIds !== [] && Schema::hasColumn('tomyum_lazer_build_files', 'version_hash')) {
            $platformHashes = \DB::table('tomyum_lazer_build_files')
                ->whereIn('build_id', $buildIds)
                ->whereNotNull('version_hash')
                ->pluck('version_hash');

            foreach ($platformHashes as $platformHash) {
                $platformHash = strtolower((string) $platformHash);
                if (preg_match('/^[0-9a-f]{32}$/', $platformHash) === 1) {
                    $hashes[$platformHash] = true;
                }
            }
        }

        foreach (static::manifestEntryVersionHashes($manifestEntry) as $manifestHash) {
            $hashes[$manifestHash] = true;
        }

        return $hashes;
    }

    /**
     * Extracts all valid MD5 version hashes (version_hash, version_hash_macos, version_hashes.*,
     * and Android stand-in) from a manifest entry.
     *
     * @return list<string>
     */
    public static function manifestEntryVersionHashes(array $entry): array
    {
        $hashes = [];
        foreach ([$entry['version_hash'] ?? null, $entry['version_hash_macos'] ?? null] as $single) {
            $single = strtolower((string) $single);
            if (preg_match('/^[0-9a-f]{32}$/', $single) === 1) {
                $hashes[] = $single;
            }
        }
        foreach ((array) ($entry['version_hashes'] ?? []) as $platformHash) {
            $platformHash = strtolower((string) $platformHash);
            if (preg_match('/^[0-9a-f]{32}$/', $platformHash) === 1) {
                $hashes[] = $platformHash;
            }
        }
        $version = (string) ($entry['version'] ?? '');
        if ($version !== '') {
            $hashes[] = md5("{$version}-Android");
            $hashes[] = md5("{$version}-iOS");
        }

        return array_values(array_unique($hashes));
    }

    /**
     * Counts presence entries belonging to TumThai!Next (tachyon) vs TumThai (lazer), ignoring unknown builds.
     *
     * @param iterable<mixed> $payloads
     * @param array<string, true> $lazerHashes
     * @param array<string, true> $tachyonHashes
     * @return array{lazer: int, tachyon: int}
     */
    public static function classifyPresenceCounts(iterable $payloads, array $lazerHashes, array $tachyonHashes): array
    {
        $counts = ['lazer' => 0, 'tachyon' => 0];
        foreach ($payloads as $payload) {
            $data = is_string($payload) ? json_decode($payload, true) : null;
            $versionHash = is_array($data) ? strtolower((string) ($data['version_hash'] ?? '')) : '';
            if ($versionHash === '') {
                continue;
            }
            if (isset($tachyonHashes[$versionHash])) {
                ++$counts['tachyon'];
            } elseif (isset($lazerHashes[$versionHash])) {
                ++$counts['lazer'];
            }
        }

        return $counts;
    }
}
