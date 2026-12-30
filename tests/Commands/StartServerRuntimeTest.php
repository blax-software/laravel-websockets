<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Commands;

use BlaxSoftware\LaravelWebSockets\Broadcast\BroadcastSocketServer;
use BlaxSoftware\LaravelWebSockets\ChannelManagers\LocalChannelManager;
use BlaxSoftware\LaravelWebSockets\Console\Commands\StartServer;
use BlaxSoftware\LaravelWebSockets\Contracts\ChannelManager;
use BlaxSoftware\LaravelWebSockets\Server\ChildProcesses;
use BlaxSoftware\LaravelWebSockets\ServerFactory;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\ManualLoop;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\Message;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Websocket\ControllerResolver;
use BlaxSoftware\LaravelWebSockets\Websocket\EventRegistry;
use Evenement\EventEmitter;
use Illuminate\Cache\ArrayStore;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Ratchet\Server\IoServer;
use React\EventLoop\LoopInterface;
use React\Socket\ServerInterface;

/**
 * What websockets:serve does while it runs: a real server on a free port, with
 * a loop whose clock and signals the test drives.
 */
class StartServerRuntimeTest extends TestCase
{
    use RunsConsoleCommands;

    private const RESTART = 'blax:websockets:restart';

    private const STEER = 'blax:websockets:steer';

    private ManualLoop $serverLoop;

    public function setUp(): void
    {
        parent::setUp();

        $this->serverLoop = new ManualLoop;
        ChildProcesses::flush();
        $this->collectLogs();
        $this->travelTo(now()->startOfSecond());
    }

    protected function tearDown(): void
    {
        ChildProcesses::flush();
        ControllerResolver::clearCache();
        Str::createUuidsNormally();

        parent::tearDown();
    }

    /** Start the server, call $whileRunning on its loop, stop it, return the console output. */
    private function serve(callable $whileRunning, array $options = [], $command = 'websockets:serve'): string
    {
        $failure = null;
        $this->serverLoop->futureTick(function () use ($whileRunning, &$failure) {
            try {
                $whileRunning($this->serverLoop);
            } catch (\Throwable $e) {
                $failure = $e;
            }
            $this->serverLoop->futureTick(fn () => $this->serverLoop->stop());
        });

        $output = $this->runCommand($command, $options + [
            '--loop' => $this->serverLoop,
            '--host' => '127.0.0.1',
            '--port' => 0,
        ]);

        if ($failure) {
            throw $failure;
        }

        return $output;
    }

    /** A free port of 127.0.0.1 and the socket that takes it. */
    private function busyPort(): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');

