<?php

namespace BlaxSoftware\LaravelWebSockets\Test;

use BlaxSoftware\LaravelWebSockets\ChannelManagers\LocalChannelManager;
use BlaxSoftware\LaravelWebSockets\Contracts\ChannelManager;
use BlaxSoftware\LaravelWebSockets\Facades\WebSocketRouter;
use BlaxSoftware\LaravelWebSockets\Helpers;
use BlaxSoftware\LaravelWebSockets\Server\Loggers\HttpLogger;
use BlaxSoftware\LaravelWebSockets\Server\Loggers\WebSocketsLogger;
use BlaxSoftware\LaravelWebSockets\ServerFactory;
use Clue\React\Buzz\Browser;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Redis;
use Orchestra\Testbench\BrowserKit\TestCase as Orchestra;
use Ratchet\Server\IoServer;
use React\EventLoop\Factory as LoopFactory;
use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use Symfony\Component\Console\Output\BufferedOutput;

use function Clue\React\Block\await;

abstract class TestCase extends Orchestra
{
    const AWAIT_TIMEOUT = 5.0;

    /**
     * The test Browser.
     *
     * @var \Clue\React\Buzz\Browser
     */
    protected $browser;

    /**
     * The test WebSocket server.
     *
     * @var IoServer
     */
    protected $server;

    /**
     * The WebSocket handler under test.
     *
     * @var \BlaxSoftware\LaravelWebSockets\Server\WebSocketHandler
     */
    protected $wsHandler;

    /**
     * The test Channel manager.
     *
     * @var \BlaxSoftware\LaravelWebSockets\Contracts\ChannelManager
     */
    protected $channelManager;



    /**
     * Get the loop instance.
     *
     * @var \React\EventLoop\LoopInterface
     */
    protected $loop;

    /**
     * The Redis manager instance.
     *
     * @var \Illuminate\Redis\RedisManager
     */
    protected $redis;

    /**
     * Get the replication mode it is used for testing.
     *
     * @var string
     */
    protected $replicationMode = 'local';

    /**
     * @see runtimePath()
     */
    private static ?string $runtimePath = null;

