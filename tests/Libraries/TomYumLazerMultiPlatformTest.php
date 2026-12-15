<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace Tests\Libraries;

use App\Console\Commands\TomYumChangelogOnline;
use App\Http\Controllers\Panel\AdminController;
use App\Libraries\TomYumLazerBuilds;
use App\Libraries\TomYumLazerFiles;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class TomYumLazerMultiPlatformTest extends TestCase
{
    private Container $container;

    private Capsule $capsule;

    private string $sqlitePath = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->container = new Container();
        $events = new Dispatcher($this->container);

        $this->sqlitePath = tempnam(sys_get_temp_dir(), 'tomyum_test_');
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
            'osu' => [
                'client' => ['default_build_id' => 0],
                'scores' => [
                    'tomyum_require_client' => false,
                    'tomyum_require_files' => false,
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
        $schema->create('osu_builds', function (Blueprint $table) {
            $table->increments('build_id');
            $table->unsignedSmallInteger('stream_id')->nullable();
            $table->string('version', 64)->nullable();
            $table->binary('hash', 16)->nullable();
            $table->binary('last_hash', 16)->nullable();
            $table->dateTime('date')->nullable();
            $table->boolean('private')->default(false);
            $table->boolean('allow_bancho')->default(true);
            $table->boolean('allow_ranking')->default(true);
            $table->boolean('allow_performance')->default(true);
            $table->unsignedInteger('users')->default(0);
        });
        $schema->create('score_tokens', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('build_id')->default(0);
            $table->dateTime('created_at')->nullable();
        });

        $createFilesMigration = require __DIR__.'/../../database/migrations/2026_12_02_000001_create_tomyum_lazer_build_files.php';
        $createFilesMigration->up();
        $addVersionHashMigration = require __DIR__.'/../../database/migrations/2026_12_06_000001_add_version_hash_to_tomyum_lazer_build_files.php';
        $addVersionHashMigration->up();
    }

    protected function tearDown(): void
    {
        if (isset($this->capsule)) {
            $this->capsule->getDatabaseManager()->disconnect('default');
            $this->capsule->getDatabaseManager()->disconnect('mysql');
        }
        if ($this->sqlitePath !== '' && file_exists($this->sqlitePath)) {
            @unlink($this->sqlitePath);
        }
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testVersionHashesFromManifestFiltersPlatformsAndInvalidMd5(): void
    {
        $parsed = TomYumLazerFiles::versionHashesFromManifest([
            'version_hashes' => [
                'windows_x64' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
                'linux_x64' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
                'ios_arm64' => 'DDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDD',
                'linux_arm64' => 'not-an-md5',
                'unknown_platform' => 'cccccccccccccccccccccccccccccccc',
            ],
        ]);

        $this->assertSame([
            'windows_x64' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'linux_x64' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            'ios_arm64' => 'dddddddddddddddddddddddddddddddd',
        ], $parsed);
    }

    public function testRegisterAndLookupTrackPerPlatformVersionHashes(): void
    {
        $manifest = [
            'lazer' => [
                'version' => '2026.1206.1',
                'date' => '2026-12-06T00:00:00Z',
                'version_hash' => '11111111111111111111111111111111',
                'version_hash_macos' => '22222222222222222222222222222222',
                'version_hashes' => [
                    'windows_x64' => '11111111111111111111111111111111',
                    'linux_x64' => '33333333333333333333333333333333',
                    'linux_arm64' => '44444444444444444444444444444444',
                    'macos_arm64' => '22222222222222222222222222222222',
                    'macos_x64' => '55555555555555555555555555555555',
                ],
                'files_hashes' => [
                    'windows_x64' => str_repeat('a', 64),
                    'linux_x64' => str_repeat('b', 64),
                ],
            ],
            'lazer_next' => [
                'version' => '2026.1206.1-next',
                'date' => '2026-12-06T00:00:00Z',
                'version_hash' => '66666666666666666666666666666666',
                'version_hashes' => [
                    'windows_x64' => '66666666666666666666666666666666',
                    'linux_x64' => '77777777777777777777777777777777',
                ],
                'files_hashes' => [
                    'windows_x64' => str_repeat('c', 64),
                    'linux_x64' => str_repeat('d', 64),
                ],
            ],
        ];

        TomYumLazerBuilds::register($manifest);

        $linuxNext = TomYumLazerBuilds::lookup('77777777777777777777777777777777');
        $this->assertSame('lazer_next', $linuxNext['stream']);
        $this->assertSame('2026.1206.1-next', $linuxNext['version']);
        $this->assertSame('current', $linuxNext['status']);

        $macIntel = TomYumLazerBuilds::lookup('55555555555555555555555555555555');
        $this->assertSame('lazer', $macIntel['stream']);
        $this->assertSame('2026.1206.1', $macIntel['version']);

        // Updating version_hash without resending files_hashes updates existing rows cleanly.
        TomYumLazerFiles::record($linuxNext['build_id'], [], [
            'linux_x64' => '88888888888888888888888888888888',
        ]);
        \Cache::forget('tomyum_lazer_builds:v1');
        $this->assertSame('lazer_next', TomYumLazerBuilds::lookup('88888888888888888888888888888888')['stream']);

        $overview = TomYumLazerBuilds::overview();
        $this->assertSame('88888888888888888888888888888888', $overview['streams']['lazer_next'][0]['version_hashes']['linux_x64']);
        $this->assertSame(md5('2026.1206.1-iOS'), $overview['streams']['lazer'][0]['ios_hash']);

        // iOS stand-in hash is matched by lookup() and accepted by TomYumLazerFiles::status() without files_hash.
        $iosFallback = md5('2026.1206.1-iOS');
        $this->assertSame('lazer', TomYumLazerBuilds::lookup($iosFallback)['stream']);
        $this->assertSame('ios', TomYumLazerFiles::status($iosFallback, null));

        // Packed ios_arm64 version_hash (with null files_hash) is also recognized as 'ios' when files_hash is empty.
        TomYumLazerFiles::record($macIntel['build_id'], [], [
            'ios_arm64' => 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',
        ]);
        \Cache::forget('tomyum_lazer_builds:v1');
        $this->assertSame('lazer', TomYumLazerBuilds::lookup('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee')['stream']);
        $this->assertSame('ios', TomYumLazerFiles::status('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', null));
        $this->assertSame('changed', TomYumLazerFiles::status('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', str_repeat('f', 64)));

        // If ios_arm64 does record a files_hash, normal ok/changed/missing checking applies.
        TomYumLazerFiles::record($macIntel['build_id'], [
            'ios_arm64' => str_repeat('e', 64),
        ], [
            'ios_arm64' => 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee',
        ]);
        $this->assertSame('ok', TomYumLazerFiles::status('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', str_repeat('e', 64)));
        $this->assertSame('changed', TomYumLazerFiles::status('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', str_repeat('9', 64)));
        $this->assertSame('missing', TomYumLazerFiles::status('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', null));
    }

    public function testChangelogOnlineCountsMultiPlatformPresenceAndIgnoresUnknown(): void
    {
        $manifest = [
            'lazer' => [
                'version' => '2026.1206.1',
                'version_hash' => '11111111111111111111111111111111',
                'version_hashes' => [
                    'windows_x64' => '11111111111111111111111111111111',
                    'linux_x64' => '33333333333333333333333333333333',
                ],
                'files_hashes' => [
                    'windows_x64' => str_repeat('a', 64),
                    'linux_x64' => str_repeat('b', 64),
                ],
            ],
            'lazer_next' => [
                'version' => '2026.1206.1-next',
                'version_hash' => '66666666666666666666666666666666',
                'version_hashes' => [
                    'windows_x64' => '66666666666666666666666666666666',
                    'linux_x64' => '77777777777777777777777777777777',
                ],
                'files_hashes' => [
                    'windows_x64' => str_repeat('c', 64),
                    'linux_x64' => str_repeat('d', 64),
                ],
            ],
        ];
        TomYumLazerBuilds::register($manifest);

        $command = new TomYumChangelogOnline();
        $lazerRef = new \ReflectionMethod($command, 'lazerHashes');
        $tachyonRef = new \ReflectionMethod($command, 'tachyonHashes');
        $lazerHashes = $lazerRef->invoke($command, $manifest);
        $tachyonHashes = $tachyonRef->invoke($command, $manifest);

        $this->assertArrayHasKey('33333333333333333333333333333333', $lazerHashes);
        $this->assertArrayHasKey(md5('2026.1206.1-Android'), $lazerHashes);
        $this->assertArrayHasKey(md5('2026.1206.1-iOS'), $lazerHashes);
        $this->assertArrayHasKey('77777777777777777777777777777777', $tachyonHashes);
        $this->assertArrayHasKey(md5('2026.1206.1-next-Android'), $tachyonHashes);
        $this->assertArrayHasKey(md5('2026.1206.1-next-iOS'), $tachyonHashes);

        $counted = TomYumChangelogOnline::classifyPresenceCounts([
            json_encode(['version_hash' => '77777777777777777777777777777777']), // Linux TumThai!Next
            json_encode(['version_hash' => md5('2026.1206.1-next-Android')]),     // Android TumThai!Next
            json_encode(['version_hash' => '33333333333333333333333333333333']), // Linux TumThai
            json_encode(['version_hash' => '99999999999999999999999999999999']), // unknown (must not dump into lazer)
            json_encode(['version_hash' => '']),
        ], $lazerHashes, $tachyonHashes);

        $this->assertSame(['lazer' => 1, 'tachyon' => 2], $counted);
    }

    public function testAdminTumthaiBuildsEnforcedFollowsConfig(): void
    {
        $captured = [];
        $responseFactory = new class($captured) implements \Illuminate\Contracts\Routing\ResponseFactory {
            private array $captured;

            public function __construct(array &$captured)
            {
                $this->captured = &$captured;
            }

            public function make($content = '', $status = 200, array $headers = [])
            {
                return new Response((string) $content, $status, $headers);
            }

            public function noContent($status = 204, array $headers = [])
            {
                return new Response('', $status, $headers);
            }

            public function view($view, $data = [], $status = 200, array $headers = [])
            {
                $this->captured[] = ['view' => $view, 'data' => $data, 'status' => $status, 'headers' => $headers];

                return new Response('ok', $status, $headers);
            }

            public function json($data = [], $status = 200, array $headers = [], $options = 0)
            {
                return new \Illuminate\Http\JsonResponse($data, $status, $headers, $options);
            }

            public function jsonp($callback, $data = [], $status = 200, array $headers = [], $options = 0)
            {
                return $this->json($data, $status, $headers, $options);
            }

            public function stream($callback, $status = 200, array $headers = [])
            {
                throw new \BadMethodCallException('Not implemented');
            }

            public function streamJson($data, $status = 200, $headers = [], $encodingOptions = 15)
            {
                throw new \BadMethodCallException('Not implemented');
            }

            public function streamDownload($callback, $name = null, array $headers = [], $disposition = 'attachment')
            {
                throw new \BadMethodCallException('Not implemented');
            }

            public function eventStream(\Closure $callback, array $headers = [], \Illuminate\Http\StreamedEvent|string|null $endStreamWith = '</stream>')
            {
                throw new \BadMethodCallException('Not implemented');
            }

            public function download($file, $name = null, array $headers = [], $disposition = 'attachment')
            {
                throw new \BadMethodCallException('Not implemented');
            }

            public function file($file, array $headers = [])
            {
                throw new \BadMethodCallException('Not implemented');
            }

            public function redirectTo($path, $status = 302, $headers = [], $secure = null)
            {
                throw new \BadMethodCallException('Not implemented');
            }

            public function redirectToRoute($route, $parameters = [], $status = 302, $headers = [])
            {
                throw new \BadMethodCallException('Not implemented');
            }

            public function redirectToAction($action, $parameters = [], $status = 302, $headers = [])
            {
                throw new \BadMethodCallException('Not implemented');
            }

            public function redirectGuest($path, $status = 302, $headers = [], $secure = null)
            {
                throw new \BadMethodCallException('Not implemented');
            }

            public function redirectToIntended($default = '/', $status = 302, $headers = [], $secure = null)
            {
                throw new \BadMethodCallException('Not implemented');
            }
        };
        $this->container->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, $responseFactory);
        $this->container->instance('Illuminate\Contracts\Routing\ResponseFactory', $responseFactory);

        $controller = (new \ReflectionClass(AdminController::class))->newInstanceWithoutConstructor();

        $this->container->make('config')->set('osu.scores.tomyum_require_client', false);
        $this->container->make('config')->set('osu.scores.tomyum_require_files', false);
        $controller->tumthaiBuilds();
        $this->assertFalse($captured[0]['data']['enforced']);

        $this->container->make('config')->set('osu.scores.tomyum_require_files', true);
        $controller->tumthaiBuilds();
        $this->assertTrue($captured[1]['data']['enforced']);

        $this->container->make('config')->set('osu.scores.tomyum_require_files', false);
        $this->container->make('config')->set('osu.scores.tomyum_require_client', true);
        $controller->tumthaiBuilds();
        $this->assertTrue($captured[2]['data']['enforced']);

        // Custom ruleset modsRanked unranks RX with perfect_timing: true while keeping default RX ranked.
        $this->assertTrue(\App\Libraries\TomYumCustomRulesets::modsRanked([['acronym' => 'RX']]));
        $this->assertTrue(\App\Libraries\TomYumCustomRulesets::modsRanked([['acronym' => 'RX', 'settings' => ['perfect_timing' => false]]]));
        $this->assertFalse(\App\Libraries\TomYumCustomRulesets::modsRanked([['acronym' => 'RX', 'settings' => ['perfect_timing' => true]]]));
        $this->assertFalse(\App\Models\Solo\Score::allModsRanked(15, [['acronym' => 'RX', 'settings' => ['perfect_timing' => true]]]));
    }
}