        return [(int) Str::afterLast(stream_socket_get_name($socket, false), ':'), $socket];
    }

    private function forkChild(callable $code): int
    {
        $pid = pcntl_fork();

        if ($pid === 0) {
            ChildProcesses::restoreDefaultSignals();
            $code();
            posix_kill(getmypid(), SIGKILL);
        }

        return $pid;
    }

    // Restart signal

    public function test_a_restart_signal_stops_the_server_once()
    {
        $this->runCommand('websockets:restart');
        $this->travel(5)->seconds();

        $output = $this->serve(function (ManualLoop $loop) {
            $loop->advance(10);
            $this->assertSame(0, $loop->stops, 'The signal of the previous restart does not count.');

            $this->runCommand('websockets:restart');
            $loop->advance(10);
            $this->assertSame(1, $loop->stops);

            $loop->advance(10);
            $this->assertSame(1, $loop->stops);
        });

        $this->assertContains('info: Restart detected, triggering shutdown...', $this->logged);
        $this->assertContains('info: Triggering hard shutdown...', $this->logged);
    }

    public function test_the_first_restart_signal_ever_counts()
    {
        $this->serve(function (ManualLoop $loop) {
            $loop->advance(10);
            $this->assertSame(0, $loop->stops);

            $this->travel(5)->seconds();
            $this->runCommand('websockets:restart');
            $loop->advance(10);
            $this->assertSame(1, $loop->stops);
        });
    }

    public function test_a_soft_restart_closes_the_connections_first()
    {
        Cache::forever(self::RESTART, now()->getTimestamp() - 60); // the format of old versions

        $this->serve(function (ManualLoop $loop) {
            $connection = $this->newConnection();
            $handler = app('websockets.handler');
            $handler->onOpen($connection);
            $handler->onMessage($connection, new Message(['event' => 'websocket.subscribe', 'data' => ['channel' => 'chat']]));

            $this->runCommand('websockets:restart', ['--soft' => true]);
            $loop->advance(10);

            $connection->assertClosed();
            $this->assertFalse(app(ChannelManager::class)->acceptsNewConnections());
            $this->assertSame(0, $loop->stops, 'The handler gets a moment to clean up.');

            $loop->advance(1);
            $this->assertSame(1, $loop->stops);

            $loop->advance(10);
            $this->assertSame(1, $loop->stops, 'The deadline does not stop it a second time.');
        });
    }

    public function test_an_unreadable_cache_neither_stops_the_server_nor_restarts_it_later()
    {
        $store = new class extends ArrayStore {
            public bool $down = false;

            public function get($key)
            {
                return $this->down && str_starts_with($key, 'blax:websockets:') && $key !== 'blax:websockets:cache-probe'
                    ? throw new \RuntimeException('cache is down')
                    : parent::get($key);
            }
        };
        Cache::extend('flaky', fn () => Cache::repository($store));
        config(['cache.stores.flaky' => ['driver' => 'flaky']]);

        $store->forever(self::RESTART, ['time' => now()->getTimestamp() - 60, 'soft' => false]);
        $store->down = true;

        $this->serve(function (ManualLoop $loop) use ($store) {
            $loop->advance(10);
            $store->down = false;
            $loop->advance(10);

            $this->assertSame(0, $loop->stops);
        }, ['--cache-driver' => 'flaky']);

        $this->assertContains('warning: Unable to read websocket restart signal from cache store.', $this->logged);
        $this->assertContains('warning: Unable to read websocket steer signal from cache store.', $this->logged);
    }

    // Steering

    public function test_steering_restarts_the_server()
    {
        $this->serve(function (ManualLoop $loop) {
            $this->runCommand('websocket:steer', ['action' => 'restart']);
            $loop->advance(5);

            $this->assertSame(1, $loop->stops);
        });

        $this->assertContains('info: Triggering hard shutdown...', $this->logged);
    }

    public function test_steering_restarts_the_server_softly()
    {
        $this->serve(function (ManualLoop $loop) {
            $this->runCommand('websocket:steer', ['action' => 'restart:soft']);
            $loop->advance(5);
            $this->assertSame(0, $loop->stops);

            $loop->advance(1);
            $this->assertSame(1, $loop->stops);
        });

        $this->assertContains('info: Triggering soft shutdown...', $this->logged);
    }

    public function test_steering_cache_clear_finds_new_controllers_of_both_kinds()
    {
        $this->serve(function (ManualLoop $loop) {
            EventRegistry::setSearchPaths([]);
            $this->assertNull(EventRegistry::resolve('plain.alpha'));

            // A deploy adds a controller: the map built before does not know it.
            (new \ReflectionProperty(EventRegistry::class, 'searchPaths'))->setValue(null, [
                dirname(__DIR__) . '/Unit/Fixtures/Controllers' => 'BlaxSoftware\\LaravelWebSockets\\Test\\Unit\\Fixtures\\Controllers',
            ]);
            $this->assertNull(EventRegistry::resolve('plain.alpha'));

            ControllerResolver::clearCache();
            $this->runCommand('websocket:steer', ['action' => 'cache:clear']);
            $loop->advance(5);

            $this->assertNotNull(EventRegistry::resolve('plain.alpha'));
            $this->assertTrue(ControllerResolver::getStats()['scanned']);
            $this->assertSame(0, $loop->stops);
        });

        EventRegistry::setSearchPaths([]);
        $this->assertContains('info: Steer cache:clear executed', $this->logged);
    }

    public function test_an_unknown_steer_action_is_logged_and_ignored()
    {
        $this->serve(function (ManualLoop $loop) {
            Cache::forever(self::STEER, ['action' => 'explode', 'time' => 1]);
            $loop->advance(5);

            $this->assertSame(0, $loop->stops);
        });

        $this->assertContains('warning: Unknown steer action: explode', $this->logged);
    }

    // Signals and children

    /**
     * @dataProvider stopSignals
     */
    public function test_a_stop_signal_shuts_down(int $signal, array $options, string $shutdown)
    {
        $output = $this->serve(function (ManualLoop $loop) use ($signal) {
            $loop->signal($signal);
            $loop->advance(1);

            $this->assertSame(1, $loop->stops);
            $this->assertFileDoesNotExist(static::runtimePath('broadcast.sock'));
        }, $options);

        $this->assertSame(0, $this->exitCode);
        $this->assertStringContainsString('Shutting down server...', $output);
        $this->assertStringContainsString($shutdown, $output);
    }

    public function stopSignals(): array
    {
        return [
            'SIGTERM' => [SIGTERM, [], 'Hard shutdown initiated'],
            'SIGINT' => [SIGINT, [], 'Hard shutdown initiated'],
            'SIGTERM with --soft' => [SIGTERM, ['--soft' => true], 'Soft shutdown initiated'],
        ];
    }

    public function test_exited_children_are_reaped_on_sigchld_and_every_ten_seconds()
    {
        $this->serve(function (ManualLoop $loop) {
            foreach (['signal' => fn () => $loop->signal(SIGCHLD), 'timer' => fn () => $loop->advance(10)] as $reaper) {
                $pid = $this->forkChild(fn () => null);
                ChildProcesses::track($pid, 'chat.message');

                for ($i = 0; $i < 100 && ChildProcesses::count() === 1; $i++) {
                    usleep(5_000);
                    $reaper();
                }

                $this->assertSame(0, ChildProcesses::count());
                $this->assertSame(-1, pcntl_waitpid($pid, $status, WNOHANG), 'No zombie is left.');
            }
        });

        $this->assertContains('debug: Periodic reaper collected 1 zombie child process(es)', $this->logged);
    }

    public function test_the_server_stops_even_when_stopping_the_children_fails()
    {
        // The log is the one thing in there that can throw.
        Event::listen(MessageLogged::class, function ($event) {
            if ($event->message === 'Stopped fork children on shutdown') {
                throw new \RuntimeException('disk full');
            }
        });

        $this->serve(function (ManualLoop $loop) {
            ChildProcesses::track($this->forkChild(fn () => sleep(30)), 'chat.message');
            $loop->signal(SIGTERM);

            $this->assertSame(1, $loop->stops);
            $this->assertSame(0, ChildProcesses::count());
        });

        $this->assertContains('warning: Stopping fork children on shutdown failed: disk full', $this->logged);
    }

    public function test_a_soft_shutdown_goes_on_when_a_connection_cannot_be_closed()
    {
        $this->serve(function (ManualLoop $loop) {
            $broken = new class extends \BlaxSoftware\LaravelWebSockets\Test\Mocks\Connection {
                public function close($code = null)
                {
                    throw new \RuntimeException('already gone');
                }
            };
            $broken->httpRequest = $this->newConnection()->httpRequest;
            $healthy = $this->newConnection();
            $handler = app('websockets.handler');
            foreach ([$broken, $healthy] as $connection) {
                $handler->onOpen($connection);
                $handler->onMessage($connection, new Message(['event' => 'websocket.subscribe', 'data' => ['channel' => 'chat']]));
            }

            $loop->signal(SIGTERM);
            $healthy->assertClosed();
            $loop->advance(1);
            $this->assertSame(1, $loop->stops);
        }, ['--soft' => true]);

        $this->assertContains('warning: Closing a connection failed during soft shutdown', $this->logged);
    }

    public function test_a_soft_shutdown_ends_at_the_deadline_when_the_connections_never_come()
    {
        $this->serve(function (ManualLoop $loop) {
            $this->app->instance(ChannelManager::class, new class($loop) extends LocalChannelManager {
                public function getLocalConnections(): \React\Promise\PromiseInterface
                {
                    return (new \React\Promise\Deferred)->promise();
                }
            });

            $loop->signal(SIGTERM);
            $loop->advance(4.9);
            $this->assertSame(0, $loop->stops);
            $loop->advance(0.1);
            $this->assertSame(1, $loop->stops);
        }, ['--soft' => true]);
    }

    // Broadcast socket

    public function test_the_broadcast_socket_can_be_switched_off()
    {
        config(['websockets.broadcast_socket_enabled' => false]);

        $output = $this->serve(function () {
            $this->assertFalse(ws_available());
        });

        $this->assertStringNotContainsString('Broadcast socket', $output);
    }

    public function test_the_server_starts_without_a_usable_broadcast_socket()
    {
        config(['websockets.broadcast_socket' => null]);

        $output = $this->serve(function (ManualLoop $loop) {
            $this->assertFalse($this->app->bound(BroadcastSocketServer::class));
            config(['websockets.broadcast_socket' => static::runtimePath('broadcast.sock')]);
        });

        $this->assertSame(0, $this->exitCode);
        $this->assertStringContainsString('Broadcast socket failed to start: ', $output);
    }

    public function test_a_broadcast_socket_that_does_not_close_does_not_keep_the_server_up()
    {
        $this->serve(function (ManualLoop $loop) {
            $server = $this->app->make(BroadcastSocketServer::class);
            $this->app->instance(BroadcastSocketServer::class, new class {
                public function stop(): void
                {
                    throw new \RuntimeException('busy');
                }
            });

            $loop->signal(SIGTERM);
            $this->app->instance(BroadcastSocketServer::class, $server);

            $this->assertSame(1, $loop->stops);
        });

        $this->assertContains('warning: Error stopping broadcast socket: busy', $this->logged);
    }

    // Start

    public function test_everything_of_the_server_uses_the_injected_loop()
    {
        $this->serve(function (ManualLoop $loop) {
            $this->assertSame($loop, app(LoopInterface::class));
            $this->assertSame($loop, app(ChannelManager::class)->loop);
        });
    }

    public function test_a_client_is_served_and_logged_on_the_console_with_debug()
    {
        $received = [];
        $this->serverLoop->futureTick(function () use (&$received) {
            // The command registers its listening socket for the children.
            $sockets = (fn () => self::$listeners)->bindTo(null, ChildProcesses::class)();
            $address = stream_socket_get_name(reset($sockets), false);

            $this->connectClient("ws://{$address}/app/TestKey", [], $this->serverLoop)->then(
                function ($client) use (&$received) {
                    $client->on('message', function ($message) use (&$received) {
                        $received[] = json_decode((string) $message, true)['event'];
                        $this->serverLoop->signal(SIGTERM);
                    });
                },
                fn () => $this->serverLoop->stop()
            );
        });

        $output = $this->runCommand('websockets:serve', [
            '--loop' => $this->serverLoop, '--host' => '127.0.0.1', '--port' => 0, '--debug' => true,
        ]);

        $this->assertSame(['websocket.connection_established'], $received);
        $this->assertStringContainsString('[TestKey] New connection opened.', $output);
        $this->assertMatchesRegularExpression('/\[1234\]\[\d+\.\d+\] Sending message/', $output);
    }

    public function test_controllers_are_loaded_up_front_unless_hot_reload_is_on()
    {
        config(['websockets.hot_reload' => false]);
        ControllerResolver::clearCache();

        $this->serve(function () {
            $this->assertTrue(ControllerResolver::getStats()['scanned']);
        });
        $this->assertContains('debug: Controllers preloaded', $this->logged);

        config(['websockets.hot_reload' => true]);
        ControllerResolver::clearCache();
        $this->logged = [];
        $this->serverLoop = new ManualLoop;

        $this->serve(function () {
            $this->assertFalse(ControllerResolver::getStats()['scanned']);
        });
        $this->assertNotContains('debug: Controllers preloaded', $this->logged);
    }

    public function test_it_starts_without_a_database()
    {
        config(['database.default' => 'missing']);

        $this->serve(fn () => null);
        config(['database.default' => 'sqlite']);

        $this->assertSame(0, $this->exitCode);
    }

    public function test_an_unavailable_cache_store_falls_back_to_the_file_store()
    {
        config(['cache.stores.file.path' => static::runtimePath('cache')]);

        $this->serve(function (ManualLoop $loop) {
            $this->assertSame('file', config('cache.default'));

            Cache::store('file')->forever(self::STEER, ['action' => 'restart', 'time' => 1]);
            $loop->advance(5);
            $this->assertSame(1, $loop->stops);
        }, ['--cache-driver' => 'nowhere']);

        $this->assertContains('warning: Configured cache store unavailable, falling back to file.', $this->logged);
    }

    public function test_an_unusable_channel_manager_falls_back_to_the_local_one()
    {
        // The default config still names a Redis manager the package no longer has.
        config([
            'websockets.replication.mode' => 'redis',
            'websockets.replication.modes.redis.channel_manager' => 'BlaxSoftware\LaravelWebSockets\ChannelManagers\RedisChannelManager',
        ]);

        $output = $this->serve(function () {
            $this->assertInstanceOf(LocalChannelManager::class, app(ChannelManager::class));
        });

        $this->assertSame(0, $this->exitCode);
        $this->assertStringContainsString('using local channel manager fallback', $output);
        $this->assertContains('error: Failed to initialize replication channel manager; falling back to local mode.', $this->logged);
    }

    public function test_it_fails_when_not_even_the_local_channel_manager_works_and_tells_sentry()
    {
        $sentry = new class {
            public array $captured = [];

            public function captureException(\Throwable $e): void
            {
                $this->captured[] = $e->getMessage();
            }
        };
        $this->app->instance('sentry', $sentry);
        Str::createUuidsUsing(fn () => throw new \RuntimeException('no entropy'));

        $output = $this->serve(fn () => $this->fail('The server must not start.'));

        $this->assertSame(1, $this->exitCode);
        $this->assertStringContainsString('Error starting the WebSocket server: no entropy', $output);
        $this->assertSame(['no entropy'], $sentry->captured);
    }

    public function test_it_waits_for_a_busy_port()
    {
        [$port, $predecessor] = $this->busyPort();
        $waits = [];
        $command = new StartServerWithClock(function (int $seconds) use (&$waits, &$predecessor) {
            $waits[] = $seconds;
            if (count($waits) === 2) {
                fclose($predecessor);
            }
        });

        $output = $this->serve(function () use ($port) {
            $this->assertIsResource(stream_socket_client("tcp://127.0.0.1:{$port}"));
        }, ['--port' => $port], $command);

        $this->assertSame(0, $this->exitCode);
        $this->assertSame([1, 1], $waits);
        $this->assertStringContainsString("Port {$port} busy, retrying bind (2/30)...", $output);
    }

    public function test_it_gives_up_on_a_port_that_stays_busy()
    {
        [$port, $other] = $this->busyPort();
        $waits = 0;

        $output = $this->serve(
            fn () => $this->fail('The server must not start.'),
            ['--port' => $port],
            new StartServerWithClock(function () use (&$waits) {
                $waits++;
            })
        );

        $this->assertSame(1, $this->exitCode);
        $this->assertSame(29, $waits);
        $this->assertStringContainsString('Error starting the WebSocket server: Failed to listen on', $output);
        fclose($other);
    }

    public function test_an_address_that_is_not_ours_fails_at_once()
    {
        $this->serve(
            fn () => $this->fail('The server must not start.'),
            ['--host' => '192.0.2.1'],
            new StartServerWithClock(fn () => $this->fail('Waiting does not help.'))
        );

        $this->assertSame(1, $this->exitCode);
    }

    public function test_it_warns_when_children_cannot_close_the_listening_socket()
    {
        $this->app->bind(ServerFactory::class, fn ($app, $with) => new class($with['host'], $with['port']) extends ServerFactory {
            public function createServer(): IoServer
            {
                $socket = new class extends EventEmitter implements ServerInterface {
                    public function getAddress()
                    {
                        return null;
                    }

                    public function pause()
                    {
                    }

                    public function resume()
                    {
                    }

                    public function close()
                    {
                    }
                };

                return new IoServer(parent::createServer()->app, $socket, $this->loop);
            }
        });

        $this->serve(fn () => null);

        $this->assertContains('warning: Could not find the listening socket; forked children will keep it open.', $this->logged);
    }

    public function test_the_pong_tracker_removes_dead_connections_for_commands_that_install_it()
    {
        $command = new class extends StartServer {
            protected function configureStatistics()
            {
                parent::configureStatistics();
                $this->configurePongTracker();
            }
        };

        $this->serve(function (ManualLoop $loop) {
            $handler = app('websockets.handler');
            $dead = $this->newConnection();
            $alive = $this->newConnection();
            foreach ([$dead, $alive] as $connection) {
                $handler->onOpen($connection);
                $handler->onMessage($connection, new Message(['event' => 'websocket.subscribe', 'data' => ['channel' => 'chat']]));
            }
            $dead->lastPongedAt = time() - 121;

            $loop->advance(10);

            $this->assertSame([$alive->socketId], array_keys(app(ChannelManager::class)->find('1234', 'chat')->getConnections()));
        }, [], $command);
    }
}

class StartServerWithClock extends StartServer
{
    public function __construct(callable $onWait)
    {
        parent::__construct();

        $this->sleep = $onWait;
    }
}