    /**
     * {@inheritdoc}
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->loop = LoopFactory::create();

        $this->app->singleton(LoopInterface::class, function () {
            return $this->loop;
        });

        $this->browser = (new Browser($this->loop))
            ->withFollowRedirects(false)
            ->withRejectErrorResponse(false);

        $this->app->singleton(HttpLogger::class, function () {
            return (new HttpLogger(new BufferedOutput()))
                ->enable(false)
                ->verbose(false);
        });

        $this->app->singleton(WebSocketsLogger::class, function () {
            return (new WebSocketsLogger(new BufferedOutput()))
                ->enable(false)
                ->verbose(false);
        });

        $this->replicationMode = getenv('REPLICATION_MODE') ?: 'local';

        $this->resetDatabase();
        $this->loadLaravelMigrations(['--database' => 'sqlite']);
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->withFactories(__DIR__ . '/database/factories');

        $this->registerCustomPath();

        $this->registerPromiseResolver();

        $this->registerManagers();

        $this->wsHandler = $this->app->make(config('websockets.handlers.websocket'));

        if ($this->replicationMode === 'redis') {
            $this->registerRedis();
        }

        if (method_exists($this->channelManager, 'getPublishClient')) {
            $this->getPublishClient()->resetAssertions();
            $this->getSubscribeClient()->resetAssertions();
        }
    }

    protected function tearDown(): void
    {
        // A test that ran websockets:serve and stopped its loop directly never
        // reached the shutdown, so the broadcast socket file stayed in /tmp and
        // made ws_available() true for every later test.
        if ($this->app && $this->app->bound(\BlaxSoftware\LaravelWebSockets\Broadcast\BroadcastSocketServer::class)) {
            $this->app->make(\BlaxSoftware\LaravelWebSockets\Broadcast\BroadcastSocketServer::class)->stop();
        }

        parent::tearDown();

        if ($this->server) {
            $this->server->socket->close();
        }

        // websockets:serve leaves its signal handlers behind. They would reap
        // the children of later tests, and keep the run alive on Ctrl+C.
        \BlaxSoftware\LaravelWebSockets\Server\ChildProcesses::restoreDefaultSignals();
    }

    /**
     * A directory for the files of this test run: the SQLite database and the
     * broadcast socket. One per process, so two runs in the same checkout do
     * not write into each other's database. Removed when the run ends; forked
     * children leave it alone.
     */
    protected static function runtimePath(string $file = ''): string
    {
        if (self::$runtimePath === null) {
            $owner = getmypid();
            self::$runtimePath = sys_get_temp_dir() . '/lws-tests-' . $owner . '-' . bin2hex(random_bytes(3));
            mkdir(self::$runtimePath, 0700, true);

            register_shutdown_function(static function (string $path) use ($owner) {
                if (getmypid() === $owner) {
                    (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($path);
                }
            }, self::$runtimePath);
        }

        return self::$runtimePath . ($file === '' ? '' : '/' . $file);
    }

    /**
     * {@inheritdoc}
     */
    protected function getPackageProviders($app)
    {
        return [
            \BlaxSoftware\LaravelWebSockets\WebSocketsServiceProvider::class,
            TestServiceProvider::class,
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function getEnvironmentSetUp($app)
    {
        $this->replicationMode = getenv('REPLICATION_MODE') ?: 'local';

        $app['config']->set('database.default', 'sqlite');

        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => static::runtimePath('database.sqlite'),
            'prefix' => '',
        ]);

        $app['config']->set('websockets.broadcast_socket', static::runtimePath('broadcast.sock'));

        $app['config']->set('broadcasting.connections.websockets', [
            'driver' => 'pusher',
            'key' => 'TestKey',
            'secret' => 'TestSecret',
            'app_id' => '1234',
            'options' => [
                'cluster' => 'mt1',
                'encrypted' => true,
                'host' => '127.0.0.1',
                'port' => 6001,
                'scheme' => 'http',
            ],
        ]);

        $app['config']->set('queue.default', 'async-redis');

        $app['config']->set('queue.connections.async-redis', [
            'driver' => 'async-redis',
            'connection' => env('WEBSOCKETS_REDIS_REPLICATION_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => 90,
            'block_for' => null,
        ]);

        $app['config']->set('auth.providers.users.model', Models\User::class);

        $app['config']->set('app.key', 'wslxrEFGWY6GfGhvN9L3wH3KSRJQQpBD');

        $app['config']->set('database.redis.default', [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD', null),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ]);

        $app['config']->set(
            'websockets.replication.mode',
            $this->replicationMode
        );

        if ($this->replicationMode === 'redis') {
            $app['config']->set('broadcasting.default', 'pusher');
            $app['config']->set('cache.default', 'redis');
        }

        $app['config']->set('websockets.apps', [
            [
                'name' => 'Test App',
                'id' => '1234',
                'key' => 'TestKey',
                'secret' => 'TestSecret',
                'host' => 'localhost',
                'capacity' => null,
                'enable_client_messages' => false,
                'enable_statistics' => true,
                'allowed_origins' => [],
            ],
            [
                'name' => 'Origin Test App',
                'id' => '1234',
                'key' => 'TestOrigin',
                'secret' => 'TestSecret',
                'capacity' => null,
                'enable_client_messages' => false,
                'enable_statistics' => true,
                'allowed_origins' => [
                    'test.origin.com',
                ],
            ],
            [
                'name' => 'Test App 2',
                'id' => '12345',
                'key' => 'TestKey2',
                'secret' => 'TestSecret2',
                'host' => 'localhost',
                'capacity' => null,
                'enable_client_messages' => false,
                'enable_statistics' => true,
                'allowed_origins' => [],
            ],
        ]);

        $app['config']->set('websockets.replication.modes', [
            'local' => [
                'channel_manager' => \BlaxSoftware\LaravelWebSockets\ChannelManagers\LocalChannelManager::class,
            ],
        ]);
    }

    /**
     * Register custom paths.
     *
     * @return void
     */
    protected function registerCustomPath()
    {
        WebSocketRouter::addCustomRoute('GET', '/test', Handlers\TestHandler::class);
        WebSocketRouter::addCustomRoute('POST', '/test', Handlers\TestHandler::class);
        WebSocketRouter::addCustomRoute('PUT', '/test', Handlers\TestHandler::class);
        WebSocketRouter::addCustomRoute('PATCH', '/test', Handlers\TestHandler::class);
        WebSocketRouter::addCustomRoute('DELETE', '/test', Handlers\TestHandler::class);
    }

    /**
     * Register the test promise resolver.
     *
     * @return void
     */
    protected function registerPromiseResolver()
    {
        Helpers::$loop = $this->loop;

        $this->app['config']->set(
            'websockets.promise_resolver',
            \BlaxSoftware\LaravelWebSockets\Test\Mocks\PromiseResolver::class
        );
    }

    /**
     * Register the managers that are not resolved
     * by the package service provider.
     *
     * @return void
     */
    protected function registerManagers()
    {
        $this->app->singleton(ChannelManager::class, function () {
            $mode = config('websockets.replication.mode', $this->replicationMode);

            // As websockets:serve does for a mode without a usable manager.
            $class = config("websockets.replication.modes.{$mode}.channel_manager") ?? LocalChannelManager::class;

            return new $class($this->loop, Mocks\RedisFactory::class);
        });

        $this->channelManager = $this->app->make(ChannelManager::class);
    }

    protected function await(PromiseInterface $promise, ?LoopInterface $loop = null, $timeout = null)
    {
        return await($promise, $loop ?? $this->loop, $timeout ?? static::AWAIT_TIMEOUT);
    }

    /**
     * Unregister the managers for testing purposes.
     *
     * @return void
     */
    protected function unregisterManagers()
    {
        $this->app->offsetUnset(ChannelManager::class);
    }



    /**
     * Register the Redis components for testing.
     *
     * @return void
     */
    protected function registerRedis()
    {
        $this->redis = Redis::connection();

        $this->redis->flushdb();
    }

    /**
     * Get the websocket connection for a specific key.
     *
     * @param  string  $appKey
     * @param  array  $headers
     * @return Mocks\Connection
     */
    protected function newConnection(string $appKey = 'TestKey', array $headers = [])
    {
        $connection = new Mocks\Connection;

        $connection->lastPongedAt = now();
        $connection->httpRequest = new Request('GET', "/?appKey={$appKey}", $headers);

        return $connection;
    }

    /**
     * Connect a real WebSocket client. Not with \Ratchet\Client\connect(): that
     * one runs the loop again when the process ends, and never returns while
     * a server is still listening on it.
     */
    protected function connectClient(string $url, array $headers = [], ?LoopInterface $loop = null): PromiseInterface
    {
        return (new \Ratchet\Client\Connector($loop ?? $this->loop))($url, [], $headers);
    }

    protected function joinWebSocketServer(array $channelsToJoin = [], string $appKey = 'TestKey', array $headers = [])
    {
        $promise = new Deferred();

        $this->connectClient($this->serverUrl("/app/{$appKey}"), $headers)->then(function ($conn) use ($promise) {
            $conn->on('message', function ($msg) use ($promise) {
                $promise->resolve($msg);
            });
        }, function ($error) use ($promise) {
            $promise->reject($error);
        });

        return $promise->promise();
    }

    /**
     * Get a connected websocket connection.
     *
     * @param  array  $channelsToJoin
     * @param  string  $appKey
     * @param  array  $headers
     * @return Mocks\Connection
     */
    protected function newActiveConnection(array $channelsToJoin = [], string $appKey = 'TestKey', array $headers = [])
    {
        $connection = $this->newConnection($appKey, $headers);

        $this->wsHandler->onOpen($connection);

        foreach ($channelsToJoin as $channel) {
            $message = new Mocks\Message([
                'event' => 'websocket.subscribe',
                'data' => [
                    'channel' => $channel,
                ],
            ]);

            $this->wsHandler->onMessage($connection, $message);
        }

        return $connection;
    }

    /**
     * Join a presence channel.
     *
     * @param  string  $channel
     * @param  array  $user
     * @param  string  $appKey
     * @param  array  $headers
     * @return Mocks\Connection
     */
    protected function newPresenceConnection($channel, array $user = [], string $appKey = 'TestKey', array $headers = [])
    {
        $connection = $this->newConnection($appKey, $headers);

        $this->wsHandler->onOpen($connection);

        $user = $user ?: [
            'user_id' => 1,
            'user_info' => ['name' => 'Rick'],
        ];

        $encodedUser = json_encode($user);

        $message = new Mocks\SignedMessage([
            'event' => 'websocket.subscribe',
            'data' => [
                'channel' => $channel,
                'channel_data' => $encodedUser,
            ],
        ], $connection, $channel, $encodedUser);

        $this->wsHandler->onMessage($connection, $message);

        return $connection;
    }

    /**
     * Join a private channel.
     *
     * @param  string  $channel
     * @param  string  $appKey
     * @param  array  $headers
     * @return Mocks\Connection
     */
    protected function newPrivateConnection($channel, string $appKey = 'TestKey', array $headers = [])
    {
        $connection = $this->newConnection($appKey, $headers);

        $this->wsHandler->onOpen($connection);

        $message = new Mocks\SignedMessage([
            'event' => 'websocket.subscribe',
            'data' => [
                'channel' => $channel,
            ],
        ], $connection, $channel);

        $this->wsHandler->onMessage($connection, $message);

        return $connection;
    }

    /**
     * Assert that the subscribe to $channelName on the frame just handled was
     * refused: an `<event>:error` reply (Invalid Signature, 4009) instead of
     * Success, the socket is not on the channel, the handler does not track it
     * and the ws_channel_connections_* cache does not list it.
     */
    protected function assertSubscriptionRefused(
        Mocks\Connection $connection,
        string $channelName,
        string $event = 'websocket.subscribe'
    ): void {
        $connection->assertNotSentEvent('websocket_internal.subscription_succeeded');
        $connection->assertNotSentEvent($event . ':response');

        $error = collect($connection->sentData)->firstWhere('event', $event . ':error');
        $this->assertNotNull($error, "Expected a {$event}:error reply");
        $this->assertSame('Invalid Signature', $error['data']['message']);
        $this->assertSame(4009, $error['data']['code']);

        $channel = $this->channelManager->find('1234', $channelName);
        $this->assertFalse((bool) $channel?->hasConnection($connection), 'Socket must not be on the channel');

        $tracked = $this->handlerChannelConnections();
        $this->assertArrayNotHasKey(
            $connection->socketId,
            $tracked[$channelName] ?? [],
            'Handler must not track the socket in $channel_connections'
        );

        $this->flushHandlerCacheBuffer();
        $this->assertNotContains(
            $connection->socketId,
            \BlaxSoftware\LaravelWebSockets\Services\WebsocketService::getChannelConnections($channelName),
            'Cache must not list the socket on the channel'
        );
    }

    /**
     * The handler's in-memory [channel => [socket_id => true]] tracking.
     */
    protected function handlerChannelConnections(): array
    {
        return (fn () => $this->channel_connections)->call($this->wsHandler);
    }

    /**
     * Write the handler's buffered tracking cache writes now instead of on the
     * next loop tick.
     */
    protected function flushHandlerCacheBuffer(): void
    {
        (fn () => $this->flushCacheBuffer())->call($this->wsHandler);
    }

    /**
     * Get the subscribed client for the replication.
     *
     * @return Mocks\LazyClient
     */
    protected function getSubscribeClient()
    {
        return $this->channelManager->getSubscribeClient();
    }

    /**
     * Get the publish client for the replication.
     *
     * @return Mocks\LazyClient
     */
    protected function getPublishClient()
    {
        return $this->channelManager->getPublishClient();
    }

    /**
     * Reset the database.
     *
     * @return void
     */
    protected function resetDatabase()
    {
        file_put_contents(static::runtimePath('database.sqlite'), null);
    }

    /**
     * Skip a test that needs a Redis server, unless one answers at REDIS_HOST
     * and REDIS_PORT. No environment switch is needed.
     */
    protected function requireRedis(): void
    {
        if (! extension_loaded('redis')) {
            $this->markTestSkipped('ext-redis is not installed.');
        }

        $host = config('database.redis.default.host');
        $port = config('database.redis.default.port');

        if (! $socket = @fsockopen($host, (int) $port, $code, $error, 0.2)) {
            $this->markTestSkipped("No Redis at {$host}:{$port} (set REDIS_HOST and REDIS_PORT).");
        }

        fclose($socket);
    }

    protected function runOnlyOnRedisReplication()
    {
        if (! class_exists(\BlaxSoftware\LaravelWebSockets\ChannelManagers\RedisChannelManager::class)) {
            $this->markTestSkipped('Tests the Redis replication (RedisChannelManager, AsyncRedisQueue), which commit 093bbe3 removed from the package.');
        }

        if ($this->replicationMode !== 'redis') {
            $this->markTestSkipped('Skipped test because the replication mode is not set to Redis.');
        }
    }

    protected function runOnlyOnLocalReplication()
    {
        if ($this->replicationMode !== 'local') {
            $this->markTestSkipped('Skipped test because the replication mode is not set to Local.');
        }
    }

    protected function skipOnRedisReplication()
    {
        if ($this->replicationMode === 'redis') {
            $this->markTestSkipped('Skipped test because the replication mode is Redis.');
        }
    }

    protected function skipOnLocalReplication()
    {
        if ($this->replicationMode === 'local') {
            $this->markTestSkipped('Skipped test because the replication mode is Local.');
        }
    }

    /**
     * Skip tests that listen on a real socket when they are switched off.
     * The server takes a free port of 127.0.0.1, so nothing can be in its way.
     */
    protected function skipIfServerUnavailable()
    {
        if (filter_var(getenv('SKIP_SERVER_TESTS'), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('Server integration tests are disabled (SKIP_SERVER_TESTS)');
        }
    }

    /**
     * The address of the server started with startServer().
     */
    protected function serverUrl(string $path = ''): string
    {
        return str_replace('tcp://', 'ws://', $this->server->socket->getAddress()) . $path;
    }

    /**
     * Start a real server on a free port, see serverUrl().
     */
    protected function startServer()
    {
        $server = new ServerFactory('127.0.0.1', 0);

        WebSocketRouter::registerRoutes();

        $this->server = $server
            ->setLoop($this->loop)
            ->withRoutes(WebSocketRouter::getRoutes())
            ->setConsoleOutput(new BufferedOutput())
            ->createServer();
    }
}
