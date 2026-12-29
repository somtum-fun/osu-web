<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\Ruleset;
use App\Models\Beatmap;
use App\Models\Build;
use App\Models\ScoreToken;
use App\Models\Solo\Score as SoloScore;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * TomYum: per-score / per-replay machine, client, tablet/filter, and anti-cheat provenance
 * (osu.tomyum_score_provenance), shared with TomYum (which writes stable plays' rows).
 * Also powers the Admin Panel Replay / Score Provenance Inspector (/panel/admin/anticheat/replays),
 * including historical fallback correlation for older scores that predate provenance recording.
 */
class TomYumScoreProvenance
{
    public const TABLE = 'tomyum_score_provenance';

    private const TOKEN_CACHE_PREFIX = 'tomyum_prov_token:';
    private const TOKEN_CACHE_SECONDS = 7200;

    private const TRIVIAL_MD5 = [
        '00000000000000000000000000000000',
        'd41d8cd98f00b204e9800998ecf8427e', // md5("")
        'dcfcd07e645d245babe887e5e2daa016', // md5("0")
    ];

    public const LAZER_BITS = [
        0x01000000 => ['Foreign assembly', 'log', 'A managed assembly outside the game, known rulesets, and runtime.'],
        0x02000000 => ['Hook library', 'restrict', 'Active runtime hooking / instrumentation library (Harmony, MonoMod, Frida, LSPosed, ElleKit, Substrate).'],
        0x04000000 => ['Injection env', 'restrict', 'Runtime preload or startup-hook environment variable (LD_PRELOAD, DYLD_INSERT_LIBRARIES, DOTNET_STARTUP_HOOKS).'],
        0x08000000 => ['Mobile env (info)', 'info', 'Log-only mobile root / jailbreak / bootloader environment indicator; never restricts or flags.'],
        0x10000000 => ['Native module missing', 'warn', 'Expected Windows native anti-cheat companion was missing or blocked before streaming/attach.'],
        0x20000000 => ['Native module swapped', 'warn', 'On-disk Windows native DLL did not match a published SHA-256 and was not loaded.'],
        0x40000000 => ['Unknown module build', 'warn', 'Guard module hash is not registered in TOMYUM_LAZER_GUARD_HASHES.'],
        0x80000000 => ['Mobile inject (shadow)', 'shadow', 'Burn-in mobile Tier-2 runtime injection detection carrying kernel/OS telemetry.'],
    ];

    public const CLIENT_FAMILIES = [
        'tumthai' => 'TumThai',
        'tumthai-next' => 'TumThai!Next',
        'partner' => 'Partner Client',
        'somtum-stable' => 'Somtum Stable',
        'legacy-stable' => 'Legacy Stable',
        'stable' => 'osu!stable',
        'lazer-other' => 'Lazer (other)',
    ];

    public const RULESET_NAMES = [
        0 => 'osu!',
        1 => 'osu!taiko',
        2 => 'osu!catch',
        3 => 'osu!mania',
    ];

    private static bool $ensured = false;

    public static function ensureTable(): bool
    {
        if (static::$ensured) {
            return true;
        }

        try {
            if (Schema::hasTable(static::TABLE)) {
                static::$ensured = true;

                return true;
            }

            DB::statement(<<<'SQL'
                CREATE TABLE IF NOT EXISTS `tomyum_score_provenance` (
                  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                  `score_source` varchar(16) NOT NULL,
                  `score_id` bigint unsigned NOT NULL,
                  `score_token_id` bigint unsigned DEFAULT NULL,
                  `user_id` int unsigned NOT NULL,
                  `beatmap_id` int unsigned NOT NULL,
                  `ruleset_id` smallint unsigned NOT NULL,
                  `mods_summary` varchar(128) DEFAULT NULL,
                  `pp` double DEFAULT NULL,
                  `passed` tinyint(1) NOT NULL DEFAULT 1,
                  `client_family` varchar(48) NOT NULL,
                  `client_version` varchar(64) DEFAULT NULL,
                  `version_hash` varchar(64) DEFAULT NULL,
                  `machine_id_hash` varchar(64) DEFAULT NULL,
                  `machine_display` varchar(255) DEFAULT NULL,
                  `ip_hash` varchar(32) DEFAULT NULL,
                  `tablet_summary` varchar(255) DEFAULT NULL,
                  `input_details_json` text DEFAULT NULL,
                  `ac_verdict` varchar(32) NOT NULL,
                  `ac_findings` bigint unsigned NOT NULL DEFAULT 0,
                  `ac_guard_build` varchar(96) DEFAULT NULL,
                  `ac_snapshot_json` text DEFAULT NULL,
                  `flagged_at_time` tinyint(1) NOT NULL DEFAULT 0,
                  `created_at` datetime NOT NULL,
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `tomyum_score_prov_source_score_unique` (`score_source`, `score_id`),
                  KEY `tomyum_score_prov_score_id_idx` (`score_id`),
                  KEY `tomyum_score_prov_token_id_idx` (`score_token_id`),
                  KEY `tomyum_score_prov_user_created_idx` (`user_id`, `created_at`),
                  KEY `tomyum_score_prov_beatmap_idx` (`beatmap_id`),
                  KEY `tomyum_score_prov_machine_idx` (`machine_id_hash`, `created_at`),
                  KEY `tomyum_score_prov_ip_idx` (`ip_hash`),
                  KEY `tomyum_score_prov_flagged_idx` (`flagged_at_time`, `created_at`),
                  KEY `tomyum_score_prov_created_idx` (`created_at`)
                ) CHARACTER SET=utf8mb4
                SQL);
            static::$ensured = true;

            return true;
        } catch (\Throwable $e) {
            Log::warning('tomyum_score_provenance ensureTable failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Caches request metadata from score-token creation (version_hash, files_hash, X-TumThai-Client)
     * so finalize/submit can correlate Partner Clients and build hashes even when only sent on token start.
     */
    public static function rememberTokenContext(ScoreToken $token, Request $request): void
    {
        try {
            $tokenId = (int) $token->getKey();
            if ($tokenId <= 0) {
                return;
            }
            $vHash = $request->input('version_hash');
            $fHash = $request->input('files_hash');
            Cache::put(static::TOKEN_CACHE_PREFIX.$tokenId, [
                'user_id' => (int) $token->user_id,
                'shared_api_version' => $request->attributes->get('tomyum_shared_api_version'),
                'version_hash' => is_string($vHash) && $vHash !== '' ? substr(strtolower(trim($vHash)), 0, 64) : null,
                'files_hash' => is_string($fHash) && $fHash !== '' ? substr(trim($fHash), 0, 128) : null,
                'client_hashes' => TomYumLazerClient::hashesFrom($request),
                'user_agent' => substr((string) $request->userAgent(), 0, 180),
            ], static::TOKEN_CACHE_SECONDS);
        } catch (\Throwable) {
            // Never interfere with score token creation.
        }
    }

    /** A score PUT carries a token ID instead of the version hash sent at play start. */
    public static function sharedBuildForToken(int $tokenId, int $userId, int $apiVersion): ?string
    {
        $ctx = Cache::get(static::TOKEN_CACHE_PREFIX.$tokenId);
        if (($ctx['user_id'] ?? null) !== $userId || ($ctx['shared_api_version'] ?? null) !== $apiVersion) {
            return null;
        }

        return $ctx['version_hash'] ?? null;
    }

    /**
     * Best-effort provenance recorder called after a solo or room lazer score is created.
     * Never throws or aborts score submission.
     */
    public static function recordLazer(SoloScore $score, ?ScoreToken $token, Request $request): void
    {
        try {
            if (!static::ensureTable()) {
                return;
            }

            $scoreId = (int) $score->getKey();
            $userId = (int) $score->user_id;
            if ($scoreId <= 0 || $userId <= 0) {
                return;
            }

            $tokenId = $token !== null ? (int) $token->getKey() : null;
            $tokenCtx = ($tokenId !== null && $tokenId > 0) ? (array) (Cache::get(static::TOKEN_CACHE_PREFIX.$tokenId) ?? []) : [];

            $clientHashes = TomYumLazerClient::hashesFrom($request) ?? ($tokenCtx['client_hashes'] ?? null);
            $reqVersionHash = $request->input('version_hash');
            $versionHash = is_string($reqVersionHash) && trim($reqVersionHash) !== ''
                ? strtolower(trim($reqVersionHash))
                : ($tokenCtx['version_hash'] ?? null);

            $buildId = (int) ($score->build_id ?: ($token?->build_id ?? 0));
            $build = $buildId > 0 ? Build::find($buildId) : null;
            if ($versionHash === null && $build !== null && is_string($build->hash) && strlen($build->hash) === 16) {
                $versionHash = bin2hex($build->hash);
            }

            $partner = TomYumClientUnlock::matchPartnerClient($versionHash, $userId);
            [$clientFamily, $clientVersion] = static::classifyLazerClient($build, $partner, $clientHashes !== null);

            $guardSnap = static::fetchLazerGuardSnapshot($userId, $clientHashes);
            $env = is_string($guardSnap['env'] ?? null) ? $guardSnap['env'] : null;
            if ($clientHashes === null && $env !== null) {
                $clientHashes = TomYumClientUnlock::partnerClientHashesFromEnv(TomYumClientUnlock::parseGuardEnv($env));
            }
            $sys = is_string($guardSnap['sys'] ?? null) ? $guardSnap['sys'] : null;
            $details = is_string($guardSnap['details'] ?? null) ? $guardSnap['details'] : null;
            $pkmsDetails = is_string($guardSnap['pkms_details'] ?? null) ? $guardSnap['pkms_details'] : null;
            $platform = is_string($guardSnap['platform'] ?? null) ? $guardSnap['platform'] : static::guessPlatformFromUa((string) $request->userAgent());

            $machineIdHash = static::computeMachineHashFromClientHashes($clientHashes, $sys);
            $machineDisplay = static::formatLazerMachineDisplay($platform, $clientFamily, $clientVersion, $clientHashes, $sys);
            $ipHash = static::computeIpHash($request->ip());

            $pauses = $request->input('pauses');
            $pausesCount = is_array($pauses) ? count($pauses) : 0;
            [$tabletSummary, $inputDetails] = static::parseLazerInputDetails($env, $pkmsDetails, $pausesCount);

            $guardLevel = (string) ($guardSnap['guard'] ?? 'unknown');
            $acFindings = max(0, (int) ($guardSnap['findings'] ?? 0));
            $acVerdict = match (true) {
                $guardLevel === 'flagged' => 'flagged',
                $guardLevel === 'verified' => 'verified',
                str_starts_with($clientFamily, 'partner:') && TomYumClientUnlock::isUnlocked($userId, TomYumClientUnlock::SCOPE_LAZER) => 'partner_unlocked',
                $guardLevel === 'unverified' => 'unverified',
                default => 'unknown',
            };

            $acGuardBuild = static::clip($guardSnap['native_build'] ?? $guardSnap['build_id'] ?? null, 96);
            $now = Carbon::now('UTC');
            $nearby = static::checkNearbyDetections($userId, $now, 15);
            $nonMobileEnvFindings = $acFindings & ~0x08000000;
            $flaggedAtTime = $nonMobileEnvFindings !== 0
                || in_array($acVerdict, ['flagged', 'unverified'], true)
                || $nearby !== [];

            $modsSummary = static::extractModsSummary($score, $request->input('mods'));
            $acSnapshot = [
                'verdict' => $acVerdict,
                'guard' => $guardLevel,
                'platform' => $platform,
                'module' => $guardSnap['module'] ?? null,
                'build_id' => $guardSnap['build_id'] ?? null,
                'guard_hash' => $guardSnap['guard_hash'] ?? null,
                'guard_findings' => (int) ($guardSnap['guard_findings'] ?? $acFindings),
                'pkms_findings' => (int) ($guardSnap['pkms_findings'] ?? 0),
                'details' => $details,
                'pkms_details' => $pkmsDetails,
                'env' => $env,
                'sys' => $sys,
                'partner_client' => $partner['name'] ?? null,
                'nearby_detections' => $nearby,
            ];

            DB::table(static::TABLE)->insertOrIgnore([
                'score_source' => 'lazer',
                'score_id' => $scoreId,
                'score_token_id' => ($tokenId !== null && $tokenId > 0) ? $tokenId : null,
                'user_id' => $userId,
                'beatmap_id' => (int) $score->beatmap_id,
                'ruleset_id' => (int) $score->ruleset_id,
                'mods_summary' => static::clip($modsSummary, 128),
                'pp' => $score->pp !== null ? (float) $score->pp : null,
                'passed' => (bool) $score->passed,
                'client_family' => static::clip($clientFamily, 48) ?? 'lazer-other',
                'client_version' => static::clip($clientVersion, 64),
                'version_hash' => static::clip($versionHash, 64),
                'machine_id_hash' => $machineIdHash,
                'machine_display' => static::clip($machineDisplay, 255),
                'ip_hash' => $ipHash,
                'tablet_summary' => static::clip($tabletSummary, 255),
                'input_details_json' => json_encode($inputDetails, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                'ac_verdict' => $acVerdict,
                'ac_findings' => $acFindings,
                'ac_guard_build' => $acGuardBuild,
                'ac_snapshot_json' => json_encode($acSnapshot, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                'flagged_at_time' => $flaggedAtTime ? 1 : 0,
                'created_at' => $now->toDateTimeString(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('tomyum lazer score provenance write failed', [
                'score_id' => $score->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Deterministic 32-hex SHA-256 machine hash matching TomYum's ScoreProvenance.ComputeMachineIdHash.
     */
    public static function computeMachineHashFromRaw(?string $rawMachineId): ?string
    {
        if (!is_string($rawMachineId)) {
            return null;
        }
        $clean = strtolower(trim($rawMachineId));
        if ($clean === '' || in_array($clean, static::TRIVIAL_MD5, true)) {
            return null;
        }

        return substr(hash('sha256', 'tomyum:mach:v1:'.$clean), 0, 32);
    }

    public static function computeMachineHashFromClientHashes(?string $clientHashes, ?string $sys = null): ?string
    {
        if (is_string($clientHashes) && $clientHashes !== '') {
            $trimmed = str_ends_with($clientHashes, ':') ? substr($clientHashes, 0, -1) : $clientHashes;
            $parts = explode(':', $trimmed);
            if (count($parts) >= 5) {
                foreach ([$parts[3], $parts[4], $parts[2]] as $candidate) {
                    $hash = static::computeMachineHashFromRaw($candidate);
                    if ($hash !== null) {
                        return $hash;
                    }
                }
            }
        }

        if (is_string($sys) && $sys !== '') {
            $sysKv = static::parseKvString($sys);
            if (!empty($sysKv['dev_h']) && preg_match('/\A[0-9a-f]{16,64}\z/i', $sysKv['dev_h']) === 1) {
                return substr(hash('sha256', 'tomyum:mach:v1:dev_h:'.strtolower($sysKv['dev_h'])), 0, 32);
            }
        }

        return null;
    }

    public static function computeIpHash(?string $ip): ?string
    {
        if (!is_string($ip) || trim($ip) === '') {
            return null;
        }

        return substr(hash('sha256', 'tomyum:ip:v1:'.trim($ip)), 0, 24);
    }

    /**
     * Parses `k=v;k=v` strings such as LazerSession.Env or LazerSession.Sys.
     *
     * @return array<string, string>
     */
    public static function parseKvString(?string $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $out = [];
        foreach (explode(';', $raw) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $eq = strpos($entry, '=');
            if ($eq === false || $eq < 1) {
                continue;
            }
            $k = trim(substr($entry, 0, $eq));
            $v = trim(substr($entry, $eq + 1));
            if ($k !== '' && $v !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * Extracts tablet model, active filters, tablet area, uinput devices, and pauses from lazer env + pkms-lazer details.
     *
     * @return array{0: ?string, 1: array<string, mixed>}
     */
    public static function parseLazerInputDetails(?string $env, ?string $pkmsDetails, int $pausesCount = 0): array
    {
        $kv = static::parseKvString($env);
        $otd = $kv['otd'] ?? null;
        $tabletEnabled = ($kv['tablet_enabled'] ?? '1') !== '0';
        if ($otd === null && $tabletEnabled && !empty($kv['tablet'])) {
            $otd = $kv['tablet'];
        }

        $filters = [];
        $otdPlugins = [];
        if (!empty($kv['otd_flt'])) {
            foreach (static::splitTopLevelCommas($kv['otd_flt']) as $f) {
                if ($f !== '' && !in_array($f, $filters, true)) {
                    $filters[] = $f;
                }
            }
        }
        if (!empty($kv['otd_plugins'])) {
            foreach (static::splitTopLevelCommas($kv['otd_plugins']) as $p) {
                if ($p !== '' && !in_array($p, $otdPlugins, true)) {
                    $otdPlugins[] = $p;
                }
                if ($filters === [] && $p !== '' && !in_array($p, $filters, true)) {
                    $filters[] = $p;
                }
            }
        }

        // Also parse pkms-lazer tp:... if present on Windows lazer.
        if (is_string($pkmsDetails) && str_contains($pkmsDetails, 'tp:')) {
            foreach (explode('|', $pkmsDetails) as $seg) {
                if (!str_starts_with($seg, 'tp:')) {
                    continue;
                }
                foreach (explode(';', substr($seg, 3)) as $part) {
                    $part = trim($part);
                    if ($part === '') {
                        continue;
                    }
                    if (str_contains($part, '+') || str_ends_with($part, '!')) {
                        $bits = explode('+', $part);
                        $head = $bits[0];
                        $enabled = !str_ends_with($head, '!');
                        $name = rtrim($head, '!');
                        foreach (array_slice($bits, 1) as $prop) {
                            if (str_starts_with($prop, '_Tablet~') && $otd === null) {
                                $otd = substr($prop, 8);
                            }
                        }
                        if ($enabled && $name !== '' && !in_array($name, $filters, true)) {
                            $filters[] = $name;
                        }
                    } else {
                        foreach (explode(',', $part) as $folder) {
                            $folder = trim(rtrim($folder, '!'));
                            if ($folder !== '' && !in_array($folder, $filters, true)) {
                                $filters[] = $folder;
                            }
                        }
                    }
                }
            }
        }

        $tabletArea = $kv['tablet_area'] ?? null;
        $uinput = isset($kv['uinput']) && $kv['uinput'] !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $kv['uinput']))))
            : [];

        $summaryParts = [];
        if ($otd !== null && $otd !== '') {
            $summaryParts[] = $otd.($tabletArea !== null ? " ({$tabletArea}mm)" : '');
        } elseif ($tabletArea !== null && $tabletEnabled && ($kv['tablet_enabled'] ?? null) === '1') {
            $summaryParts[] = "Tablet ({$tabletArea}mm)";
        }
        if ($filters !== []) {
            $summaryParts[] = ($summaryParts === [] ? 'OTD · ' : '').implode(', ', array_slice($filters, 0, 5))
                .(count($filters) > 5 ? ' +'.(count($filters) - 5) : '');
        }
        if ($uinput !== []) {
            $summaryParts[] = 'uinput: '.implode(', ', array_slice($uinput, 0, 2));
        }

        $summary = $summaryParts === [] ? null : implode(' · ', $summaryParts);
        $details = [
            'otd' => $otd,
            'otd_filters' => $filters,
            'otd_plugins' => $otdPlugins,
            'tablet_enabled' => isset($kv['tablet_enabled']) ? $kv['tablet_enabled'] === '1' : null,
            'tablet_area' => $tabletArea,
            'tablet_size' => $kv['tablet_size'] ?? null,
            'tablet_rotation' => $kv['tablet_rotation'] ?? null,
            'uinput' => $uinput,
            'display' => $kv['display'] ?? null,
            'window_mode' => $kv['window_mode'] ?? null,
            'audio_offset' => $kv['audio_offset'] ?? null,
            'pauses_count' => $pausesCount,
            'env' => $env,
        ];

        return [$summary, $details];
    }

    /**
     * Splits comma-separated items while respecting parenthesized parameter lists like
     * `TemporalResampler(PredictionRatio:0,ReverseEma:0.8),RadialFollowSmoothing`.
     *
     * @return list<string>
     */
    public static function splitTopLevelCommas(string $raw): array
    {
        $items = [];
        $buf = '';
        $depth = 0;
        $len = strlen($raw);
        for ($i = 0; $i < $len; $i++) {
            $ch = $raw[$i];
            if ($ch === '(' || $ch === '[') {
                $depth++;
                $buf .= $ch;
            } elseif ($ch === ')' || $ch === ']') {
                $depth = max(0, $depth - 1);
                $buf .= $ch;
            } elseif ($ch === ',' && $depth === 0) {
                $trimmed = trim($buf);
                if ($trimmed !== '') {
                    $items[] = $trimmed;
                }
                $buf = '';
            } else {
                $buf .= $ch;
            }
        }
        $trimmed = trim($buf);
        if ($trimmed !== '') {
            $items[] = $trimmed;
        }

        return $items;
    }

    /**
     * Decodes a 32-bit findings mask into structured badge entries for the admin panel.
     *
     * @return list<array{bit: int, hex: string, name: string, severity: string, about: string}>
     */
    public static function decodeFindings(int $findings, string $source = 'lazer'): array
    {
        $mask = $findings & 0xFFFFFFFF;
        if ($mask === 0) {
            return [];
        }

        $decoded = [];
        $known = 0;

        foreach (TomYumPkmsFindingPolicy::FINDINGS as [$bit, $name, $about]) {
            if ($bit === 0) {
                continue;
            }
            $known |= $bit;
            if (($mask & $bit) !== 0) {
                $inRestrict = in_array($bit, [0x1, 0x2, 0x4, 0x10, 0x20, 0x80, 0x2000, 0x4000], true);
                $decoded[] = [
                    'bit' => $bit,
                    'hex' => sprintf('0x%X', $bit),
                    'name' => $name,
                    'severity' => $inRestrict ? 'error' : 'warn',
                    'about' => $about,
                ];
            }
        }

        if ($source === 'lazer') {
            foreach (static::LAZER_BITS as $bit => [$name, $tier, $about]) {
                $known |= $bit;
                if (($mask & $bit) !== 0) {
                    $severity = match ($tier) {
                        'restrict' => 'error',
                        'info' => 'info',
                        'shadow' => 'info',
                        default => 'warn',
                    };
                    $decoded[] = [
                        'bit' => $bit,
                        'hex' => sprintf('0x%X', $bit),
                        'name' => $name,
                        'severity' => $severity,
                        'about' => $about,
                    ];
                }
            }
        }

        $unknown = $mask & ~$known & 0xFFFFFFFF;
        if ($unknown !== 0) {
            $decoded[] = [
                'bit' => $unknown,
                'hex' => sprintf('0x%X', $unknown),
                'name' => sprintf('Unknown bit(s) 0x%X', $unknown),
                'severity' => 'warn',
                'about' => 'Finding bit not yet mapped in the admin decoder.',
            ];
        }

        return $decoded;
    }

    /** @return ?array{id: int, kind: string, ruleset: ?int} */
    public static function parseScoreQuery(?string $raw): ?array
    {
        $text = trim($raw ?? '');
        $kind = 'number';
        $ruleset = null;
        if (preg_match('~^(?:https?://[^/?#]+)?(?:/api/v2)?/scores/(?:(rx|ap|mode|osu|taiko|catch|fruits|mania)/)?([0-9]+)(?:/download)?/?(?:[?#].*)?$~iD', $text, $match)) {
            $prefix = strtolower($match[1]);
            $ruleset = Ruleset::tryFromName($prefix)?->value;
            $kind = $ruleset !== null ? 'legacy' : ($prefix === '' ? 'web' : 'mode');
            $text = $match[2];
        }

        $number = ltrim(ltrim($text, '#'), '0');
        if (!ctype_digit($number) || (string) (int) $number !== $number) {
            return null;
        }
        $id = (int) $number;
        foreach ([TomYumModeScores::ID_OFFSET, TomYumCircleguardChecks::MODE_SCORE_OFFSET] as $offset) {
            if ($id >= $offset && $ruleset === null) {
                $id -= $offset;
                $kind = 'mode';
                break;
            }
        }

        return $id > 0 ? compact('id', 'kind', 'ruleset') : null;
    }

    /**
     * Website URLs identify scores.id. A legacy URL identifies a ruleset and legacy id.
     * RX and AP use TomYum ids, including for lazer plays recorded under the website id.
     * Never match an unrelated website score just because its number equals a mode id.
     */
    private static function resolveScore(?User $actor, array $parsed): array
    {
        ['id' => $id, 'kind' => $kind, 'ruleset' => $ruleset] = $parsed;
        $server = null;
        $web = null;
        if ($kind === 'legacy') {
            $web = DB::table('scores')->where('ruleset_id', $ruleset)->where('legacy_score_id', $id)->first();
        } elseif ($kind !== 'mode') {
            $web = DB::table('scores')->where('id', $id)->first();
        }

        // Bare ids can identify older stable records too. Prefer existing local records over a remote guess.
        if ($kind === 'mode' || ($kind === 'number' && $web === null && !DB::table(static::TABLE)->where('score_id', $id)->exists())) {
            try {
                $response = (new TomYumAdmin($actor))->withTimeout(4)->get("/scores/{$id}");
                $data = $response->successful() ? $response->json() : null;
            } catch (\Throwable) {
                $data = null;
            }
            if (is_array($data) && (int) ($data['id'] ?? 0) === $id && isset($data['userId'], $data['beatmapId'], $data['rulesetId'], $data['fromLazer'], $data['mode'])) {
                $server = $data;
                $isMode = in_array((int) $server['mode'], [4, 5, 6, 8], true);
                if ($kind === 'mode' && !$isMode) {
                    return ['problem' => 'That score is not a Relax or Autopilot play.'];
                }
                $webId = (int) ($server['osuWebScoreId'] ?? 0);
                if ($webId > 0) {
                    $web = DB::table('scores')->where('id', $webId)->first();
                    if ($web !== null && ((int) $web->user_id !== (int) $server['userId']
                        || (int) $web->beatmap_id !== (int) $server['beatmapId']
                        || (int) $web->ruleset_id !== (int) $server['rulesetId']
                        || (int) $web->legacy_score_id !== ($server['fromLazer'] ? 0 : $id))) {
                        return ['problem' => 'The linked website score does not match the game server record.'];
                    }
                }
            } elseif ($kind === 'mode') {
                return ['problem' => 'Could not resolve this Relax or Autopilot score. Try its website score ID.'];
            }
        }

        return compact('id', 'kind', 'ruleset', 'server', 'web');
    }

    private static function matchScore(Builder $query, array $score): void
    {
        ['id' => $id, 'kind' => $kind, 'ruleset' => $ruleset, 'server' => $server, 'web' => $web] = $score;
        if ($server !== null) {
            $lazer = $server['fromLazer'];
            $query->where('p.score_source', $lazer ? 'lazer' : 'stable')
                ->where('p.score_id', $lazer ? (int) ($server['osuWebScoreId'] ?? 0) : $id)
                ->where('p.user_id', $server['userId'])
                ->where('p.beatmap_id', $server['beatmapId'])
                ->where('p.ruleset_id', $server['rulesetId']);

            return;
        }

        // A bare number can refer to more than one source. Show all direct matches and require a choice.
        $query->where(function (Builder $matches) use ($id, $kind, $ruleset, $web) {
            if ($kind === 'number') {
                $matches->where('p.score_id', $id);
            }
            if ($web !== null) {
                $matches->orWhere(fn ($q) => $q
                    ->where('p.score_source', $web->legacy_score_id ? 'stable' : 'lazer')
                    ->where('p.score_id', $web->legacy_score_id ?: $web->id)
                    ->where('p.ruleset_id', $web->ruleset_id)
                    ->where('p.user_id', $web->user_id)
                    ->where('p.beatmap_id', $web->beatmap_id));
            } elseif ($kind === 'legacy') {
                $matches->where('p.score_source', 'stable')->where('p.score_id', $id)->where('p.ruleset_id', $ruleset);
            } elseif ($kind === 'web') {
                $matches->where('p.score_source', 'lazer')->where('p.score_id', $id);
            }
        });
    }

    /**
     * Searches recorded provenance rows (and falls back to historical score correlation when a specific score_id is queried).
     *
     * @param array{score?: ?string, source?: string, player?: ?string, machine?: ?string, family?: string, review?: string, flagged?: bool, inspect?: ?int} $filters
     * @return array{rows: list<array<string, mixed>>, inspected: ?array<string, mixed>, resolved_player: ?User, problem: ?string}
     */
    public static function searchForAdmin(?User $actor, array $filters, int $limit = 60): array
    {
        static::ensureTable();

        $scoreQueryRaw = presence(trim((string) ($filters['score'] ?? $filters['inspect_score_id'] ?? '')));
        $parsedScore = static::parseScoreQuery($scoreQueryRaw);
        if ($scoreQueryRaw !== null && $parsedScore === null) {
            return [
                'rows' => [],
                'inspected' => null,
                'resolved_player' => null,
                'problem' => "Couldn't parse score ID or URL \"{$scoreQueryRaw}\". Try a score number (e.g. 44640) or full /scores/... URL.",
            ];
        }

        $source = strtolower((string) ($filters['source'] ?? $filters['inspect_source'] ?? 'all'));
        if (!in_array($source, ['all', 'lazer', 'stable'], true)) {
            $source = 'all';
        }

        $playerRaw = presence(trim((string) ($filters['player'] ?? '')));
        $resolvedPlayer = null;
        if ($playerRaw !== null) {
            $resolvedPlayer = ctype_digit($playerRaw)
                ? User::find((int) $playerRaw)
                : User::lookupWithHistory($playerRaw, 'username');
            if ($resolvedPlayer === null) {
                return [
                    'rows' => [],
                    'inspected' => null,
                    'resolved_player' => null,
                    'problem' => "There's no player matching \"{$playerRaw}\".",
                ];
            }
        }

        $machine = presence(strtolower(trim((string) ($filters['machine'] ?? ''))));
        $family = strtolower(trim((string) ($filters['family'] ?? 'all')));
        $review = TomYumReplayReview::filter($filters);

        $query = DB::table(static::TABLE.' AS p')->orderByDesc('p.id');
        $resolvedScore = $parsedScore === null ? null : static::resolveScore($actor, $parsedScore);
        $snapshotQuery = null;
        if ($resolvedScore !== null) {
            if (isset($resolvedScore['problem'])) {
                return ['rows' => [], 'inspected' => null, 'resolved_player' => $resolvedPlayer, 'problem' => $resolvedScore['problem']];
            }
            static::matchScore($query, $resolvedScore);
            $snapshotQuery = clone $query;
        }

        if ($source !== 'all') {
            $query->where('p.score_source', $source);
        }
        if ($resolvedPlayer !== null) {
            $query->where('p.user_id', $resolvedPlayer->getKey());
        }
        if ($machine !== null) {
            $query->where('p.machine_id_hash', 'like', addcslashes($machine, '%_\\').'%');
        }
        if ($family !== '' && $family !== 'all') {
            if ($family === 'partner') {
                $query->where('p.client_family', 'like', 'partner:%');
            } else {
                $query->where('p.client_family', $family);
            }
        }
        TomYumReplayReview::withReview($query);
        TomYumReplayReview::apply($query, $review);

        $dbRows = $query->limit(min(max($limit, 1), 150))->get()->all();
        $rows = static::enrichProvenanceRows($dbRows);

        // A filtered-out snapshot must never turn into a reconstructed play.
        if ($rows === [] && $resolvedScore !== null && $review === 'all' && $machine === null
            && !$snapshotQuery->exists()) {
            $historical = static::loadHistoricalScore($actor, $resolvedScore, $source);
            if ($historical !== null
                && ($resolvedPlayer === null || $historical['user_id'] === (int) $resolvedPlayer->getKey())
                && ($family === 'all' || $family === '' || $family === $historical['client_family']
                    || ($family === 'partner' && str_starts_with($historical['client_family'], 'partner:')))) {
                $rows = [$historical];
            }
        }

        $server = $resolvedScore['server'] ?? null;
        if ($rows !== [] && $server !== null && (int) $server['mode'] >= 4) {
            $rows[0]['mode_score_id'] = (int) $server['id'];
            if (!$rows[0]['website_score_id']) {
                $rows[0]['score_url'] = route('scores.tomyum', ['score' => $server['id']]);
                $rows[0]['replay_url'] = !empty($server['hasReplay']) ? route('scores.tomyum.download', ['score' => $server['id']]) : null;
            }
        }

        $inspected = null;
        $inspectId = isset($filters['inspect']) && is_numeric($filters['inspect']) ? (int) $filters['inspect'] : null;

        if ($inspectId !== null && $inspectId > 0) {
            foreach ($rows as $r) {
                if (($r['id'] ?? null) === $inspectId) {
                    $inspected = static::buildDetailedInspection($actor, $r);
                    break;
                }
            }
            if ($inspected === null) {
                $single = (clone $query)->where('p.id', $inspectId)->first();
                if ($single !== null) {
                    $enriched = static::enrichProvenanceRows([$single]);
                    if ($enriched !== []) {
                        $inspected = static::buildDetailedInspection($actor, $enriched[0]);
                    }
                }
            }
        } elseif (count($rows) === 1 && $parsedScore !== null) {
            // Auto-open the full detail card when staff searched one specific score ID/URL!
            $inspected = static::buildDetailedInspection($actor, $rows[0]);
        }

        return [
            'rows' => $rows,
            'inspected' => $inspected,
            'resolved_player' => $resolvedPlayer,
            'problem' => ($parsedScore !== null && $rows === [])
                ? 'No score or replay #'.$parsedScore['id'].' matched these filters.'
                : null,
        ];
    }

    public static function friendlyClientFamily(string $family): string
    {
        if (str_starts_with($family, 'partner:')) {
            $slug = substr($family, 8);

            return 'Partner: '.ucfirst($slug);
        }

        return static::CLIENT_FAMILIES[$family] ?? $family;
    }

    /**
     * @param list<object> $dbRows
     * @return list<array<string, mixed>>
     */
    private static function enrichProvenanceRows(array $dbRows): array
    {
        if ($dbRows === []) {
            return [];
        }

        $userIds = array_values(array_unique(array_map(fn ($r) => (int) $r->user_id, $dbRows)));
        $beatmapIds = array_values(array_unique(array_filter(array_map(fn ($r) => (int) $r->beatmap_id, $dbRows))));
        $machineHashes = array_values(array_unique(array_filter(array_map(fn ($r) => $r->machine_id_hash, $dbRows))));

        $users = DB::table('phpbb_users')
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'username', 'user_warnings', 'user_type'])
            ->keyBy('user_id');

        $beatmaps = $beatmapIds === [] ? collect() : DB::table('osu_beatmaps AS b')
            ->leftJoin('osu_beatmapsets AS bs', 'bs.beatmapset_id', '=', 'b.beatmapset_id')
            ->whereIn('b.beatmap_id', $beatmapIds)
            ->get(['b.beatmap_id', 'b.beatmapset_id', 'b.version AS diff', 'bs.artist', 'bs.title'])
            ->keyBy('beatmap_id');

        $machineAccountCounts = [];
        if ($machineHashes !== []) {
            foreach (DB::table(static::TABLE)
                ->whereIn('machine_id_hash', $machineHashes)
                ->select('machine_id_hash', DB::raw('COUNT(DISTINCT user_id) AS cnt'))
                ->groupBy('machine_id_hash')
                ->get() as $mc) {
                $machineAccountCounts[$mc->machine_id_hash] = (int) $mc->cnt;
            }
        }

        // Resolve website score IDs + has_replay for both lazer and mirrored stable scores.
        $lazerIds = [];
        $stableIds = [];
        foreach ($dbRows as $r) {
            if ($r->score_source === 'lazer') {
                $lazerIds[] = (int) $r->score_id;
            } else {
                $stableIds[] = (int) $r->score_id;
            }
        }

        $lazerScores = $lazerIds === [] ? collect() : DB::table('scores')
            ->whereIn('id', $lazerIds)
            ->get(['id', 'has_replay', 'ranked', 'rank', 'accuracy'])
            ->keyBy('id');

        $mirroredStableScores = $stableIds === [] ? collect() : DB::table('scores')
            ->whereIn('legacy_score_id', $stableIds)
            ->orderByDesc('id')
            ->get(['id', 'legacy_score_id', 'user_id', 'beatmap_id', 'ruleset_id', 'has_replay'])
            ->groupBy('legacy_score_id');

        $out = [];
        foreach ($dbRows as $r) {
            $uid = (int) $r->user_id;
            $bid = (int) $r->beatmap_id;
            $u = $users[$uid] ?? null;
            $bm = $beatmaps[$bid] ?? null;

            $inputDetails = json_decode((string) ($r->input_details_json ?? '{}'), true);
            if (!is_array($inputDetails)) {
                $inputDetails = [];
            }
            $acSnapshot = json_decode((string) ($r->ac_snapshot_json ?? '{}'), true);
            if (!is_array($acSnapshot)) {
                $acSnapshot = [];
            }

            $websiteScoreId = null;
            $scoreUrl = null;
            $replayUrl = null;
            if ($r->score_source === 'lazer') {
                $websiteScoreId = (int) $r->score_id;
                $ls = $lazerScores[$websiteScoreId] ?? null;
                $scoreUrl = route('scores.show', ['score' => $websiteScoreId]);
                if ($ls !== null && (bool) $ls->has_replay) {
                    $replayUrl = route('scores.download', ['score' => $websiteScoreId]);
                }
            } else {
                $linkedId = (int) ($inputDetails['osu_web_score_id'] ?? 0);
                $ms = $mirroredStableScores->get((int) $r->score_id)?->first(fn ($score) =>
                    (int) $score->user_id === $uid && (int) $score->beatmap_id === $bid
                    && (int) $score->ruleset_id === (int) $r->ruleset_id
                    && ($linkedId <= 0 || (int) $score->id === $linkedId));
                $recordedWebId = $linkedId > 0 ? $linkedId : ($ms !== null ? (int) $ms->id : null);
                if ($recordedWebId !== null && $recordedWebId > 0) {
                    $websiteScoreId = $recordedWebId;
                    $scoreUrl = route('scores.show', ['score' => $recordedWebId]);
                    if ($ms === null || (bool) $ms->has_replay) {
                        $replayUrl = route('scores.download', ['score' => $recordedWebId]);
                    }
                } elseif ((bool) $r->passed) {
                    // Relax/Autopilot stable play kept in TomYum's mode scores.
                    $scoreUrl = route('scores.tomyum', ['score' => (int) $r->score_id]);
                    $replayUrl = route('scores.tomyum.download', ['score' => (int) $r->score_id]);
                }
            }

            $beatmapTitle = $bm !== null && $bm->title !== null
                ? ((presence($bm->artist) !== null ? "{$bm->artist} - " : '')."{$bm->title} [{$bm->diff}]")
                : ($bid > 0 ? "Beatmap #{$bid}" : 'Unknown beatmap');

            $mHash = $r->machine_id_hash;
            $out[] = [
                'id' => (int) $r->id,
                'is_historical' => false,
                'score_source' => (string) $r->score_source,
                'score_id' => (int) $r->score_id,
                'website_score_id' => $websiteScoreId,
                'score_token_id' => $r->score_token_id !== null ? (int) $r->score_token_id : null,
                'score_url' => $scoreUrl,
                'replay_url' => $replayUrl,
                'user_id' => $uid,
                'username' => $u->username ?? "User #{$uid}",
                'user_restricted' => $u !== null && ((int) $u->user_warnings !== 0 || (int) $u->user_type !== 0),
                'beatmap_id' => $bid,
                'beatmapset_id' => $bm->beatmapset_id ?? null,
                'beatmap_title' => $beatmapTitle,
                'ruleset_id' => (int) $r->ruleset_id,
                'ruleset_name' => static::rulesetLabel((int) $r->ruleset_id),
                'mods_summary' => $r->mods_summary ?: 'NM',
                'pp' => $r->pp !== null ? (float) $r->pp : null,
                'passed' => (bool) $r->passed,
                'client_family' => (string) $r->client_family,
                'client_family_label' => static::friendlyClientFamily((string) $r->client_family),
                'client_version' => $r->client_version,
                'version_hash' => $r->version_hash,
                'machine_id_hash' => $mHash,
                'machine_short' => $mHash !== null ? substr($mHash, 0, 10) : null,
                'machine_account_count' => $mHash !== null ? ($machineAccountCounts[$mHash] ?? 1) : 0,
                'machine_display' => $r->machine_display,
                'ip_hash' => $r->ip_hash,
                'tablet_summary' => $r->tablet_summary,
                'input_details' => $inputDetails,
                'ac_verdict' => (string) $r->ac_verdict,
                'ac_findings' => (int) $r->ac_findings,
                'ac_decoded_findings' => static::decodeFindings((int) $r->ac_findings, (string) $r->score_source),
                'ac_guard_build' => $r->ac_guard_build,
                'ac_snapshot' => $acSnapshot,
                'flagged_at_time' => (bool) $r->flagged_at_time,
                'hold_status' => $r->hold_status ?? null,
                'hold_expires_at' => $r->hold_expires_at ?? null,
                'created_at' => Carbon::parse($r->created_at, 'UTC'),
            ];
        }

        return $out;
    }

    /**
     * Synthesizes a provenance entry for an older score that predates tomyum_score_provenance,
     * dynamically correlating flag history, staff logs, Circleguard checks, evidence, and device hashes around play time.
     *
     * @return ?array<string, mixed>
     */
    private static function loadHistoricalScore(?User $actor, array $score, string $sourceFilter): ?array
    {
        ['id' => $scoreId, 'kind' => $kind, 'web' => $webRow, 'server' => $ts] = $score;
        if ($kind === 'number' && $webRow === null && $ts === null && $sourceFilter !== 'lazer') {
            $webRow = DB::table('scores')->where('legacy_score_id', $scoreId)->first();
        }

        if ($webRow !== null) {
            $isStable = $webRow->legacy_score_id !== null && (int) $webRow->legacy_score_id > 0;
            $actualSource = $isStable ? 'stable' : 'lazer';
            if ($sourceFilter !== 'all' && $sourceFilter !== $actualSource) {
                return null;
            }

            $uid = (int) $webRow->user_id;
            $bid = (int) $webRow->beatmap_id;
            $playedAt = Carbon::parse($webRow->ended_at, 'UTC');
            $data = json_decode((string) ($webRow->data ?? '{}'), true) ?: [];
            $modsAcronyms = array_values(array_filter(
                array_column(array_filter((array) ($data['mods'] ?? []), 'is_array'), 'acronym'),
                fn ($a) => is_string($a) && ($isStable ? $a !== 'CL' : true)
            ));

            $clientFamily = $isStable ? 'stable' : 'lazer-other';
            $clientVersion = null;
            if ($isStable) {
                $sc = DB::table('tomyum_score_clients')->where('score_id', $webRow->id)->first();
                if ($sc !== null) {
                    $clientVersion = $sc->build;
                    $clientFamily = match ($sc->kind) {
                        'somtum-client' => 'somtum-stable',
                        'legacy' => 'legacy-stable',
                        default => (stripos((string) $sc->build, 'somtum') !== false ? 'somtum-stable' : 'stable'),
                    };
                }
            } elseif (!empty($webRow->build_id)) {
                $b = Build::find((int) $webRow->build_id);
                if ($b !== null) {
                    $clientVersion = $b->version;
                    $clientFamily = match ($b->stream_id) {
                        TomYumLazerBuilds::STREAMS['lazer'] => 'tumthai',
                        TomYumLazerBuilds::STREAMS['lazer_next'] => 'tumthai-next',
                        default => 'lazer-other',
                    };
                }
            }

            $tokenId = !$isStable ? DB::table('score_tokens')->where('score_id', $webRow->id)->value('id') : null;

            return static::finalizeHistoricalEntry(
                actor: $actor,
                scoreSource: $actualSource,
                scoreId: $isStable ? (int) $webRow->legacy_score_id : (int) $webRow->id,
                websiteScoreId: (int) $webRow->id,
                tokenId: $tokenId !== null ? (int) $tokenId : null,
                userId: $uid,
                beatmapId: $bid,
                rulesetId: (int) $webRow->ruleset_id,
                modsSummary: $modsAcronyms === [] ? 'NM' : implode('', $modsAcronyms),
                pp: $webRow->pp !== null ? (float) $webRow->pp : null,
                passed: (bool) $webRow->passed,
                hasReplay: (bool) $webRow->has_replay,
                isModeScore: false,
                clientFamily: $clientFamily,
                clientVersion: $clientVersion,
                playedAt: $playedAt,
            );
        }

        if ($ts !== null) {
            $actualSource = $ts['fromLazer'] ? 'lazer' : 'stable';
            if ($sourceFilter !== 'all' && $sourceFilter !== $actualSource) {
                return null;
            }
            $kind = (string) ($ts['clientKind'] ?? '');
            $cBuild = $ts['clientBuild'] ?? null;
            $clientFamily = $ts['fromLazer'] ? 'lazer-other' : match ($kind) {
                'somtum-client' => 'somtum-stable',
                'legacy' => 'legacy-stable',
                default => (is_string($cBuild) && stripos($cBuild, 'somtum') !== false ? 'somtum-stable' : 'stable'),
            };
            $webId = isset($ts['osuWebScoreId']) && is_numeric($ts['osuWebScoreId']) ? (int) $ts['osuWebScoreId'] : null;
            $mode = (int) ($ts['mode'] ?? 0);

            return static::finalizeHistoricalEntry(
                actor: $actor,
                scoreSource: $actualSource,
                scoreId: $ts['fromLazer'] && $webId ? $webId : $scoreId,
                websiteScoreId: $webId,
                tokenId: null,
                userId: (int) $ts['userId'],
                beatmapId: (int) $ts['beatmapId'],
                rulesetId: (int) ($ts['rulesetId'] ?? ($mode % 4)),
                modsSummary: (string) ($ts['modsSummary'] ?? 'NM'),
                pp: isset($ts['pp']) && is_numeric($ts['pp']) ? (float) $ts['pp'] : null,
                passed: (bool) ($ts['passed'] ?? true),
                hasReplay: (bool) ($ts['hasReplay'] ?? false),
                isModeScore: $mode >= 4 && $webId === null,
                clientFamily: $clientFamily,
                clientVersion: is_string($cBuild) ? $cBuild : null,
                playedAt: Carbon::parse($ts['submittedAt'] ?? 'now', 'UTC'),
            );
        }

        if ($sourceFilter !== 'lazer' && $kind !== 'web') {
            foreach ([
                0 => 'osu_scores_high',
                1 => 'osu_scores_taiko_high',
                2 => 'osu_scores_fruits_high',
                3 => 'osu_scores_mania_high',
            ] as $rId => $legacyTable) {
                try {
                    if (($score['ruleset'] !== null && $score['ruleset'] !== $rId) || !Schema::hasTable($legacyTable)) {
                        continue;
                    }
                    $lRow = DB::table($legacyTable)->where('score_id', $scoreId)->first();
                    if ($lRow !== null) {
                        $modIds = app('mods')->bitsetToIds((int) ($lRow->enabled_mods ?? 0));

                        return static::finalizeHistoricalEntry(
                            actor: $actor,
                            scoreSource: 'stable',
                            scoreId: (int) $lRow->score_id,
                            websiteScoreId: null,
                            tokenId: null,
                            userId: (int) $lRow->user_id,
                            beatmapId: (int) $lRow->beatmap_id,
                            rulesetId: $rId,
                            modsSummary: $modIds === [] ? 'NM' : implode('', $modIds),
                            pp: $lRow->pp !== null ? (float) $lRow->pp : null,
                            passed: true,
                            hasReplay: (bool) ($lRow->replay ?? false),
                            isModeScore: false,
                            clientFamily: 'stable',
                            clientVersion: null,
                            playedAt: Carbon::parse($lRow->date, 'UTC'),
                        );
                    }
                } catch (\Throwable) {
                }
            }
        }

        return null;
    }

    /**
     * Builds the full inspection drawer payload including other accounts on the same machine and the ±30m AC/evidence timeline.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function buildDetailedInspection(?User $actor, array $row): array
    {
        $machineAccounts = [];
        $mHash = $row['machine_id_hash'] ?? null;
        if (is_string($mHash) && $mHash !== '') {
            $seen = DB::table(static::TABLE.' AS p')
                ->leftJoin('phpbb_users AS u', 'u.user_id', '=', 'p.user_id')
                ->where('p.machine_id_hash', $mHash)
                ->groupBy('p.user_id', 'u.username', 'u.user_warnings', 'u.user_type')
                ->select([
                    'p.user_id',
                    'u.username',
                    'u.user_warnings',
                    'u.user_type',
                    DB::raw('COUNT(*) AS score_count'),
                    DB::raw('MIN(p.created_at) AS first_seen'),
                    DB::raw('MAX(p.created_at) AS last_seen'),
                ])
                ->orderByDesc('last_seen')
                ->limit(30)
                ->get();

            foreach ($seen as $acc) {
                $machineAccounts[] = [
                    'user_id' => (int) $acc->user_id,
                    'username' => $acc->username ?? "User #{$acc->user_id}",
                    'restricted' => ((int) ($acc->user_warnings ?? 0) !== 0 || (int) ($acc->user_type ?? 0) !== 0),
                    'score_count' => (int) $acc->score_count,
                    'first_seen' => $acc->first_seen,
                    'last_seen' => $acc->last_seen,
                ];
            }
        }

        // Merge any hardware-linked accounts from TomYum /users/{id}/devices if present on snapshot or live lookup.
        $deviceOtherUsers = $row['ac_snapshot']['device_other_users'] ?? [];
        if (is_array($deviceOtherUsers)) {
            $existingIds = array_column($machineAccounts, 'user_id');
            foreach ($deviceOtherUsers as $du) {
                $duId = (int) ($du['id'] ?? 0);
                if ($duId > 0 && !in_array($duId, $existingIds, true)) {
                    $uRow = DB::table('phpbb_users')->where('user_id', $duId)->first(['username', 'user_warnings', 'user_type']);
                    $machineAccounts[] = [
                        'user_id' => $duId,
                        'username' => $uRow->username ?? ($du['username'] ?? "User #{$duId}"),
                        'restricted' => $uRow !== null && ((int) $uRow->user_warnings !== 0 || (int) $uRow->user_type !== 0),
                        'score_count' => 0,
                        'first_seen' => null,
                        'last_seen' => null,
                        'from_device_table' => true,
                    ];
                    $existingIds[] = $duId;
                }
            }
        }

        $playedAt = $row['created_at'] instanceof Carbon ? $row['created_at'] : Carbon::parse($row['created_at'], 'UTC');
        $timeline = static::buildTimelineAroundScore(
            actor: $actor,
            userId: (int) $row['user_id'],
            scoreSource: (string) $row['score_source'],
            scoreId: (int) $row['score_id'],
            websiteScoreId: isset($row['website_score_id']) ? (int) $row['website_score_id'] : null,
            centerUtc: $playedAt,
            windowMinutes: 30,
        );

        $row['machine_accounts'] = $machineAccounts;
        $row['timeline'] = $timeline;
        $row['sys_kv'] = static::parseKvString($row['ac_snapshot']['sys'] ?? null);
        $row['env_kv'] = static::parseKvString($row['input_details']['env'] ?? ($row['ac_snapshot']['env'] ?? null));

        return $row;
    }

    /**
     * Collects a unified ±30 minute anti-cheat, flag-history, staff-log, score-evidence, and Circleguard timeline around a replay.
     *
     * @return list<array{at: Carbon, kind: string, badge: string, severity: string, summary: string, details: ?string, link: ?string}>
     */
    public static function buildTimelineAroundScore(
        ?User $actor,
        int $userId,
        string $scoreSource,
        int $scoreId,
        ?int $websiteScoreId,
        Carbon $centerUtc,
        int $windowMinutes = 30,
    ): array {
        $from = $centerUtc->copy()->subMinutes($windowMinutes);
        $to = $centerUtc->copy()->addMinutes($windowMinutes);
        $events = [];

        $admin = new TomYumAdmin($actor);

        // 1. TomYum FlagHistory sessions overlapping [from, to].
        try {
            $fhResp = $admin->withTimeout(4)->get("/users/{$userId}/flag-history", [
                'since' => $from->toIso8601String(),
                'until' => $to->toIso8601String(),
                'limit' => 50,
            ]);
            if ($fhResp->successful()) {
                $sessionNumbers = [];
                foreach ((array) ($fhResp->json('entries') ?? []) as $e) {
                    if (!is_array($e)) {
                        continue;
                    }
                    $findings = (int) ($e['findings'] ?? 0);
                    $at = Carbon::parse($e['firstSeenAt'] ?? $centerUtc, 'UTC');
                    $mobileInfo = ($e['source'] ?? '') === 'guard' ? TomYumReplayReview::MOBILE_INFO : 0;
                    $other = ($findings & 0xFFFFFFFF) & ~$mobileInfo;
                    // Group observations in this timeline without exposing any session identifier.
                    $session = (string) ($e['sessionId'] ?? '');
                    $group = $session === '' ? null : ($sessionNumbers[$session] ??= count($sessionNumbers) + 1);
                    $events[] = [
                        'at' => $at,
                        'kind' => 'flag_history',
                        'session_group' => $group,
                        'badge' => strtoupper((string) ($e['source'] ?? 'AC')).($findings === 0 ? ' CLEAN' : sprintf(' 0x%X', $findings)),
                        'severity' => $findings === 0 ? 'success' : ($other === 0 ? 'info' : 'warn'),
                        'summary' => sprintf(
                            '%s (%s) — %s%s',
                            $e['buildId'] ?? 'session',
                            $e['clientKind'] ?? $scoreSource,
                            $e['findingsLabel'] ?? ($findings === 0 ? 'clean' : sprintf('0x%X', $findings)),
                            !empty($e['endedAt']) ? ' · ended '.Carbon::parse($e['endedAt'], 'UTC')->format('H:i:s').' UTC' : ' · active during window'
                        ),
                        'details' => presence($e['details'] ?? null),
                        'link' => null,
                    ];
                }
            }
        } catch (\Throwable) {
        }

        // 2. TomYum Staff Log (/log?targetId=...) filtered to ±windowMinutes & AC/moderation actions.
        try {
            $logResp = $admin->withTimeout(4)->get('/log', [
                'targetId' => $userId,
                'limit' => 150,
            ]);
            if ($logResp->successful()) {
                foreach ((array) ($logResp->json() ?? []) as $entry) {
                    if (!is_array($entry) || empty($entry['createdAt'])) {
                        continue;
                    }
                    $at = Carbon::parse($entry['createdAt'], 'UTC');
                    if ($at->lt($from) || $at->gt($to)) {
                        continue;
                    }
                    $action = (string) ($entry['action'] ?? '');
                    if (!preg_match('/^(anticheat\.|score\.|pkms\.|held\.|evidence\.|user\.(restrict|unrestrict|ban|shared_machine|restricted_device)|circleguard\.)/i', $action)) {
                        continue;
                    }
                    $isSevere = str_contains($action, 'restrict') || str_contains($action, 'ban') || str_contains($action, 'queued') || str_contains($action, 'refused') || str_contains($action, 'evidence');
                    $events[] = [
                        'at' => $at,
                        'kind' => 'staff_log',
                        'badge' => $action,
                        'severity' => match ($action) {
                            'score.pkms_findings', 'score.pkms_grace', 'pkms.wave_removed', 'user.unrestrict' => 'info',
                            default => $isSevere ? 'error' : 'warn',
                        },
                        'summary' => (string) ($entry['summary'] ?? $action),
                        'details' => presence($entry['result'] ?? null),
                        'link' => route('panel.admin.log', ['player' => $userId, 'kind' => $action]),
                    ];
                }
            }
        } catch (\Throwable) {
        }

        // 3. Impossible-score evidence (osu.tomyum_score_evidence) within ±windowMinutes.
        try {
            if (TomYumScoreEvidence::ready()) {
                $evRows = DB::table(TomYumScoreEvidence::TABLE)
                    ->where('user_id', $userId)
                    ->whereBetween('created_at', [$from->toDateTimeString(), $to->toDateTimeString()])
                    ->orderByDesc('id')
                    ->limit(25)
                    ->get();
                foreach ($evRows as $ev) {
                    $events[] = [
                        'at' => Carbon::parse($ev->created_at, 'UTC'),
                        'kind' => 'evidence',
                        'badge' => 'EVIDENCE · '.$ev->code,
                        'severity' => 'error',
                        'summary' => $ev->reason,
                        'details' => presence($ev->client_info),
                        'link' => route('panel.gmt.held.evidence', ['user' => $userId]),
                    ];
                }
            }
        } catch (\Throwable) {
        }

        // 4. Circleguard checks (exact score match OR ±windowMinutes for this user).
        try {
            if (TomYumCircleguardChecks::ready()) {
                // Circleguard uses the website id, or an offset for server-only stable mode plays.
                $candidateScoreIds = $websiteScoreId !== null ? [$websiteScoreId]
                    : ($scoreSource === 'stable' ? [TomYumCircleguardChecks::MODE_SCORE_OFFSET + $scoreId] : []);

                $cgRows = DB::table('tomyum_circleguard_checks')
                    ->where('user_id', $userId)
                    ->where(function ($q) use ($candidateScoreIds, $from, $to) {
                        $q->whereBetween('created_at', [$from->toDateTimeString(), $to->toDateTimeString()]);
                        if ($candidateScoreIds !== []) {
                            $q->orWhereIn('score_id', $candidateScoreIds);
                        }
                    })
                    ->orderByDesc('id')
                    ->limit(30)
                    ->get();

                foreach ($cgRows as $cg) {
                    $isExact = in_array((int) $cg->score_id, $candidateScoreIds, true);
                    $flagged = in_array($cg->action, ['reported', 'restricted'], true) || (bool) $cg->has_evidence;
                    $reasons = json_decode((string) ($cg->reasons ?? '[]'), true);
                    $events[] = [
                        'at' => Carbon::parse($cg->created_at, 'UTC'),
                        'kind' => 'circleguard',
                        'badge' => ($isExact ? 'THIS REPLAY · ' : '').'CIRCLEGUARD '.strtoupper((string) $cg->action).' (risk '.$cg->risk.')',
                        'severity' => $flagged ? 'error' : 'success',
                        'summary' => ($isExact ? 'Circleguard check on this replay: ' : "Circleguard check on score #{$cg->score_id}: ")
                            ."action={$cg->action}, risk={$cg->risk}/{$cg->restrict_risk}"
                            .($cg->ml_probability !== null ? sprintf(', ml=%.2f', (float) $cg->ml_probability) : ''),
                        'details' => is_array($reasons) && $reasons !== [] ? implode('; ', array_map(fn ($r) => is_string($r) ? $r : json_encode($r), $reasons)) : null,
                        'link' => route('panel.gmt.circleguard.show', ['id' => $cg->id]),
                    ];
                }
            }
        } catch (\Throwable) {
        }

        usort($events, fn (array $a, array $b) => $a['at']->getTimestamp() <=> $b['at']->getTimestamp());

        return $events;
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private static function classifyLazerClient(?Build $build, ?array $partner, bool $hasTumThaiHeader): array
    {
        if ($build !== null) {
            if ($build->stream_id === TomYumLazerBuilds::STREAMS['lazer']) {
                return ['tumthai', presence($build->version)];
            }
            if ($build->stream_id === TomYumLazerBuilds::STREAMS['lazer_next']) {
                return ['tumthai-next', presence($build->version)];
            }
        }
        if ($partner !== null) {
            $slug = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($partner['slug'] ?? $partner['name'] ?? 'custom'))) ?: 'custom';

            return ['partner:'.$slug, presence($partner['name'] ?? null)];
        }
        if ($hasTumThaiHeader) {
            return ['tumthai', presence($build?->version)];
        }

        return ['lazer-other', presence($build?->version)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function fetchLazerGuardSnapshot(int $userId, ?string $clientHashes): array
    {
        try {
            $admin = (new TomYumAdmin())->withTimeout(3);
            if ($clientHashes !== null) {
                $resp = $admin->post('/lazer/client-check', [
                    'user_id' => $userId,
                    'client_hashes' => $clientHashes,
                ]);
                if ($resp->successful() && is_array($json = $resp->json())) {
                    return $json;
                }
            } else {
                $resp = $admin->get("/lazer/guard-check/{$userId}");
                if ($resp->successful() && is_array($json = $resp->json())) {
                    return $json;
                }
            }

            $resp = $admin->get("/users/{$userId}/lazer-client");
            if ($resp->successful() && is_array($json = $resp->json())) {
                $guardFindings = (int) ($json['findings'] ?? 0);
                $pkmsFindings = (int) ($json['pkmsFindings'] ?? 0);

                return [
                    'guard' => $json['level'] ?? 'unknown',
                    'findings' => $guardFindings | $pkmsFindings,
                    'guard_findings' => $guardFindings,
                    'pkms_findings' => $pkmsFindings,
                    'details' => $json['details'] ?? null,
                    'pkms_details' => $json['pkmsDetails'] ?? null,
                    'env' => $json['env'] ?? null,
                    'sys' => $json['sys'] ?? null,
                    'guard_hash' => $json['guardHash'] ?? null,
                    'native_build' => $json['nativeBuild'] ?? ($json['pkmsBuildId'] ?? ($json['buildId'] ?? null)),
                    'platform' => $json['platform'] ?? null,
                    'module' => $json['module'] ?? null,
                    'build_id' => $json['buildId'] ?? null,
                ];
            }
        } catch (\Throwable) {
        }

        return ['guard' => 'unknown', 'findings' => 0];
    }

    private static function formatLazerMachineDisplay(
        ?string $platform,
        string $clientFamily,
        ?string $clientVersion,
        ?string $clientHashes,
        ?string $sys,
    ): string {
        $platLabel = match (strtolower((string) $platform)) {
            'windows' => 'Windows',
            'linux' => 'Linux',
            'macos', 'osx' => 'macOS',
            'android' => 'Android',
            'ios' => 'iOS',
            default => presence($platform) !== null ? ucfirst((string) $platform) : 'Unknown OS',
        };

        $sysKv = static::parseKvString($sys);
        if (!empty($sysKv['model']) || !empty($sysKv['hw'])) {
            $deviceModel = trim(($sysKv['mfr'] ?? '').' '.($sysKv['model'] ?? ($sysKv['hw'] ?? '')));
            $osVer = $sysKv['os'] ?? null;
            $platLabel .= ' ('.trim($deviceModel.($osVer !== null ? " · {$osVer}" : '')).')';
        }

        $clientLabel = static::friendlyClientFamily($clientFamily);
        if ($clientVersion !== null && !str_contains($clientLabel, $clientVersion)) {
            $clientLabel .= ' '.$clientVersion;
        }

        $shortFp = null;
        if (is_string($clientHashes) && $clientHashes !== '') {
            $parts = explode(':', rtrim($clientHashes, ':'));
            if (count($parts) >= 4 && strlen($parts[3]) >= 8 && !in_array(strtolower($parts[3]), static::TRIVIAL_MD5, true)) {
                $shortFp = 'u:'.substr(strtolower($parts[3]), 0, 8);
            }
        }

        return $platLabel.' · '.$clientLabel.($shortFp !== null ? " ({$shortFp})" : '');
    }

    private static function guessPlatformFromUa(string $ua): ?string
    {
        $lower = strtolower($ua);

        return match (true) {
            str_contains($lower, 'android') => 'android',
            str_contains($lower, 'iphone') || str_contains($lower, 'ipad') || str_contains($lower, 'ios') => 'ios',
            str_contains($lower, 'windows') => 'windows',
            str_contains($lower, 'macintosh') || str_contains($lower, 'mac os') => 'macos',
            str_contains($lower, 'linux') => 'linux',
            default => null,
        };
    }

    private static function extractModsSummary(SoloScore $score, mixed $requestMods): string
    {
        $mods = is_array($requestMods) ? $requestMods : ($score->data->mods ?? []);
        $acronyms = [];
        foreach ((array) $mods as $m) {
            $a = is_array($m) ? ($m['acronym'] ?? null) : (is_object($m) ? ($m->acronym ?? null) : null);
            if (is_string($a) && $a !== '') {
                $acronyms[] = strtoupper($a);
            }
        }

        return $acronyms === [] ? 'NM' : implode('', $acronyms);
    }

    /**
     * @return list<string>
     */
    private static function checkNearbyDetections(int $userId, Carbon $nowUtc, int $minutes = 15): array
    {
        $detections = [];
        $from = $nowUtc->copy()->subMinutes($minutes);
        $to = $nowUtc->copy()->addMinutes($minutes);

        try {
            $fh = (new TomYumAdmin())->withTimeout(2)->get("/users/{$userId}/flag-history", [
                'since' => $from->toIso8601String(),
                'until' => $to->toIso8601String(),
                'limit' => 20,
            ]);
            if ($fh->successful()) {
                foreach ((array) ($fh->json('entries') ?? []) as $e) {
                    $f = (int) ($e['findings'] ?? 0);
                    if ((($f & 0xFFFFFFFF) & ~0x08000000) !== 0) {
                        $detections[] = sprintf('flag_history:%s:0x%X', $e['source'] ?? 'ac', $f);
                        break;
                    }
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (TomYumScoreEvidence::ready()) {
                $evCount = DB::table(TomYumScoreEvidence::TABLE)
                    ->where('user_id', $userId)
                    ->whereBetween('created_at', [$from->toDateTimeString(), $to->toDateTimeString()])
                    ->count();
                if ($evCount > 0) {
                    $detections[] = "score_evidence:{$evCount}";
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (TomYumCircleguardChecks::ready()) {
                $cgCount = DB::table('tomyum_circleguard_checks')
                    ->where('user_id', $userId)
                    ->where(fn ($q) => $q->whereIn('action', ['reported', 'restricted'])->orWhere('has_evidence', true))
                    ->whereBetween('created_at', [$from->toDateTimeString(), $to->toDateTimeString()])
                    ->count();
                if ($cgCount > 0) {
                    $detections[] = "circleguard:{$cgCount}";
                }
            }
        } catch (\Throwable) {
        }

        return $detections;
    }

    /**
     * Finalizes a dynamically correlated historical score entry when no tomyum_score_provenance row exists yet.
     *
     * @return array<string, mixed>
     */
    private static function finalizeHistoricalEntry(
        ?User $actor,
        string $scoreSource,
        int $scoreId,
        ?int $websiteScoreId,
        ?int $tokenId,
        int $userId,
        int $beatmapId,
        int $rulesetId,
        string $modsSummary,
        ?float $pp,
        bool $passed,
        bool $hasReplay,
        bool $isModeScore,
        string $clientFamily,
        ?string $clientVersion,
        Carbon $playedAt,
    ): array {
        $u = DB::table('phpbb_users')->where('user_id', $userId)->first(['username', 'user_warnings', 'user_type']);
        $bm = $beatmapId > 0 ? DB::table('osu_beatmaps AS b')
            ->leftJoin('osu_beatmapsets AS bs', 'bs.beatmapset_id', '=', 'b.beatmapset_id')
            ->where('b.beatmap_id', $beatmapId)
            ->first(['b.beatmap_id', 'b.beatmapset_id', 'b.version AS diff', 'bs.artist', 'bs.title']) : null;

        $beatmapTitle = $bm !== null && $bm->title !== null
            ? ((presence($bm->artist) !== null ? "{$bm->artist} - " : '')."{$bm->title} [{$bm->diff}]")
            : ($beatmapId > 0 ? "Beatmap #{$beatmapId}" : 'Unknown beatmap');

        // Look up player's closest recorded device hash from TomYum /users/{id}/devices so historical scores still show machine & multi-accounts!
        $machineIdHash = null;
        $machineDisplay = 'Historical play · '.static::friendlyClientFamily($clientFamily).($clientVersion !== null ? " {$clientVersion}" : '');
        $deviceOtherUsers = [];
        $machineAccountCount = 0;
        try {
            $devResp = (new TomYumAdmin($actor))->withTimeout(3)->get("/users/{$userId}/devices");
            if ($devResp->successful() && is_array($devices = $devResp->json()) && $devices !== []) {
                $best = null;
                $bestDiff = PHP_INT_MAX;
                foreach ($devices as $dev) {
                    if (!is_array($dev)) {
                        continue;
                    }
                    $lu = !empty($dev['lastUsed']) ? Carbon::parse($dev['lastUsed'], 'UTC') : null;
                    $diff = $lu !== null ? abs($lu->getTimestamp() - $playedAt->getTimestamp()) : 999999999;
                    if ($diff < $bestDiff) {
                        $bestDiff = $diff;
                        $best = $dev;
                    }
                }
                if ($best !== null) {
                    $rawMach = static::firstNonTrivial($best['uninstallId'] ?? null, $best['diskSerial'] ?? null, $best['adapters'] ?? null);
                    $machineIdHash = static::computeMachineHashFromRaw($rawMach);
                    if ($rawMach !== null) {
                        $machineDisplay .= ' (u:'.substr(strtolower($rawMach), 0, 8).', closest device)';
                    }
                    $deviceOtherUsers = is_array($best['otherUsers'] ?? null) ? $best['otherUsers'] : [];
                    $machineAccountCount = 1 + count($deviceOtherUsers);
                }
            }
        } catch (\Throwable) {
        }

        if ($machineIdHash !== null) {
            $provCnt = (int) DB::table(static::TABLE)->where('machine_id_hash', $machineIdHash)->distinct('user_id')->count('user_id');
            $machineAccountCount = max($machineAccountCount, $provCnt);
        }

        $timeline = static::buildTimelineAroundScore($actor, $userId, $scoreSource, $scoreId, $websiteScoreId, $playedAt, 30);

        $acFindings = 0;
        $acBuild = null;
        $acDetails = null;
        $tabletSummary = null;
        $severeEvents = 0;
        foreach ($timeline as $ev) {
            if ($ev['severity'] === 'error') {
                $severeEvents++;
            }
            if ($ev['kind'] === 'flag_history' && $acBuild === null) {
                if (preg_match('/^([^\s(]+)/', $ev['summary'], $bmMatch) === 1) {
                    $acBuild = $bmMatch[1];
                }
                if (preg_match('/0x([0-9A-Fa-f]+)/', $ev['badge'], $hexMatch) === 1) {
                    $acFindings |= (int) hexdec($hexMatch[1]);
                }
                $acDetails = $ev['details'];
            }
            if ($ev['kind'] === 'staff_log' && str_contains($ev['badge'], 'tablet_plugins') && $tabletSummary === null) {
                $tabletSummary = static::clip($ev['summary'], 180);
            }
        }

        // Nearby history cannot establish verification for a play without its own snapshot.
        $acVerdict = 'unknown';
        $flaggedAtTime = $severeEvents > 0;

        $scoreUrl = null;
        $replayUrl = null;
        if ($websiteScoreId !== null && $websiteScoreId > 0) {
            $scoreUrl = route('scores.show', ['score' => $websiteScoreId]);
            if ($hasReplay) {
                $replayUrl = route('scores.download', ['score' => $websiteScoreId]);
            }
        } elseif ($isModeScore) {
            $scoreUrl = route('scores.tomyum', ['score' => $scoreId]);
            if ($hasReplay) {
                $replayUrl = route('scores.tomyum.download', ['score' => $scoreId]);
            }
        }

        return [
            'id' => null,
            'is_historical' => true,
            'score_source' => $scoreSource,
            'score_id' => $scoreId,
            'website_score_id' => $websiteScoreId,
            'score_token_id' => $tokenId,
            'score_url' => $scoreUrl,
            'replay_url' => $replayUrl,
            'user_id' => $userId,
            'username' => $u->username ?? "User #{$userId}",
            'user_restricted' => $u !== null && ((int) $u->user_warnings !== 0 || (int) $u->user_type !== 0),
            'beatmap_id' => $beatmapId,
            'beatmapset_id' => $bm->beatmapset_id ?? null,
            'beatmap_title' => $beatmapTitle,
            'ruleset_id' => $rulesetId,
            'ruleset_name' => static::rulesetLabel($rulesetId),
            'mods_summary' => $modsSummary,
            'pp' => $pp,
            'passed' => $passed,
            'client_family' => $clientFamily,
            'client_family_label' => static::friendlyClientFamily($clientFamily),
            'client_version' => $clientVersion,
            'version_hash' => null,
            'machine_id_hash' => $machineIdHash,
            'machine_short' => $machineIdHash !== null ? substr($machineIdHash, 0, 10) : null,
            'machine_account_count' => $machineAccountCount,
            'machine_display' => $machineDisplay,
            'ip_hash' => null,
            'tablet_summary' => $tabletSummary,
            'input_details' => [
                'note' => 'No submission snapshot. Nearby events and the closest known device are estimates for context only.',
            ],
            'ac_verdict' => $acVerdict,
            'ac_findings' => $acFindings,
            'ac_decoded_findings' => static::decodeFindings($acFindings, $scoreSource),
            'ac_guard_build' => $acBuild,
            'ac_snapshot' => [
                'historical_correlation' => true,
                'details' => $acDetails,
                'device_other_users' => $deviceOtherUsers,
            ],
            'flagged_at_time' => $flaggedAtTime,
            'created_at' => $playedAt,
        ];
    }

    private static function rulesetLabel(int $rulesetId): string
    {
        if (isset(static::RULESET_NAMES[$rulesetId])) {
            return static::RULESET_NAMES[$rulesetId];
        }
        $custom = TomYumCustomRulesets::find($rulesetId);

        return $custom !== null ? $custom->name : "Ruleset #{$rulesetId}";
    }

    private static function firstNonTrivial(?string ...$candidates): ?string
    {
        foreach ($candidates as $c) {
            if (!is_string($c)) {
                continue;
            }
            $clean = strtolower(trim($c));
            if ($clean !== '' && !in_array($clean, static::TRIVIAL_MD5, true)) {
                return $clean;
            }
        }

        return null;
    }

    private static function clip(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        return mb_strlen($trimmed) <= $max ? $trimmed : mb_substr($trimmed, 0, $max);
    }
}
