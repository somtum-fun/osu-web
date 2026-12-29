<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\TomYumLazerBuilds;
use App\Libraries\TomYumScoreClient;
use App\Models\Build;
use App\Models\Solo\Score;
use Illuminate\Database\SQLiteConnection;
use PHPUnit\Framework\TestCase;

class TomYumScoreClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../../app/helpers.php';
    }

    private function score(string $data, int $ruleset = 0, ?int $build = null): Score
    {
        return (new Score())->setRawAttributes([
            'legacy_score_id' => null,
            'ruleset_id' => $ruleset,
            'build_id' => $build,
            'data' => $data,
        ], true);
    }

    public function testNativeScoreRequiresBothDroidStatsAndDr(): void
    {
        $native = '{"mods":[{"acronym":"HD"},{"acronym":"DR"}],"droid_statistics":{"slider_end_hits":0}}';
        $this->assertSame(['name' => 'osu!droid', 'build' => null], TomYumScoreClient::forScore($this->score($native)));
        foreach ([
            $this->score('{"mods":[{"acronym":"DR"}]}'),
            $this->score('{"mods":[],"droid_statistics":{}}'),
            $this->score($native, 3),
        ] as $score) {
            $this->assertSame('Lazer', TomYumScoreClient::forScore($score)['name']);
        }
    }

    public function testMatchedBuildWins(): void
    {
        $score = $this->score('{"mods":[{"acronym":"DR"}],"droid_statistics":{}}', 0, 1);
        $score->setRelation('build', (new Build())->setRawAttributes([
            'stream_id' => TomYumLazerBuilds::STREAMS['lazer_next'],
            'version' => '2026.1210.2-next',
        ]));
        $this->assertSame(['name' => 'TumThai!Next', 'build' => '2026.1210.2-next'], TomYumScoreClient::forScore($score));
    }

    public function testMorasoomaBuildComesFromThisPlayOnly(): void
    {
        $db = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $db->statement('CREATE TABLE tomyum_score_provenance (
            score_id INTEGER, score_source TEXT, user_id INTEGER, client_family TEXT, ac_snapshot_json TEXT
        )');
        $score = $this->createPartialMock(Score::class, ['getConnection']);
        $score->expects($this->atLeastOnce())->method('getConnection')->willReturn($db);
        $score->setRawAttributes(['id' => 42, 'user_id' => 7, 'legacy_score_id' => null, 'build_id' => 0, 'ruleset_id' => 0, 'data' => '{}'], true);
        $rows = $db->table('tomyum_score_provenance');
        $row = [
            'score_id' => 42, 'score_source' => 'lazer', 'user_id' => 7, 'client_family' => 'partner:morasooma',
            'ac_snapshot_json' => json_encode(['env' => 'platform=windows;client=Morasooma 2026.1227.0;extra=private']),
        ];
        $rows->insert([
            ['score_id' => 41] + $row,
            ['score_source' => 'stable'] + $row,
            ['user_id' => 8] + $row,
            ['client_family' => 'lazer-other'] + $row,
        ]);
        $this->assertSame(['name' => 'Lazer', 'build' => null], TomYumScoreClient::forScore($score));

        $rows->insert($row);
        $this->assertSame(['name' => 'Morasooma', 'build' => '2026.1227.0'], TomYumScoreClient::forScore($score));
        $rows->update(['ac_snapshot_json' => '{"env":"client=Morasooma 2026.1223.2-somtum"}']);
        $this->assertSame(['name' => 'Morasooma', 'build' => '2026.1223.2-somtum'], TomYumScoreClient::forScore($score));

        foreach ([null, 'broken', '{"env":null}', '{"env":"client=Morasooma 2026.1227.0 extra=private"}'] as $snapshot) {
            $rows->update(['ac_snapshot_json' => $snapshot]);
            $this->assertSame(['name' => 'Morasooma', 'build' => null], TomYumScoreClient::forScore($score));
        }
    }
}
