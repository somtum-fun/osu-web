<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * TomYum: what the client checks reported, kept as history for staff (the game server's /_admin/flag-history, 90 days).
 * Only history: nothing is acted on from it, it isn't counted against anyone.
 */
class TomYumFlagHistory
{
    public const CLIENTS = ['stable' => 'stable', 'somtum-client' => 'stable client', 'legacy' => 'legacy', 'lazer' => 'lazer'];

    public const SOURCES = ['pkms' => 'pkms (stable)', 'pkms-lazer' => 'pkms (lazer)', 'guard' => 'lazer guard'];

    /**
     * One page of entries, newest first.
     *
     * @param array{user?: ?int, bits?: ?string, client?: ?string, source?: ?string, since?: ?string, until?: ?string, before?: ?int} $filters
     * @return array{available: bool, entries: list<array>, next: ?int, error: ?string}
     */
    public static function fetch(?User $actor, array $filters, int $limit = 100, ?int $userId = null): array
    {
        $query = array_filter([
            'user' => $userId === null ? ($filters['user'] ?? null) : null,
            'bits' => $filters['bits'] ?? null,
            'client' => isset(static::CLIENTS[$filters['client'] ?? '']) ? $filters['client'] : null,
            'source' => isset(static::SOURCES[$filters['source'] ?? '']) ? $filters['source'] : null,
            'since' => $filters['since'] ?? null,
            'until' => $filters['until'] ?? null,
            'before' => $filters['before'] ?? null,
            'limit' => min(max($limit, 1), 500),
        ], fn ($v) => $v !== null && $v !== '');
        $path = $userId === null ? '/flag-history' : "/users/{$userId}/flag-history";

        try {
            $response = (new TomYumAdmin($actor))->get($path, $query);
        } catch (\Throwable $e) {
            return ['available' => false, 'entries' => [], 'next' => null, 'error' => "Couldn't reach the game server."];
        }
        if ($response->notFound()) {
            return ['available' => false, 'entries' => [], 'next' => null, 'error' => null];
        }
        if (!$response->successful()) {
            return ['available' => true, 'entries' => [], 'next' => null, 'error' => "The game server answered HTTP {$response->status()}."];
        }

        $entries = array_values(array_filter((array) ($response->json('entries') ?? []), 'is_array'));
        $names = DB::table('phpbb_users')->whereIn('user_id', array_unique(array_map(fn ($e) => (int) ($e['userId'] ?? 0), $entries)))->pluck('username', 'user_id');
        foreach ($entries as &$entry) {
            $entry['username'] = $names[(int) ($entry['userId'] ?? 0)] ?? null;
            $entry['clean'] = (int) ($entry['findings'] ?? 0) === 0;
        }

        static::markLive($actor, $entries);

        return ['available' => true, 'entries' => $entries, 'next' => is_numeric($response->json('next')) ? (int) $response->json('next') : null, 'error' => null];
    }

    /**
     * Sets 'live' on each entry without an end. The plugin only writes endedAt on a clean close, so a session that
     * lapsed, was replaced by a new sign-in, or was open across a TomYum restart stays without one. It counts as
     * live only when TomYum still has a live session of that kind for the player, and then only the player's newest
     * open entry of that source. Players past the lookup cap get null (unknown).
     */
    private static function markLive(?User $actor, array &$entries, int $maxPlayers = 25): void
    {
        $admin = new TomYumAdmin($actor);
        $liveKinds = [];
        $claimed = [];
        foreach ($entries as &$entry) {
            if (($entry['endedAt'] ?? null) !== null) {
                continue;
            }
            $userId = (int) ($entry['userId'] ?? 0);
            $source = (string) ($entry['source'] ?? '');
            if (!array_key_exists($userId, $liveKinds)) {
                $liveKinds[$userId] = count($liveKinds) < $maxPlayers ? static::liveKinds($admin, $userId) : null;
            }
            $kinds = $liveKinds[$userId];
            if ($kinds === null) {
                $entry['live'] = null;
                continue;
            }
            $kind = $source === 'pkms' ? 'stable' : 'lazer';
            // Entries come newest first: only the first open one per player and source can still be the live session.
            $key = "{$userId}|{$source}";
            $entry['live'] = $kinds[$kind] && !isset($claimed[$key]);
            $claimed[$key] = true;
        }
    }

    /** @return ?array{stable: bool, lazer: bool} null when TomYum couldn't be asked */
    private static function liveKinds(TomYumAdmin $admin, int $userId): ?array
    {
        try {
            $stable = $admin->get("/users/{$userId}/client");
            $lazer = $admin->get("/users/{$userId}/lazer-client");
        } catch (\Throwable $e) {
            return null;
        }
        if (!$stable->successful() || !$lazer->successful()) {
            return null;
        }
        $lazerSession = $lazer->json();

        return [
            'stable' => (bool) ($stable->json('live') ?? false),
            'lazer' => is_array($lazerSession) && !($lazerSession['lapsed'] ?? false) && !($lazerSession['ended'] ?? false),
        ];
    }
}
