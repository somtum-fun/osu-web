<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\TomYumCustomRulesetScores;
use App\Models\Beatmap;
use App\Models\TomYumCustomRuleset;
use App\Models\User;
use App\Models\UserProfileCustomization;
use App\Singletons\UserCountByRuleset;
use App\Transformers\UserCompactTransformer;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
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
            'app' => [
                'url' => 'https://somtum.fun',
                'name' => 'somtum.fun',
            ],
            'database' => [
                'default' => 'mysql',
                'connections' => [
                    'default' => $sqlite,
                    'mysql' => $sqlite,
                ],
            ],
            'osu' => [
                'avatar' => [
                    'default' => 'https://somtum.fun/images/layout/avatar-guest.png',
                ],
                'legacy' => [
                    'shared_interop_secret' => 'test-secret',
                ],
                'server_url' => 'https://somtum.fun',
                'scores' => [
                    'tomyum_require_client' => false,
                    'tomyum_require_files' => false,
                ],
            ],
            'tomyum' => [
                'admin_url' => 'http://127.0.0.1:9999',
            ],
        ]);
        $GLOBALS['cfg'] = $config->all();

        $cache = new CacheRepository(new ArrayStore());

        $this->container->instance('app', $this->container);
        $this->container->instance('config', $config);
        $this->container->instance('cache', $cache);
        $this->container->instance('cache.store', $cache);
        $this->container->instance('events', $events);
        $defaultGroup = new \App\Models\Group(['id' => 2, 'identifier' => 'default', 'name' => 'Default', 'short_name' => '', 'colour' => null, 'has_listing' => false, 'has_playmodes' => false]);
        $adminGroup = new \App\Models\Group(['id' => 4, 'identifier' => 'admin', 'name' => 'Admin', 'short_name' => 'ADM', 'colour' => null, 'has_listing' => false, 'has_playmodes' => false]);
        $this->container->instance('groups', new class($defaultGroup, $adminGroup) {
            public function __construct(private \App\Models\Group $defaultGroup, private \App\Models\Group $adminGroup)
            {
            }

            public function byIdentifier(string $identifier): ?\App\Models\Group
            {
                return $identifier === 'admin' ? $this->adminGroup : $this->defaultGroup;
            }

            public function byId(mixed $id): ?\App\Models\Group
            {
                return $this->defaultGroup;
            }
        });
        $country = new \App\Models\Country(['acronym' => 'TH', 'name' => 'Thailand']);
        $this->container->instance('countries', new class($country) {
            public function __construct(private \App\Models\Country $country)
            {
            }

            public function byCode(string $code): ?\App\Models\Country
            {
                return $this->country;
            }
        });
        $defaultPreset = new \App\Models\UserCoverPreset();
        $this->container->instance('user-cover-presets', new class($defaultPreset) {
            public function __construct(private \App\Models\UserCoverPreset $defaultPreset)
            {
            }

            public function defaultForUser(User $user): \App\Models\UserCoverPreset
            {
                return $this->defaultPreset;
            }

            public function find(mixed $id): ?\App\Models\UserCoverPreset
            {
                return null;
            }
        });
        $this->container->instance('request', \Illuminate\Http\Request::create('/'));
        $this->container->singleton(HttpFactory::class, fn () => new HttpFactory());
        $authGuard = new class {
            public function user()
            {
                return null;
            }
        };
        $authFactory = new class($authGuard) implements \Illuminate\Contracts\Auth\Factory {
            public function __construct(private object $guard)
            {
            }

            public function guard($name = null)
            {
                return $this->guard;
            }

            public function shouldUse($name): void
            {
            }

            public function user()
            {
                return null;
            }
        };
        $this->container->instance('auth', $authFactory);
        $this->container->instance(\Illuminate\Contracts\Auth\Factory::class, $authFactory);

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
        foreach ([
            'DB' => \Illuminate\Support\Facades\DB::class,
            'Cache' => \Illuminate\Support\Facades\Cache::class,
            'Schema' => \Illuminate\Support\Facades\Schema::class,
            'Http' => \Illuminate\Support\Facades\Http::class,
            'Request' => \Illuminate\Support\Facades\Request::class,
            'Auth' => \Illuminate\Support\Facades\Auth::class,
        ] as $alias => $target) {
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
                $table->float('rank_score')->default(0);
            });
        }
        $schema->create('osu_counts', function (Blueprint $table) {
            $table->string('name', 64)->primary();
            $table->unsignedBigInteger('count')->default(0);
        });
        $schema->create('osu_countries', function (Blueprint $table) {
            $table->string('acronym', 2)->primary();
            $table->string('name', 64);
        });
        $schema->create('teams', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 64);
            $table->string('short_name', 16);
            $table->string('flag_url', 255)->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
        $schema->create('team_members', function (Blueprint $table) {
            $table->unsignedInteger('team_id');
            $table->unsignedInteger('user_id');
        });
        $schema->create('osu_user_achievements', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('achievement_id');
        });
        $schema->create('phpbb_users', function (Blueprint $table) {
            $table->increments('user_id');
            $table->string('username', 64);
            $table->unsignedTinyInteger('user_warnings')->default(0);
            $table->unsignedTinyInteger('user_type')->default(0);
            $table->string('country_acronym', 2)->default('TH');
            $table->unsignedTinyInteger('osu_playmode')->default(0);
            $table->string('user_avatar', 255)->default('');
            $table->unsignedTinyInteger('user_avatar_type')->default(0);
            $table->string('user_colour', 16)->default('');
            $table->boolean('user_rank')->default(false);
            $table->unsignedInteger('team_id')->nullable();
            $table->dateTime('user_lastvisit')->nullable();
            $table->integer('user_style')->nullable();
            $table->string('cover_url', 255)->nullable();
            $table->unsignedInteger('user_regdate')->default(0);
            $table->boolean('is_bot')->default(false);
            $table->boolean('pm_notify')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamp('deleted_at')->nullable();
        });
        $schema->create('osu_beatmaps', function (Blueprint $table) {
            $table->increments('beatmap_id');
            $table->unsignedInteger('beatmapset_id')->default(1);
            $table->tinyInteger('approved')->default(1);
            $table->unsignedTinyInteger('playmode')->default(0);
            $table->string('checksum', 32)->nullable();
            $table->string('version', 64)->default('Normal');
            $table->float('difficultyrating')->default(5.0);
            $table->unsignedInteger('total_length')->default(120);
            $table->timestamp('deleted_at')->nullable();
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
            $table->unsignedBigInteger('legacy_total_score')->nullable();
            $table->unsignedBigInteger('legacy_score_id')->nullable();
            $table->unsignedInteger('build_id')->nullable();
            $table->float('pp')->nullable();
            $table->float('accuracy')->default(1.0);
            $table->string('rank', 4)->default('X');
            $table->unsignedInteger('max_combo')->default(100);
            $table->text('data')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->boolean('has_replay')->default(false);
            $table->unsignedBigInteger('replay_size')->default(0);
            $table->unsignedTinyInteger('type')->default(1);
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

    public function testUserCountByRulesetSelfHealsOnCacheMissAndFallsBackWhenCountryStatsEmpty(): void
    {
        $db = $this->capsule->getConnection('mysql');
        // osu has country_statistics rows; taiko has none, so it falls back to rank_score > 0 rows.
        $db->table('country_statistics')->insert([
            ['country_code' => 'TH', 'mode' => 0, 'user_count' => 12],
            ['country_code' => 'US', 'mode' => 0, 'user_count' => 8],
        ]);
        $db->table('osu_user_stats')->insert([
            ['user_id' => 1, 'rank_score' => 500],
            ['user_id' => 2, 'rank_score' => 0],
            ['user_id' => 3, 'rank_score' => 100],
        ]);
        $db->table('osu_user_stats_taiko')->insert([
            ['user_id' => 1, 'rank_score' => 300],
            ['user_id' => 2, 'rank_score' => 0],
            ['user_id' => 3, 'rank_score' => 150],
        ]);
        $db->table('osu_counts')->insert(['name' => 'usercount', 'count' => 42]);

        $this->assertNull(Cache::get('user_count_by_ruleset'));

        $singleton = new UserCountByRuleset();
        $this->assertSame(20, $singleton->get(true, 'osu'));
        $this->assertSame(2, $singleton->get(true, 'taiko'));
        $this->assertSame(0, $singleton->get(true, 'fruits'));
        $this->assertSame(42, $singleton->get(false, null));

        $cached = Cache::get('user_count_by_ruleset');
        $this->assertIsArray($cached);
        $this->assertSame(20, $cached['active']['osu']);
        $this->assertSame(2, $cached['active']['taiko']);
        $this->assertSame(42, $cached['all']['_all']);
    }

    public function testUserCompactTransformerIncludeCardStatisticsUsesDefaultVariant(): void
    {
        $db = $this->capsule->getConnection('mysql');
        $db->table('phpbb_users')->insert([
            'user_id' => 7,
            'username' => 'RelaxMain',
            'country_acronym' => 'TH',
            'osu_playmode' => 0,
        ]);
        $db->table('osu_user_achievements')->insert([
            ['user_id' => 7, 'achievement_id' => 1],
            ['user_id' => 7, 'achievement_id' => 2],
            ['user_id' => 7, 'achievement_id' => 3],
        ]);

        Http::fake([
            'http://127.0.0.1:9999/_admin/users/7/stats/4*' => Http::response([
                'pp' => 4321.5,
                'global_rank' => 2,
                'global_rank_percent' => 0.05,
                'country_rank' => 1,
                'play_time' => 900,
                'level' => ['current' => 40, 'progress' => 25],
                'grade_counts' => ['ss' => 1, 'ssh' => 0, 's' => 2, 'sh' => 0, 'a' => 0],
                'rank_history' => [2, 2],
                'rank_highest' => ['rank' => 1, 'updated_at' => '2026-12-01T00:00:00Z'],
            ], 200),
        ]);

        $user = User::findOrFail(7);
        $customization = new UserProfileCustomization();
        $customization->tomyum_default_variant = 'osurx';
        $user->setRelation('userProfileCustomization', $customization);

        $card = (new UserCompactTransformer())->includeCardStatistics($user)->getData();

        $this->assertSame(4321.5, $card['pp']);
        $this->assertSame(2, $card['global_rank']);
        $this->assertEqualsWithDelta(0.05, $card['global_rank_percent'], 1e-9);
        $this->assertSame(1, $card['country_rank']);
        $this->assertSame(3, $card['medal_count']);
        $this->assertSame('osurx', $card['ruleset']);
        $this->assertArrayNotHasKey('rank_history', $card);
        $this->assertArrayNotHasKey('rank_highest', $card);

        // When default variant is unset, falls back to vanilla playmode statistics.
        $customization->tomyum_default_variant = null;
        $fallbackCard = (new UserCompactTransformer())->includeCardStatistics($user)->getData();
        $this->assertSame('osu', $fallbackCard['ruleset']);
    }

    public function testCustomRulesetProfileStatisticsAndApiRankingsIncludeGlobalRankPercent(): void
    {
        $db = $this->capsule->getConnection('mysql');
        $db->table('osu_counts')->insert(['name' => 'last_processed_score_id', 'count' => 1000]);
        $db->table('osu_countries')->insert(['acronym' => 'TH', 'name' => 'Thailand']);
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

        $db->table('phpbb_users')->insert([
            'user_id' => 11,
            'username' => 'UnrankedPlayer',
            'user_warnings' => 0,
            'user_type' => 0,
            'country_acronym' => 'TH',
        ]);

        $first = User::findOrFail(1);
        $standingFirst = TomYumCustomRulesetScores::standing($ruleset, $first);
        $this->assertSame(1, $standingFirst['global_rank']);
        $this->assertSame(10, $standingFirst['total_ranked']);

        $statsFirst = TomYumCustomRulesetScores::profileStatistics($first, $ruleset, ['global_rank_percent' => 0.99]);
        $this->assertSame(1, $statsFirst['global_rank']);
        $this->assertTrue($statsFirst['is_ranked']);
        $this->assertEqualsWithDelta(0.1, $statsFirst['global_rank_percent'], 1e-9);

        $fifth = User::findOrFail(5);
        $statsFifth = TomYumCustomRulesetScores::profileStatistics($fifth, $ruleset, ['global_rank_percent' => null]);
        $this->assertSame(5, $statsFifth['global_rank']);
        $this->assertEqualsWithDelta(0.5, $statsFifth['global_rank_percent'], 1e-9);

        $unranked = User::findOrFail(11);
        $statsUnranked = TomYumCustomRulesetScores::profileStatistics($unranked, $ruleset, ['global_rank_percent' => 0.42]);
        $this->assertNull($statsUnranked['global_rank']);
        $this->assertFalse($statsUnranked['is_ranked']);
        $this->assertNull($statsUnranked['global_rank_percent']);

        // apiRankings() also includes global_rank_percent for every ranked player.
        $api = TomYumCustomRulesetScores::apiRankings($ruleset, null, 1);
        $this->assertSame(10, $api['total']);
        $this->assertSame(1, $api['ranking'][0]['global_rank']);
        $this->assertEqualsWithDelta(0.1, $api['ranking'][0]['global_rank_percent'], 1e-9);
        $this->assertSame(5, $api['ranking'][4]['global_rank']);
        $this->assertEqualsWithDelta(0.5, $api['ranking'][4]['global_rank_percent'], 1e-9);
    }

    public function testCustomRulesetBeatmapLeaderboardSupportsSortByPpAndScore(): void
    {
        $db = $this->capsule->getConnection('mysql');
        $db->table('osu_counts')->insert(['name' => 'last_processed_score_id', 'count' => 1000]);
        $db->table('osu_countries')->insert(['acronym' => 'TH', 'name' => 'Thailand']);
        $db->table('osu_beatmaps')->insert([
            'beatmap_id' => 700,
            'beatmapset_id' => 70,
            'approved' => 1,
            'playmode' => 0,
        ]);
        $db->table('phpbb_users')->insert([
            ['user_id' => 1, 'username' => 'HighScore', 'country_acronym' => 'TH'],
            ['user_id' => 2, 'username' => 'HighPp', 'country_acronym' => 'TH'],
        ]);
        // Player 1: higher total_score, lower pp. Player 2: two plays — higher-pp play has lower score.
        $db->table('scores')->insert([
            [
                'id' => 101,
                'user_id' => 1,
                'ruleset_id' => 1002,
                'beatmap_id' => 700,
                'total_score' => 950_000,
                'pp' => 200.0,
                'data' => json_encode(['mods' => []]),
                'ended_at' => '2026-12-06 10:00:00',
            ],
            [
                'id' => 102,
                'user_id' => 2,
                'ruleset_id' => 1002,
                'beatmap_id' => 700,
                'total_score' => 900_000,
                'pp' => 150.0,
                'data' => json_encode(['mods' => []]),
                'ended_at' => '2026-12-06 10:01:00',
            ],
            [
                'id' => 103,
                'user_id' => 2,
                'ruleset_id' => 1002,
                'beatmap_id' => 700,
                'total_score' => 850_000,
                'pp' => 350.0,
                'data' => json_encode(['mods' => []]),
                'ended_at' => '2026-12-06 10:02:00',
            ],
        ]);

        $beatmap = Beatmap::findOrFail(700);
        $ppRuleset = new TomYumCustomRuleset();
        $ppRuleset->id = 1002;
        $ppRuleset->ranking = 'pp';

        // Sort by score: Player 1 (#1, 950k) beats Player 2's score #102 (900k).
        $byScore = TomYumCustomRulesetScores::beatmapLeaderboard($beatmap, $ppRuleset, 'global', [], [], 'vanilla', 'score');
        $this->assertSame([101, 102], array_column($byScore['scores'], 'id'));

        // Sort by pp: Player 2's pp play #103 (350pp) beats Player 1's #101 (200pp).
        $byPp = TomYumCustomRulesetScores::beatmapLeaderboard($beatmap, $ppRuleset, 'global', [], [], 'vanilla', 'pp');
        $this->assertSame([103, 101], array_column($byPp['scores'], 'id'));

        // Score-ranked ruleset ignores sort=pp and stays ordered by score.
        $scoreRuleset = new TomYumCustomRuleset();
        $scoreRuleset->id = 1002;
        $scoreRuleset->ranking = 'score';
        $forcedScore = TomYumCustomRulesetScores::beatmapLeaderboard($beatmap, $scoreRuleset, 'global', [], [], 'vanilla', 'pp');
        $this->assertSame([101, 102], array_column($forcedScore['scores'], 'id'));
    }
}
