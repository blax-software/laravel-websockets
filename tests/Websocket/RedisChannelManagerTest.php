<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use BlaxSoftware\LaravelWebSockets\Channels\Channel;
use BlaxSoftware\LaravelWebSockets\Channels\PresenceChannel;
use BlaxSoftware\LaravelWebSockets\Contracts\ChannelManager as ChannelManagerContract;
use BlaxSoftware\LaravelWebSockets\Helpers;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\Connection;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\RunsTheLoop;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\RecordingRedisFactory;
use BlaxSoftware\LaravelWebSockets\Websocket\ChannelManager;
use Carbon\Carbon;
use Illuminate\Cache\RedisLock;
use Illuminate\Support\Facades\Redis;
use React\Promise\FulfilledPromise;

/**
 * The channel manager of the default replication mode ("custom"), on a real
 * Redis with the real client. $here and $there are two servers on one Redis.
 */
class RedisChannelManagerTest extends TestCase
{
    use RunsTheLoop;

    private const APP = '1234';

    private const LOCK = 'laravel-websockets:channel-manager:lock';

    private string $prefix;

    /** @var ChannelManager[] */
    private array $servers = [];

    private ChannelManager $here;

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        // Keys of its own, so that nobody else on this Redis is in the way.
        $this->prefix = 'lws' . bin2hex(random_bytes(4)) . '_';
        $app['config']->set('database.redis.options.prefix', $this->prefix);
        $app['config']->set('websockets.replication.modes.custom.connection', 'default');
    }

    public function setUp(): void
    {
        parent::setUp();

        try {
            Redis::connection()->ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped('No Redis: ' . $e->getMessage());
        }

        config(['websockets.replication.mode' => 'custom']);
        $this->here = $this->server();
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->getPublishClient()->close();
            $server->getSubscribeClient()->close();
        }

        if ($this->servers !== []) {
            Redis::connection()->del(array_map(
                fn (string $key) => substr($key, strlen($this->prefix)),
                Redis::connection()->keys('*')
            ));
        }

        Helpers::resetResolverCache();

        parent::tearDown();
    }

    /** The promises of production, not the waiting ones of the other tests. */
    protected function registerPromiseResolver()
    {
        Helpers::$loop = $this->loop;
        config(['websockets.promise_resolver' => FulfilledPromise::class]);
        Helpers::resetResolverCache();
    }

    private function server(): ChannelManager
    {
        $server = new ChannelManager($this->loop);
        $this->app->instance(ChannelManagerContract::class, $server);

        return $this->servers[] = $server;
    }

    private function connection(string $socketId): Connection
    {
        $connection = new Connection;
        $connection->socketId = $socketId;
        $connection->app = (object) ['id' => self::APP, 'secret' => 'TestSecret'];
        $connection->lastPongedAt = time();

        return $connection;
    }

    private function join(ChannelManager $server, Connection $connection, string $channel): void
    {
        $this->assertTrue($this->await($server->subscribeToChannel($connection, $channel, (object) [])));
    }

    private function connections(ChannelManager $server, ?string $channel = null): int
    {
        return $this->await($server->getGlobalConnectionsCount(self::APP, $channel));
    }

    /** For what goes on in Redis after a promise has settled. Each question lets the loop run. */
    private function eventually(callable $true): void
    {
        $deadline = microtime(true) + 3;

        while (! $true()) {
            $this->assertLessThan($deadline, microtime(true), 'It did not happen within 3 seconds');
        }
    }

    public function test_a_subscription_counts_on_every_server()
    {
        $there = $this->server();
        $this->assertSame(0, $this->connections($there, 'office'));

        $this->join($this->here, $first = $this->connection('1.1'), 'office');
        $this->join($there, $second = $this->connection('2.2'), 'office');

        $this->assertSame(2, $this->connections($this->here, 'office'));
        $this->assertSame(['office'], $this->await($there->getGlobalChannels(self::APP)));
        $this->assertSame(1, $this->await($there->isChannelInSet(self::APP, 'office')));
        $this->assertEquals(
            ['1.1' => self::APP, '2.2' => self::APP],
            $this->await($there->getConnectionsFromSet(0, time() + 5, false))
        );

        $this->await($this->here->unsubscribeFromChannel($first, 'office', (object) []));
        $this->assertSame(1, $this->connections($there, 'office'));
        $this->assertSame(['office'], $this->await($there->getGlobalChannels(self::APP)));

        $this->await($there->unsubscribeFromChannel($second, 'office', (object) []));
        $this->assertSame(0, $this->connections($there, 'office'));
        $this->assertSame([], $this->await($there->getGlobalChannels(self::APP)));
        $this->assertSame([], $this->await($there->getConnectionsFromSet(0, time() + 5, false)));
    }

    public function test_an_app_counts_its_connections()
    {
        $this->assertSame(1, $this->await($this->here->subscribeToApp(self::APP)));
        $this->assertSame(2, $this->await($this->here->subscribeToApp(self::APP)));
        $this->assertSame(1, $this->await($this->here->unsubscribeFromApp(self::APP)));
        $this->assertSame(1, $this->connections($this->here));
    }

    public function test_closing_a_connection_leaves_its_channels()
    {
        $connection = $this->connection('1.1');
        $this->join($this->here, $connection, 'office');
        $this->join($this->here, $connection, 'cellar');

        $this->assertTrue($this->await($this->here->unsubscribeFromAllChannels($connection)));

        $this->eventually(fn () => $this->await($this->here->getGlobalChannels(self::APP)) === []);
        $this->assertSame([], $this->await($this->here->getLocalConnections()));
    }

    /** Known fault, pinned: it also counts down the channels the socket was never on. */
    public function test_closing_a_connection_counts_down_every_channel_of_the_app()
    {
        $this->join($this->here, $this->connection('1.1'), 'office');
        $this->join($this->here, $leaving = $this->connection('2.2'), 'cellar');

        $this->await($this->here->unsubscribeFromAllChannels($leaving));
        $this->eventually(fn () => $this->connections($this->here, 'cellar') === 0);

        $this->assertSame(0, $this->connections($this->here, 'office'), 'One socket is still on it');
    }

    public function test_a_connection_without_an_app_was_on_no_channel()
    {
        $this->assertFalse($this->await($this->here->unsubscribeFromAllChannels(new Connection)));
    }

    // Between servers

    public function test_a_broadcast_reaches_the_sockets_of_the_other_server()
    {
        $there = $this->server();
        $this->join($there, $sender = $this->connection('1.1'), 'office');
        $this->join($there, $remote = $this->connection('2.2'), 'office');
        $this->app->instance(ChannelManagerContract::class, $this->here);
        $this->join($this->here, $local = $this->connection('3.3'), 'office');
        collect([$sender, $remote, $local])->each->resetEvents();

        // 1.1 sent it and is excluded wherever it is connected.
        $this->await($this->here->broadcastAcrossServers(self::APP, '1.1', 'office', (object) ['event' => 'news', 'data' => 1]));
        $this->runLoopUntil(fn () => $remote->sentData !== []);

        $this->assertSame([['event' => 'news', 'data' => 1, 'channel' => 'office']], $remote->sentData);
        $sender->assertNothingSent();
        $local->assertNothingSent();
    }

    public function test_a_message_for_a_channel_the_server_does_not_have_is_dropped()
    {
        $server = new class($this->loop) extends ChannelManager {
            public function find($appId, string $channel)
            {
                return $this->channels[$appId][$channel] ?? null;
            }
        };
        $this->servers[] = $server;

        $server->onMessage($server->getRedisTopicName(self::APP, 'office'), json_encode([
            'appId' => self::APP, 'socketId' => null, 'serverId' => 'another', 'event' => 'news',
        ]));

        $this->assertSame([], $this->await($server->getLocalChannels(self::APP)));
    }

    public function test_a_pong_is_published_and_understood_by_the_other_server()
    {
        $connection = $this->connection('1.1');
        $connection->lastPongedAt = 0;

        $this->assertTrue($this->await($this->here->connectionPonged($connection)));

        $this->assertEqualsWithDelta(time(), $connection->lastPongedAt, 2);
        $this->assertSame(['1.1'], array_map(
            'strval',
            array_keys($this->await($this->here->getConnectionsFromSet(time() - 5, time() + 5)))
        ));

        $pong = json_encode(['appId' => self::APP, 'socketId' => '1.1', 'serverId' => 'another']);
        $this->assertTrue($this->await($this->here->onMessage($this->here->getPongRedisHash(self::APP), $pong)));
    }

    // Presence

    public function test_the_members_of_a_presence_channel_are_shared()
    {
        $there = $this->server();
        $ada = (object) ['user_id' => 7, 'user_info' => (object) ['name' => 'Ada']];
        $phone = $this->connection('1.1');
        $laptop = $this->connection('2.2');

        $this->await($this->here->userJoinedPresenceChannel($phone, $ada, 'presence-room', (object) []));
        $this->await($there->userJoinedPresenceChannel($laptop, $ada, 'presence-room', (object) []));

        $this->assertEquals([$ada], array_values($this->await($there->getChannelMembers(self::APP, 'presence-room'))));
        $this->assertEquals($ada, json_decode($this->await($there->getChannelMember($phone, 'presence-room'))));
        $this->assertEqualsCanonicalizing(
            ['1.1', '2.2'],
            $this->await($there->getMemberSockets(7, self::APP, 'presence-room'))
        );
        $this->assertSame(
            ['presence-room' => 2, 'presence-empty' => 0],
            $this->await($there->getChannelsMembersCount(self::APP, ['presence-room', 'presence-empty']))
        );

        $this->await($this->here->userLeftPresenceChannel($phone, $ada, 'presence-room'));

        $this->assertNull($this->await($there->getChannelMember($phone, 'presence-room')));
        $this->assertSame(['2.2'], $this->await($there->getMemberSockets(7, self::APP, 'presence-room')));
    }

    // Clean-up

    public function test_the_cleanup_drops_only_sockets_that_are_really_silent()
    {
        $alive = $this->connection('1.1');
        $legacy = $this->connection('2.2');
        $legacy->lastPongedAt = Carbon::now();
        $silent = $this->connection('3.3');
        $silent->lastPongedAt = time() - 200;
        foreach ([$alive, $legacy, $silent] as $connection) {
            $this->join($this->here, $connection, 'office');
            // Redis missed the pongs of all three.
            $this->await($this->here->addConnectionToSet($connection, Carbon::now()->subDay()));
        }
        // Left behind by a server that died.
        $this->await($this->here->addConnectionToSet($this->connection('9.9'), Carbon::now()->subDay()));
        $listed = fn () => array_keys($this->await($this->here->getConnectionsFromSet(0, time() + 5)));

        $this->here->removeObsoleteConnections();
        $this->eventually(fn () => count($listed()) === 2);

        $this->assertEqualsCanonicalizing(['1.1', '2.2'], $listed());
        $this->assertSame([], $this->await($this->here->getConnectionsFromSet(0, time() - 60)), 'Both are refreshed');
        $channel = $this->here->find(self::APP, 'office');
        $this->assertTrue($channel->hasConnection($alive));
        $this->assertTrue($channel->hasConnection($legacy));
        $this->assertFalse($channel->hasConnection($silent));
    }

    /** It ended in a TypeError out of the server's timer, which stops the server. */
    public function test_the_cleanup_waits_for_its_next_turn_while_another_server_has_the_lock()
    {
        $silent = $this->connection('3.3');
        $silent->lastPongedAt = time() - 200;
        $this->join($this->here, $silent, 'office');
        (new RedisLock(Redis::connection(), self::LOCK, 0))->acquire();

        $this->assertFalse($this->await($this->here->removeObsoleteConnections()));
        $this->assertTrue($this->here->find(self::APP, 'office')->hasConnection($silent));

        // A lock without an owner must not block the clean-up for good.
        $this->await($this->here->removeObsoleteConnections());
        $this->assertFalse($this->here->find(self::APP, 'office')->hasConnection($silent));
    }

    // Keys, clients, configuration

    public function test_the_keys_carry_the_prefix_the_app_and_the_channel()
    {
        $p = $this->prefix;

        $this->assertSame("{$p}1234", $this->here->getRedisTopicName('1234'));
        $this->assertSame("{$p}1234:office", $this->here->getRedisTopicName('1234', 'office'));
        $this->assertSame("{$p}1234:stats", $this->here->getStatsRedisHash('1234'));
        $this->assertSame("{$p}1234:office:stats", $this->here->getStatsRedisHash('1234', 'office'));
        $this->assertSame("{$p}1234:pong", $this->here->getPongRedisHash('1234'));
        $this->assertSame("{$p}:sockets", $this->here->getSocketsRedisHash());
        $this->assertSame("{$p}1234:channels", $this->here->getChannelsRedisHash('1234'));
        $this->assertSame("{$p}1234:office:users", $this->here->getUsersRedisHash('1234', 'office'));
        $this->assertSame("{$p}1234:office:7:userSockets", $this->here->getUserSocketsRedisHash('1234', 'office', 7));
    }

    public function test_a_channel_is_created_when_it_is_looked_up()
    {
        $this->assertSame(Channel::class, get_class($this->here->find(self::APP, 'office')));
        $this->assertInstanceOf(PresenceChannel::class, $room = $this->here->find(self::APP, 'presence-room'));
        $this->assertSame($room, $this->here->find(self::APP, 'presence-room'));
    }

    public function test_other_classes_share_the_publishing_client()
    {
        $this->assertSame($this->here->getPublishClient(), $this->here->getRedisClient());
        $this->assertNotSame($this->here->getPublishClient(), $this->here->getSubscribeClient());
    }

    /** @dataProvider redisServers */
    public function test_it_connects_to_the_configured_redis(array $config, string $uri)
    {
        config([
            'database.redis.sockets' => $config,
            'websockets.replication.modes.custom.connection' => 'sockets',
        ]);
        RecordingRedisFactory::$targets = [];

        $this->assertSame('sockets', $this->startWithoutDialling());

        $this->assertSame([$uri, $uri], RecordingRedisFactory::$targets);
    }

    public static function redisServers(): array
    {
        return [
            'plain' => [
                ['host' => 'redis', 'port' => null, 'password' => null, 'database' => '0'],
                'redis://redis:6379',
            ],
            'password and database' => [
                ['host' => 'redis', 'port' => 6380, 'password' => 'p&ss', 'database' => '3'],
                'redis://redis:6380?password=p%26ss&db=3',
            ],
        ];
    }

    /** Laravel's own client, for the lock, dials at once. Answers the connection it was asked for. */
    private function startWithoutDialling(): ?string
    {
        $redis = Redis::getFacadeRoot();
        Redis::swap($asked = new class {
            public ?string $name = null;

            public function connection($name = null)
            {
                $this->name = $name;
            }
        });

        new ChannelManager($this->loop, RecordingRedisFactory::class);
        Redis::swap($redis);

        return $asked->name;
    }

    public function test_a_mode_without_a_connection_uses_the_one_of_the_redis_mode()
    {
        config([
            'database.redis.sockets' => ['host' => 'redis', 'port' => 6379, 'password' => null, 'database' => 0],
            'websockets.replication.mode' => 'mine',
            'websockets.replication.modes.redis.connection' => 'sockets',
        ]);
        RecordingRedisFactory::$targets = [];

        $this->assertSame('sockets', $this->startWithoutDialling());
        $this->assertSame('redis://redis:6379', RecordingRedisFactory::$targets[0]);
    }
}
