<?php

declare(strict_types=1);

namespace App\Libraries;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Staff display only. Never use observations or a nearby event to infer a client's verdict.
 * The stored flagged_at_time also covered informational reports in older snapshots.
 */
final class TomYumReplayReview
{
    public const FILTERS = [
        'all' => 'All plays',
        'verified' => 'Verified',
        'flagged' => 'Flagged verdict',
        'unverified' => 'Unverified',
        'partner_unlocked' => 'Partner unlocked',
        'legacy' => 'Legacy',
        'unknown' => 'No verification data',
        'observations' => 'Raw observations',
        'nearby' => 'Nearby activity',
        'held' => 'Currently held',
    ];

    public const MOBILE_ENV = 0x08000000;
    public const MOBILE_SHADOW = 0x80000000;
    public const MOBILE_INFO = self::MOBILE_ENV | self::MOBILE_SHADOW;

    private const VERDICTS = [
        'verified' => ['verified', 'pkms_verified'],
        'flagged' => ['flagged', 'pkms_flagged'],
        'unverified' => ['unverified'],
        'partner_unlocked' => ['partner_unlocked'],
        'legacy' => ['legacy'],
        'unknown' => ['unknown', ''],
    ];

    public static function filter(array $filters): string
    {
        $filter = $filters['review'] ?? (filter_var($filters['flagged'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'flagged' : 'all');

        return is_string($filter) && isset(self::FILTERS[$filter]) ? $filter : 'all';
    }

    /** Apply before the result limit. Never rewrite the original evidence. */
    public static function apply(Builder $query, string $filter): void
    {
        if (isset(self::VERDICTS[$filter])) {
            $query->whereIn('p.ac_verdict', self::VERDICTS[$filter]);
        } elseif ($filter === 'observations') {
            $query->where('p.ac_findings', '<>', 0);
        } elseif ($filter === 'nearby') {
            $nearby = "JSON_EXTRACT(IF(JSON_VALID(p.ac_snapshot_json), p.ac_snapshot_json, '{}'), '$.nearby_detections')";
            $query->whereRaw("JSON_TYPE({$nearby}) = 'ARRAY' AND JSON_LENGTH({$nearby}) > 0");
        } elseif ($filter === 'held') {
            TomYumHeldScores::ready() ? $query->where('h.status', 'held') : $query->whereRaw('1 = 0');
        }
    }

    /** Join only on the actual website score id. Legacy and website ids can overlap. */
    public static function withReview(Builder $query): void
    {
        $query->select('p.*');
        if (!TomYumHeldScores::ready()) {
            $query->selectRaw('NULL AS hold_status');

            return;
        }

        // The legacy id alone is not unique. Resolve a single mirror using the indexed ruleset/id pair.
        $websiteId = DB::raw(<<<'SQL'
            CASE WHEN p.score_source = 'lazer' THEN p.score_id ELSE COALESCE(
                NULLIF(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(p.input_details_json), p.input_details_json, '{}'), '$.osu_web_score_id')), 'null'),
                (SELECT s.id FROM scores s WHERE s.ruleset_id = p.ruleset_id AND s.legacy_score_id = p.score_id
                    AND s.user_id = p.user_id AND s.beatmap_id = p.beatmap_id ORDER BY s.id DESC LIMIT 1)
            ) END
            SQL);
        $query->leftJoin(TomYumHeldScores::TABLE.' AS h', fn ($join) => $join
            ->on('h.score_id', '=', $websiteId)
            ->on('h.user_id', '=', 'p.user_id'))
            ->addSelect('h.status AS hold_status', 'h.expires_at AS hold_expires_at');
    }

    public static function expiryWarning(?string $deadline): ?string
    {
        if (!$deadline) {
            return null;
        }

        $due = Carbon::parse($deadline, 'UTC');
        $now = Carbon::now('UTC');
        if ($due->lte($now)) {
            return 'Deadline passed';
        }

        return $due->lt($now->addHours(48)) ? 'Less than 48 hours left' : null;
    }

    public static function mobileLabels(int $bits): array
    {
        return array_values(array_filter([
            ($bits & self::MOBILE_ENV) !== 0 ? 'Mobile environment' : null,
            ($bits & self::MOBILE_SHADOW) !== 0 ? 'Mobile shadow' : null,
        ]));
    }

    /** An informational description of an already verified report, never a trust decision. */
    public static function moduleLabel(int $bits, ?string $details, bool $verified): ?string
    {
        return $verified && $bits === 8 && preg_match('/\bWindhawk\b/i', $details ?? '') === 1
            ? 'Windhawk observed'
            : null;
    }

    public static function present(array $play): array
    {
        $snapshot = $play['ac_snapshot'] ?? [];
        $historical = !empty($play['is_historical']);
        $verdict = $historical ? 'unknown' : strtolower((string) ($play['ac_verdict'] ?? ''));
        $label = match ($verdict) {
            'unknown', '' => 'NO DATA',
            default => strtoupper(str_replace('_', ' ', $verdict)),
        };
        $verified = in_array($verdict, self::VERDICTS['verified'], true);
        $tone = match (true) {
            $verified => 'success',
            in_array($verdict, self::VERDICTS['flagged'], true) => 'error',
            in_array($verdict, self::VERDICTS['unverified'], true) => 'warn',
            default => '',
        };

        $lazer = ($play['score_source'] ?? null) === 'lazer';
        $bits = (int) ($play['ac_findings'] ?? 0) & 0xFFFFFFFF;
        $observations = $lazer ? self::mobileLabels($bits) : [];
        $other = $lazer ? $bits & ~self::MOBILE_INFO : $bits;
        if ($other !== 0) {
            $details = $snapshot['pkms_details'] ?? null;
            $name = self::moduleLabel($other, is_string($details) ? $details : null, $verified);
            $name ??= match ($other) {
                0x4, 0x1000 => 'Input observed',
                0x8 => 'Module observed',
                default => 'Raw',
            };
            $observations[] = $name.sprintf(' 0x%X', $other);
        }

        // Keep repeated observations visible as context. A matching mask cannot identify a session.
        $activity = [];
        $nearbyAlert = false;
        $events = $snapshot['nearby_detections'] ?? [];
        foreach (is_array($events) && array_is_list($events) ? $events : [] as $event) {
            $event = is_string($event) ? $event : 'Unknown event';
            $activity[] = $event;
            if (preg_match('/^flag_history:(guard|pkms-lazer|pkms):0x([0-9a-fA-F]{1,8})$/D', $event, $match)) {
                $mask = (int) hexdec($match[2]);
                $sameSource = $lazer ? $match[1] !== 'pkms' : $match[1] === 'pkms';
                $recorded = (int) ($snapshot[$match[1] === 'guard' ? 'guard_findings' : 'pkms_findings'] ?? 0);
                if (($match[1] === 'guard' && ($mask & ~self::MOBILE_INFO) === 0)
                    || ($sameSource && $mask === $recorded && ($mask & $bits) === $mask)) {
                    continue;
                }
            }
            $nearbyAlert = true;
        }

        $status = $play['hold_status'] ?? null;
        $action = match ($status) {
            'held' => 'HELD',
            'approved' => 'HOLD APPROVED',
            'rejected' => 'HOLD REJECTED',
            'expired' => 'HOLD EXPIRED',
            default => !empty($snapshot['held_reason']) ? 'HELD AT SUBMISSION' : null,
        };

        return compact('label', 'tone', 'observations', 'activity', 'nearbyAlert', 'action');
    }
}
