<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\TomYumUnknownBuilds;
use PHPUnit\Framework\TestCase;

class TomYumUnknownBuildsTest extends TestCase
{
    private static function entry(array $overrides = []): array
    {
        return array_merge([
            'kind' => 'lazer-build',
            'id' => 'abc',
            'count' => 1,
            'first_seen' => 100,
            'last_seen' => 100,
            'last_user_id' => 1,
            'last_client' => 'solo',
        ], $overrides);
    }

    public function testNormaliseId(): void
    {
        $this->assertSame('(none)', TomYumUnknownBuilds::normaliseId(null));
        $this->assertSame('(none)', TomYumUnknownBuilds::normaliseId('  '));
        $this->assertSame('abcdef', TomYumUnknownBuilds::normaliseId(' ABCDEF '));
        $this->assertSame('(invalid)', TomYumUnknownBuilds::normaliseId('a b'));
        $this->assertSame('(invalid)', TomYumUnknownBuilds::normaliseId(str_repeat('a', 129)));
    }

    public function testMergeAddsToStored(): void
    {
        $stored = static::entry(['count' => 10, 'first_seen' => 50, 'last_seen' => 200, 'last_user_id' => 2]);
        $merged = TomYumUnknownBuilds::merge($stored, static::entry(['first_seen' => 300, 'last_seen' => 300, 'last_user_id' => 3, 'last_client' => null]));

        $this->assertSame(11, $merged['count']);
        $this->assertSame(50, $merged['first_seen']);
        $this->assertSame(300, $merged['last_seen']);
        $this->assertSame(3, $merged['last_user_id']);
        $this->assertSame('solo', $merged['last_client']);
    }

    public function testMergeKeepsNewerLastUser(): void
    {
        $stored = static::entry(['last_seen' => 500, 'last_user_id' => 9]);
        $merged = TomYumUnknownBuilds::merge($stored, static::entry(['first_seen' => 10, 'last_seen' => 10, 'last_user_id' => 4]));

        $this->assertSame(9, $merged['last_user_id']);
        $this->assertSame(10, $merged['first_seen']);
        $this->assertSame(500, $merged['last_seen']);
    }

    public function testMergeWithNothingStored(): void
    {
        $window = static::entry();
        $this->assertSame($window, TomYumUnknownBuilds::merge(null, $window));
    }

    public function testDecodeReadsThePluginsFormat(): void
    {
        $entry = TomYumUnknownBuilds::decode('{"kind":"pkms","id":"pkms/9.9","count":5,"first_seen":1,"last_seen":2,"last_user_id":3,"last_client":null}');

        $this->assertSame(['kind' => 'pkms', 'id' => 'pkms/9.9', 'count' => 5, 'first_seen' => 1, 'last_seen' => 2, 'last_user_id' => 3, 'last_client' => null], $entry);
        $this->assertNull(TomYumUnknownBuilds::decode('not json'));
        $this->assertNull(TomYumUnknownBuilds::decode('{"count":1}'));
        $this->assertNull(TomYumUnknownBuilds::decode(null));
    }
}
