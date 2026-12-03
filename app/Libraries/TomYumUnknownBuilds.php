<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use Illuminate\Support\Facades\Redis as LaravelRedis;

/**
 * TomYum: builds the servers didn't recognise, for staff. One entry per kind + identifier with how often it was seen,
 * first / last time, the last player and client. TomYum's handshake plugin writes most of them (anti-cheat module and
 * native hashes, anti-cheat build ids) into its plugin state store; the score-token path here adds TumThai releases
 * whose version_hash matches no build. Kept on the shared "default" Redis connection (unprefixed), each entry for
 * 180 days after it was last seen. Logging only: nothing here changes what a client may do.
 */
class TomYumUnknownBuilds
{
    /** The handshake plugin's state keys (tomyum:plugin-state:<plugin id>:unknown-build:<kind>:<id>). */
    public const KEY_PREFIX = 'tomyum:plugin-state:tomyum.handshake-flag:unknown-build:';

    /** Kinds and what they mean, for the panel. */
    public const KINDS = [
        'lazer-guard' => 'TumThai anti-cheat module hash not in the published list',
        'lazer-native' => 'TumThai native module hash not one we published (Windows)',
        'lazer-build' => 'TumThai version_hash matching no release',
        'pkms' => 'pkms build id not in the registry',
    ];

    private const GATE_PREFIX = 'tomyum:unknown-build-gate:';

    private const GATE_SECONDS = 60;

    private const KEEP_SECONDS = 180 * 86400;

    private const MAX_KEYS = 2000;

    /**
     * Every entry, newest last-seen first: [kind, id, count, first_seen, last_seen (unix seconds), last_user_id,
     * last_client]. Empty when Redis can't be reached.
     */
    public static function all(int $limit = 500): array
    {
        try {
            $redis = LaravelRedis::connection('default')->client();
            $keys = [];
            $iterator = null;
            do {
                $batch = $redis->scan($iterator, static::KEY_PREFIX.'*', 500);
                if (is_array($batch)) {
                    array_push($keys, ...$batch);
                }
            } while ($iterator > 0 && count($keys) < static::MAX_KEYS);

            $entries = [];
            foreach (array_chunk(array_values(array_unique($keys)), 200) as $chunk) {
                foreach ($redis->mget($chunk) as $raw) {
                    $entry = static::decode($raw);
                    if ($entry !== null) {
                        $entries[] = $entry;
                    }
                }
            }
        } catch (\Throwable $e) {
            return [];
        }

        usort($entries, fn ($a, $b) => $b['last_seen'] <=> $a['last_seen']);

        return array_slice($entries, 0, $limit);
    }

    /**
     * Notes one sighting from this side (TumThai's version_hash at a score token). At most one per player, kind and
     * identifier a minute; never throws (a play is never held up by the log).
     */
    public static function note(string $kind, ?string $id, int $userId, ?string $client): void
    {
        try {
            $id = static::normaliseId($id);
            $redis = LaravelRedis::connection('default')->client();
            $gate = static::GATE_PREFIX.md5($kind.':'.$id.':'.$userId);
            if (!$redis->set($gate, '1', ['nx', 'ex' => static::GATE_SECONDS])) {
                return;
            }

            $key = static::KEY_PREFIX.$kind.':'.$id;
            $now = time();
            $client = $client === null || trim($client) === '' ? null : mb_substr($client, 0, 160);
            $stored = static::decode($redis->get($key));
            $entry = static::merge($stored, [
                'kind' => $kind,
                'id' => $id,
                'count' => 1,
                'first_seen' => $now,
                'last_seen' => $now,
                'last_user_id' => $userId,
                'last_client' => $client,
            ]);
            $redis->set($key, json_encode($entry), ['ex' => static::KEEP_SECONDS]);
        } catch (\Throwable $e) {
            // logging only
        }
    }

    /** The identifier as stored (the plugin's rules): "(none)" when absent, "(invalid)" when odd, hashes lower-cased. */
    public static function normaliseId(?string $id): string
    {
        $id = trim((string) $id);
        if ($id === '') {
            return '(none)';
        }
        if (strlen($id) > 128 || preg_match('/^[!-~]+$/', $id) !== 1) {
            return '(invalid)';
        }

        return strtolower($id);
    }

    /** What's stored after adding $window to $stored (same fields; null when nothing was stored). */
    public static function merge(?array $stored, array $window): array
    {
        if ($stored === null || $stored['kind'] !== $window['kind'] || $stored['id'] !== $window['id']) {
            return $window;
        }
        $newer = $window['last_seen'] >= $stored['last_seen'];

        return [
            'kind' => $stored['kind'],
            'id' => $stored['id'],
            'count' => $stored['count'] + $window['count'],
            'first_seen' => min($stored['first_seen'], $window['first_seen']),
            'last_seen' => max($stored['last_seen'], $window['last_seen']),
            'last_user_id' => $newer && $window['last_user_id'] > 0 ? $window['last_user_id'] : $stored['last_user_id'],
            'last_client' => $newer && $window['last_client'] !== null ? $window['last_client'] : $stored['last_client'],
        ];
    }

    /** One stored value, or null when it isn't one. */
    public static function decode(mixed $raw): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $json = json_decode($raw, true);
        if (!is_array($json) || !is_string($json['kind'] ?? null) || !is_string($json['id'] ?? null)) {
            return null;
        }

        return [
            'kind' => $json['kind'],
            'id' => $json['id'],
            'count' => (int) ($json['count'] ?? 0),
            'first_seen' => (int) ($json['first_seen'] ?? 0),
            'last_seen' => (int) ($json['last_seen'] ?? 0),
            'last_user_id' => (int) ($json['last_user_id'] ?? 0),
            'last_client' => is_string($json['last_client'] ?? null) ? $json['last_client'] : null,
        ];
    }
}
