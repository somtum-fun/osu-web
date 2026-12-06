<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\TomYumCustomRulesetScores;
use App\Models\TomYumCustomRuleset;
use App\Models\User;
use App\Singletons\UserCountByRuleset;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class TomYumRankingsAndUserCountTest extends TestCase
{
    private Container $container;

    private Capsule $capsule;

    private string $sqlitePath = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->container = new Container();
        $events = new Dispatcher($this->container);

        $this->sqlitePath = tempnam(sys_get_temp_dir(), 'tomyum_rank_test_');
        $sqlite = [
            'driver' => 'sqlite',
            'database' => $this->sqlitePath,
            'prefix' => '',
        ];
        $config = new ConfigRepository([
            'database' => [
                'default' => 'mysql',
                'connections' => [
                    'default' => $sqlite,
                    'mysql' => $sqlite,
                ],
            ],
        ]);
        $GLOBALS['cfg'] = $config->all();

        $cache = new CacheRepository(new ArrayStore());

        $this->container->instance('app', $this->container);
        $this->container->instance('config', $config);
        $this->container->instance('cache', $cache);
        $this->container->instance('cache.store', $cache);
        $this->container->instance('events', $events);

        $this->capsule = new Capsule($this->container);
        $this->capsule->getDatabaseManager()->extend('sqlite', function (array $cfg, string $name) {
            $useModernSqlite = class_exists(\Pdo\Sqlite::class);
            $pdo = $useModernSqlite
                ? \Pdo\Sqlite::connect('sqlite:'.$cfg['database'])
                : new \PDO('sqlite:'.$cfg['database']);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $register = static function (string $fn, callable $cb, int $argc) use ($pdo, $useModernSqlite): void {
                if ($useModernSqlite) {
                    $pdo->createFunction($fn, $cb, $argc);
                } else {
                    $pdo->sqliteCreateFunction($fn, $cb, $argc);
                }
            };
            $register('POW', static fn ($base, $exp) => $base === null ? null : ((float) $base) ** ((float) $exp), 2);
            $register('JSON_ARRAY', static fn () => '[]', 0);
            $register('JSON_EXTRACT', static function (?string $json, string $path): ?string {
                if ($json === null) {
                    return null;
                }
                $decoded = json_decode($json, true);
                if ($path === '$.mods[*].acronym' && is_array($decoded['mods'] ?? null)) {
                    return json_encode(array_values(array_filter(array_map(static fn ($m) => $m['acronym'] ?? null, $decoded['mods']))));
                }

                return null;
            }, 2);
            $register('JSON_CONTAINS', static function (?string $target, ?string $candidate): int {
                $arr = json_decode($target ?? '[]', true);
                $needle = json_decode($candidate ?? 'null', true);

                return is_array($arr) && in_array($needle, $arr, true) ? 1 : 0;
            }, 2);
            $register('TIMESTAMPDIFF', static function ($unit, $from, $to): int {
                if ($from === null || $to === null) {
                    return 0;
                }

                return (int) (strtotime((string) $to) - strtotime((string) $from));
            }, 3);
            $register('LEAST', static fn (...$args) => min($args), -1);
            $register('GREATEST', static fn (...$args) => max($args), -1);

            return new class($pdo, $cfg['database'], $cfg['prefix'] ?? '', $cfg) extends SQLiteConnection {
                public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
                {
                    $query = str_replace(
                        ['AS SIGNED', 'TIMESTAMPDIFF(SECOND,'],
                        ['AS INTEGER', "TIMESTAMPDIFF('SECOND',"],
                        $query,
                    );

                    return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
                }
            };
        });
        $this->capsule->addConnection($sqlite, 'default');
        $this->capsule->addConnection($sqlite, 'mysql');
        $this->capsule->setEventDispatcher($events);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $this->container->instance('db', $this->capsule->getDatabaseManager());
        $this->container->instance('db.schema', $this->capsule->schema('mysql'));
        $this->container->singleton(\Faker\Generator::class, fn () => \Faker\Factory::create());

        require_once __DIR__.'/../../app/helpers.php';
        foreach (['DB' => \Illuminate\Support\Facades\DB::class, 'Cache' => \Illuminate\Support\Facades\Cache::class, 'Schema' => \Illuminate\Support\Facades\Schema::class] as $alias => $target) {
            if (!class_exists($alias, false)) {
                class_alias($target, $alias);
            }
        }

        Container::setInstance($this->container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->container);

        $schema = $this->capsule->schema('mysql');
        $schema->create('country_statistics', function (Blueprint $table) {
            $table->increments('id');
            $table->string('country_code', 2);
            $table->unsignedTinyInteger('mode');
            $table->unsignedInteger('user_count')->default(0);
        });
        foreach (['osu_user_stats', 'osu_user_stats_taiko', 'osu_user_stats_fruits', 'osu_user_stats_mania'] as $tbl) {
            $schema->create($tbl, function (Blueprint $table) {
                $table->unsignedInteger('user_id')->primary();
            });
        }
        $schema->create('osu_counts', function (Blueprint $table) {
            $table->string('name', 64)->primary();
            $table->unsignedBigInteger('count')->default(0);
        });
        $schema->create('phpbb_users', function (Blueprint $table) {
            $table->increments('user_id');
            $table->string('username', 64);
            $table->unsignedTinyInteger('user_warnings')->default(0);
            $table->unsignedTinyInteger('user_type')->default(0);
            $table->string('country_acronym', 2)->default('TH');
        });
        $schema->create('scores', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('ruleset_id');
            $table->unsignedInteger('beatmap_id');
            $table->boolean('passed')->default(true);
            $table->boolean('preserve')->default(true);
            $table->boolean('ranked')->default(true);
            $table->unsignedBigInteger('total_score')->default(0);
            $table->float('pp')->nullable();
            $table->float('accuracy')->default(1.0);
            $table->string('rank', 4)->default('X');
            $table->unsignedInteger('max_combo')->default(100);
            $table->text('data')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        if ($this->sqlitePath !== '' && file_exists($this->sqlitePath)) {
            @unlink($this->sqlitePath);
        }

        parent::tearDown();
    }

    public function testUserCountByRulesetSelfHealsOnCacheMiss(): void
    {
        $db = $this->capsule->getConnection('mysql');
        $db->table('country_statistics')->insert([
            ['country_code' => 'TH', 'mode' => 0, 'user_count' => 12],
            ['country_code' => 'US', 'mode' => 0, 'user_count' => 8],
            ['country_code' => 'TH', 'mode' => 1, 'user_count' => 5],
        ]);
        $db->table('osu_user_stats')->insert([['user_id' => 1], ['user_id' => 2], ['user_id' => 3]]);
        $db->table('osu_user_stats_taiko')->insert([['user_id' => 1]]);
        $db->table('osu_counts')->insert(['name' => 'usercount', 'count' => 42]);

        // Empty cache before calling get().
        $this->assertNull(Cache::get('user_count_by_ruleset'));

        $singleton = new UserCountByRuleset();
        $this->assertSame(20, $singleton->get(true, 'osu'));
        $this->assertSame(5, $singleton->get(true, 'taiko'));
        $this->assertSame(42, $singleton->get(false, null));

        // Cache was populated by get() so subsequent callers also see it.
        $cached = Cache::get('user_count_by_ruleset');
        $this->assertIsArray($cached);
        $this->assertSame(20, $cached['active']['osu']);
        $this->assertSame(42, $cached['all']['_all']);
    }

    public function testCustomRulesetProfileStatisticsIncludesGlobalRankPercent(): void
    {
        $db = $this->capsule->getConnection('mysql');
        $ruleset = new TomYumCustomRuleset();
        $ruleset->id = 1001;
        $ruleset->ranking = 'pp';

        for ($i = 1; $i <= 10; $i++) {
            $db->table('phpbb_users')->insert([
                'user_id' => $i,
                'username' => "Player{$i}",
                'user_warnings' => 0,
                'user_type' => 0,
                'country_acronym' => 'TH',
            ]);
            $db->table('scores')->insert([
                'user_id' => $i,
                'ruleset_id' => 1001,
                'beatmap_id' => 500,
                'passed' => 1,
                'preserve' => 1,
                'ranked' => 1,
                'total_score' => 1_000_000 - $i * 1000,
                'pp' => 1000.0 - $i * 10.0,
                'accuracy' => 0.99,
                'rank' => 'S',
                'max_combo' => 300,
                'data' => json_encode(['mods' => []]),
                'started_at' => '2026-12-06 10:00:00',
                'ended_at' => '2026-12-06 10:02:00',
            ]);
        }

        // Player 11 has no scores in the custom ruleset (unranked).
        $db->table('phpbb_users')->insert([
            'user_id' => 11,
            'username' => 'UnrankedPlayer',
            'user_warnings' => 0,
            'user_type' => 0,
            'country_acronym' => 'TH',
        ]);

        $first = new User();
        $first->user_id = 1;
        $first->country_acronym = 'TH';
        $standingFirst = TomYumCustomRulesetScores::standing($ruleset, $first);
        $this->assertSame(1, $standingFirst['global_rank']);
        $this->assertSame(10, $standingFirst['total_ranked']);

        $statsFirst = TomYumCustomRulesetScores::profileStatistics($first, $ruleset, ['global_rank_percent' => 0.99]);
        $this->assertSame(1, $statsFirst['global_rank']);
        $this->assertTrue($statsFirst['is_ranked']);
        $this->assertEqualsWithDelta(0.1, $statsFirst['global_rank_percent'], 1e-9);

        $fifth = new User();
        $fifth->user_id = 5;
        $fifth->country_acronym = 'TH';
        $statsFifth = TomYumCustomRulesetScores::profileStatistics($fifth, $ruleset, ['global_rank_percent' => null]);
        $this->assertSame(5, $statsFifth['global_rank']);
        $this->assertEqualsWithDelta(0.5, $statsFifth['global_rank_percent'], 1e-9);

        $unranked = new User();
        $unranked->user_id = 11;
        $unranked->country_acronym = 'TH';
        $statsUnranked = TomYumCustomRulesetScores::profileStatistics($unranked, $ruleset, ['global_rank_percent' => 0.42]);
        $this->assertNull($statsUnranked['global_rank']);
        $this->assertFalse($statsUnranked['is_ranked']);
        $this->assertNull($statsUnranked['global_rank_percent']);
    }
}
