<?php

namespace BlaxSoftware\LaravelWebSockets\Test;

use BlaxSoftware\LaravelWebSockets\Services\WebsocketService;
use BlaxSoftware\LaravelWebSockets\Test\Commands\RunsConsoleCommands;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\ManualLoop;

/**
 * The parts that share state through the cache, on Redis as in production.
 */
class RedisCacheStoreTest extends TestCase
{
    use RunsConsoleCommands;

    public function setUp(): void
    {
        parent::setUp();

        $this->requireRedis();

        // A prefix of its own: the Redis may hold other data.
        config([
            'cache.default' => 'redis',
            'cache.prefix' => 'lws-test-' . bin2hex(random_bytes(4)),
            'cache.stores.redis.connection' => 'default',
            'cache.stores.redis.lock_connection' => 'default',
        ]);
        cache()->forgetDriver('redis');
    }

    protected function tearDown(): void
    {
        if (config('cache.default') === 'redis') {
            WebsocketService::resetAllTracking();
            cache()->forget('blax:websockets:steer');
            cache()->forget('blax:websockets:restart');
        }

        parent::tearDown();
    }

    public function test_sockets_that_sign_in_from_several_processes_all_stay_listed()
    {
        $children = [];
        for ($user = 1; $user <= 4; $user++) {
            $children[] = $pid = pcntl_fork();
            if ($pid === 0) {
                app('redis')->purge('default');
                cache()->forgetDriver('redis');
                for ($socket = 1; $socket <= 5; $socket++) {
                    WebsocketService::setUserAuthed("{$user}.{$socket}", (object) ['id' => $user]);
                }
                posix_kill(getmypid(), SIGKILL);
            }
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $this->assertCount(20, WebsocketService::getAuthedUsers());
        $this->assertCount(5, WebsocketService::getUserSocketIds(3));
        $this->assertEquals((object) ['id' => 3], WebsocketService::getAuth('3.1'));
    }

    public function test_a_running_server_gets_its_signals_through_redis()
    {
        $loop = new ManualLoop;
        $stops = [];
        $loop->futureTick(function () use ($loop, &$stops) {
            $this->runCommand('websocket:steer', ['action' => 'restart']);
            $loop->advance(4);
            $stops[] = $loop->stops;
            $loop->advance(1);
            $stops[] = $loop->stops;
            $loop->stop();
        });

        $this->runCommand('websockets:serve', ['--loop' => $loop, '--host' => '127.0.0.1', '--port' => 0]);

        $this->assertSame([0, 1], $stops);
    }
}
