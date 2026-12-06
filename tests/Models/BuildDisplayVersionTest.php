<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Build;
use App\Models\UpdateStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BuildDisplayVersionTest extends TestCase
{
    public static function displayVersionProvider(): array
    {
        return [
            'stable somtum1' => ['stable', 'b20261118.1somtum1', '20261118.1-somtum1'],
            'cuttingedge somtum1' => ['cuttingedge', 'b20261118somtum1cuttingedge', '20261118-somtum1'],
            'tumthai next' => ['tachyon', '2026.1206.1-next', '2026.1206.1-next'],
            'tumthai next without stream relation' => [null, '2026.1206.1-next', '2026.1206.1-next'],
            'legacy' => ['legacy', '20261206somtum1', '20261206somtum1'],
            'tumthai' => ['lazer', '2026.1206.1', '2026.1206.1'],
        ];
    }

    #[DataProvider('displayVersionProvider')]
    public function testDisplayVersion(?string $streamName, string $version, string $expected): void
    {
        $build = new Build();
        $build->version = $version;

        if ($streamName !== null) {
            $stream = new UpdateStream();
            $stream->name = $streamName;
            $build->setRelation('updateStream', $stream);
        } else {
            $build->setRelation('updateStream', null);
        }

        $this->assertSame($expected, $build->displayVersion());
    }
}
