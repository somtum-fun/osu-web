<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Shared approval is opt-in for specific trusted accounts. Only live server measurements can create it. */
final class TomYumMorasoomaBuilds
{
    public static function approvers(array $client): array
    {
        if (($client['slug'] ?? '') !== 'morasooma' || empty($client['enabled']) || empty($client['bypass_unlock_when_guarded'])) {
            return [];
        }

        return array_values(array_intersect(
            array_map('intval', $client['trusted_dev_user_ids'] ?? []),
            array_map('intval', $client['shared_dev_user_ids'] ?? []),
        ));
    }

    /** Poll the two live sessions directly. The partner history endpoint also contains cached, ended sessions. */
    public static function sync(?int $onlyUser = null): void
    {
        foreach (TomYumClientUnlock::approvedClients() as $client) {
            foreach (self::approvers($client) as $id) {
                if ($id <= 0 || ($onlyUser !== null && $id !== $onlyUser)) {
                    continue;
                }
                try {
                    self::checkSession($client, $id);
                } catch (\Throwable $e) {
                    Log::warning('Partner approval check unavailable', ['user_id' => $id, 'error' => $e::class]);
                }
            }
        }
    }

    private static function checkSession(array $client, int $id): void
    {
        $admin = (new TomYumAdmin())->withTimeout(3);
        $response = $admin->get("/lazer/guard-check/{$id}");
        $build = $response->successful() ? self::measuredBuild($response->json()) : null;
        if ($build === null || !self::isNew($client, $build['version_hash'])) {
            return;
        }

        $user = User::find($id);
        if ($user === null || $user->isRestricted() || $user->isBot()
            || TomYumClientUnlock::forUser($id)?->status === TomYumClientUnlock::STATUS_LIVEPLAY) {
            return;
        }

        $machine = TomYumClientUnlock::partnerClientHashesFromEnv(TomYumClientUnlock::parseGuardEnv($response->json('env')));
        if ($machine === null) {
            return;
        }
        $check = $admin->post('/lazer/client-check', ['user_id' => $id, 'client_hashes' => $machine]);
        if (!$check->successful() || self::measuredBuild($check->json()) !== $build
            || TomYumClientUnlock::partnerClientHashesFromEnv(TomYumClientUnlock::parseGuardEnv($check->json('env'))) !== $machine) {
            return;
        }

        // Lock only while merging the pair. Recheck permissions and preserve private builds and staff removals.
        DB::transaction(function () use ($build, $id) {
            DB::table('tomyum_site_settings')->where('name', TomYumClientUnlock::SETTINGS_KEY)->lockForUpdate()->first();
            $clients = TomYumClientUnlock::approvedClients();
            foreach ($clients as &$client) {
                if (!in_array($id, self::approvers($client), true) || !self::isNew($client, $build['version_hash'])) {
                    continue;
                }
                $client['dev_builds'][] = $build + [
                    'allowed_user_ids' => [],
                    'shared_by' => $id,
                    'added_at' => now()->toIso8601String(),
                ];
                TomYumClientUnlock::saveApprovedClients($clients);
                Log::info('Shared partner build approved', ['user_id' => $id, 'label' => $build['label']]);

                return;
            }
        });
    }

    private static function isNew(array $client, string $hash): bool
    {
        return !in_array($hash, TomYumClientUnlock::normalizeVersionHashes($client['version_hashes'] ?? []), true)
            && !in_array($hash, array_column($client['dev_builds'] ?? [], 'version_hash'), true)
            && !in_array($hash, $client['removed_shared_hashes'] ?? [], true);
    }

    public static function measuredBuild(array $session, bool $forApprovedPlay = false): ?array
    {
        // Keep enrollment strict. The server can verify a play while retaining a raw overlay report.
        // The suffix is a reported directory, not proof of identity. Never use it as a trust source.
        $guard = $session['guard_findings'] ?? null;
        $native = $session['pkms_findings'] ?? null;
        $overlayOnly = $forApprovedPlay && $guard === 8
            && ($session['platform'] ?? '') === 'windows'
            && ($session['details'] ?? '') === '8/dll:DiscordHook64.dll 0a27f2c8885fd3';
        if (($session['partner'] ?? '') !== 'morasooma' || ($session['guard'] ?? '') !== 'verified'
            || ($session['allowed'] ?? false) !== true || ($session['lapsed'] ?? true) || ($session['ended'] ?? true)
            || ($guard !== 0 && !$overlayOnly) || !in_array($native, [0, 8], true)
            || ($session['findings'] ?? null) !== ($guard | $native)
            || !is_string($session['env'] ?? null)) {
            return null;
        }
        $env = TomYumClientUnlock::parseGuardEnv($session['env']);
        $hash = strtolower($env['game_md5'] ?? '');
        $ruleset = strtolower($env['osu_r_sha'] ?? '');
        $label = $env['client'] ?? '';
        if ($hash === str_repeat('0', 32) || $ruleset === str_repeat('0', 64)
            || !preg_match('/\A[a-f0-9]{32}\z/', $hash) || !preg_match('/\A[a-f0-9]{64}\z/', $ruleset)
            || !preg_match('/\AMorasooma (\d{4})\.(\d{3,4})\.\d{1,6}(?:-[a-zA-Z0-9._-]{1,32})?\z/', $label, $match)) {
            return null;
        }
        $day = (int) $match[2];
        if (!checkdate(intdiv($day, 100), $day % 100, (int) $match[1])) {
            return null;
        }

        return ['version_hash' => $hash, 'ruleset_hash' => $ruleset, 'label' => $label, 'api_version' => (int) $match[1] * 10000 + $day];
    }
}
