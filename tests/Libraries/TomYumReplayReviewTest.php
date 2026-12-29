<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\TomYumReplayReview as Review;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class TomYumReplayReviewTest extends TestCase
{
    public function testMobileInformationIsSeparateFromTheStoredVerdict(): void
    {
        $play = [
            'score_source' => 'lazer',
            'ac_verdict' => 'verified',
            'ac_findings' => Review::MOBILE_INFO,
            'ac_snapshot' => ['nearby_detections' => ['flag_history:guard:0x88000000']],
            'flagged_at_time' => true,
        ];
        $review = Review::present($play);
        self::assertSame('VERIFIED', $review['label']);
        self::assertSame(['Mobile environment', 'Mobile shadow'], $review['observations']);
        self::assertFalse($review['nearbyAlert']);
        $play['ac_verdict'] = 'flagged';
        $play['ac_findings'] |= 0x02000000;
        self::assertSame('error', Review::present($play)['tone']);
    }

    public function testObservationsDoNotHideIndependentEventsOrHolds(): void
    {
        $play = [
            'score_source' => 'stable',
            'ac_verdict' => 'pkms_verified',
            'ac_findings' => 8,
            'hold_status' => 'held',
            'ac_snapshot' => [
                'pkms_details' => 'Windhawk',
                'pkms_findings' => 8,
                'nearby_detections' => ['flag_history:pkms:0x8', 'score_evidence:1'],
            ],
        ];
        $review = Review::present($play);
        self::assertSame(['Windhawk observed 0x8'], $review['observations']);
        self::assertTrue($review['nearbyAlert']);
        self::assertSame('HELD', $review['action']);
        $play['ac_verdict'] = 'pkms_flagged';
        $play['hold_status'] = 'approved';
        $review = Review::present($play);
        self::assertSame('error', $review['tone']);
        self::assertSame(['Module observed 0x8'], $review['observations']);
        self::assertSame('HOLD APPROVED', $review['action']);
    }

    public function testReviewFilterHonoursOldBookmarks(): void
    {
        self::assertSame('flagged', Review::filter(['flagged' => '1']));
        self::assertSame('verified', Review::filter(['flagged' => '1', 'review' => 'verified']));
        self::assertSame('all', Review::filter(['review' => 'invalid']));
    }

    public function testExpiryWarningUsesTheUtcDeadline(): void
    {
        $previous = Carbon::getTestNow();
        Carbon::setTestNow('2026-12-29 12:00:00 UTC');
        try {
            self::assertNull(Review::expiryWarning(null));
            self::assertNull(Review::expiryWarning('2026-12-31 12:00:00'));
            self::assertSame('Less than 48 hours left', Review::expiryWarning('2026-12-31 11:59:59'));
            self::assertSame('Deadline passed', Review::expiryWarning('2026-12-29 12:00:00'));
        } finally {
            Carbon::setTestNow($previous);
        }
    }
}
