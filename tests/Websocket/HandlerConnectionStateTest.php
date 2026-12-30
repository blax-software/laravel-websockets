<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use BlaxSoftware\LaravelWebSockets\ChannelManagers\LocalChannelManager;
use BlaxSoftware\LaravelWebSockets\Contracts\AppManager;
use BlaxSoftware\LaravelWebSockets\Events\ConnectionClosed;
use BlaxSoftware\LaravelWebSockets\Services\WebsocketService;
use BlaxSoftware\LaravelWebSockets\Test\Mocks;
use BlaxSoftware\LaravelWebSockets\Test\Models\User;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\RecordsLogs;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\FakeSentry;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\FlakyConnection;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\InProcessHandler;
use Illuminate\Support\Facades\Event;
use React\Promise\Promise;
use React\Promise\PromiseInterface;

use function React\Promise\reject;

/**
 * What the server keeps per connection: who is signed in, the data a child
 * sets, channel membership, and connections that never open.
 */
class HandlerConnectionStateTest extends TestCase
{
    use RecordsLogs;

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('websockets.handlers.websocket', InProcessHandler::class);
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->recordLogs();
    }

    private function user(string $email = 'ada@example.com'): User
    {
        return User::forceCreate(['name' => 'Ada', 'email' => $email, 'password' => 'x']);
    }

    private function open(): Mocks\Connection
    {
        $connection = $this->newConnection();
        $this->wsHandler->onOpen($connection);

        return $connection->resetEvents();
    }

    private function subscribe(Mocks\Connection $connection, string $channel = 'office'): void
    {
        $this->wsHandler->onMessage($connection, new Mocks\Message([
            'event' => 'websocket.subscribe',
            'data' => ['channel' => $channel],
        ]));
    }

    // Signing in

    public function test_the_first_frame_signs_in_who_the_app_stored_for_the_socket()
    {
        $user = $this->user();
        $connection = $this->open();
        cache()->put('socket_' . $connection->socketId, ['type' => User::class, 'id' => $user->id]);

        $this->subscribe($connection);

        $this->assertTrue($user->is($connection->user));
        $this->assertTrue($user->is(auth()->user()));
        $this->assertSame([$connection->socketId], WebsocketService::getUserSocketIds($user->id));
        $this->assertTrue($user->is(WebsocketService::getAuth($connection->socketId)));

        // The guard belongs to this frame only.
        $this->loop->futureTick(fn () => $this->loop->stop());
        $this->loop->run();
        $this->assertNull(auth()->user());

        // The next frame knows the user without the cache.
        cache()->forget('socket_' . $connection->socketId);
        $this->subscribe($connection, 'cellar');
        $this->assertTrue($user->is(auth()->user()));

        $this->wsHandler->onClose($connection);
        $this->assertSame([], WebsocketService::getUserSocketIds($user->id));
        $this->assertNull(WebsocketService::getAuth($connection->socketId));
    }

    public function test_without_a_stored_user_the_socket_is_a_guest()
    {
        $connection = $this->open();
        cache()->put('socket_' . $connection->socketId, ['id' => 1]);

        $this->subscribe($connection);

        $this->assertFalse($connection->user);
        $this->assertNull(auth()->user());
    }

    public function test_a_connection_that_brings_its_auth_is_not_looked_up()
    {
        $stored = $this->user();
        $own = $this->user('grace@example.com');
        $connection = $this->open();
        cache()->put('socket_' . $connection->socketId, ['type' => User::class, 'id' => $stored->id]);
        $connection->auth = ['token' => 'x'];
        $connection->user = $own;

        $this->subscribe($connection);

        $this->assertTrue($own->is($connection->user));
    }

    public function test_a_connection_without_a_socket_id_is_not_looked_up()
    {
        cache()->put('socket_', ['type' => User::class, 'id' => $this->user()->id]);
        $connection = new Mocks\Connection;
        $connection->socketId = '';

        $this->wsHandler->call('loadCachedAuth', $connection, null);

        $this->assertFalse(isset($connection->user));
    }

    // Data a message child sets (MockConnectionSocketPair)

    public function test_a_child_sets_and_clears_data_on_the_connection()
    {
        $connection = $this->open();
        $connection->user = $this->user();
        $connection->authLoaded = true;
        $child = fn (string $frame) => $this->wsHandler->call('handleChildData', $connection, [], $frame);

        $child('C:SET:locale:"de"');
        $child('C:SET:filter:{"page":2,"url":"a:b"}');
        $child('C:SET:without-a-value');
        $this->assertSame('de', $connection->locale);
        $this->assertSame('a:b', $connection->filter->url);

        $child('C:DEL:locale');
        $child('C:DEL:never-set');
        $this->assertFalse(isset($connection->locale));
        $this->assertTrue(isset($connection->filter));

        $child('C:RESET');
        $this->assertFalse(isset($connection->filter));
        $this->assertFalse(isset($connection->authLoaded));
        $this->assertNull($connection->user);

        $child('');
        $connection->assertNothingSent();
    }

    public function test_a_child_broadcasts_and_whispers_through_the_parent()
    {
        $sender = $this->open();
        $other = $this->open();
        $stranger = $this->open();
        $this->subscribe($sender);
        $this->subscribe($other);
        $this->subscribe($stranger, 'cellar');
        collect([$sender, $other, $stranger])->each->resetEvents();
        $child = fn (string $frame) => $this->wsHandler->call('handleChildData', $sender, [], $frame);

        $child('B:{"event":"news","data":{"n":1},"channel":"office","including_self":false}');

        $news = ['event' => 'news', 'data' => ['n' => 1], 'channel' => 'office'];
        $this->assertSame([$news], $other->sentData);
        $sender->assertNothingSent();
        $stranger->assertNothingSent();

        $child('B:{"event":"news","data":{"n":1},"channel":"office","including_self":true}');
        $this->assertSame([$news], $sender->sentData);

        $child(sprintf('W:{"event":"hint","data":"psst","socket_ids":["%s"],"channel":"office"}', $stranger->socketId));
        $this->assertSame([['event' => 'hint', 'data' => 'psst', 'channel' => 'office']], $stranger->sentData);
        $this->assertCount(1, $sender->sentData);
    }

    public function test_a_broadcast_without_a_sender_reaches_everyone()
    {
        $connection = $this->open();
        $this->subscribe($connection);
        $connection->resetEvents();

        $this->wsHandler->broadcast('1234', ['n' => 1], 'news', 'office', true);

        $this->assertSame([['event' => 'news', 'data' => ['n' => 1], 'channel' => 'office']], $connection->sentData);
    }

    public function test_a_whisper_arrives_once_on_a_socket_with_two_channels()
    {
        $target = new Mocks\Connection;
        $target->socketId = '22';
        $this->channelManager->findOrCreate('1234', 'office')->saveConnection($target);
        $this->channelManager->findOrCreate('1234', 'cellar')->saveConnection($target);

        $this->wsHandler->whisper('1234', 'psst', 'hint', ['22'], 'office');

        $this->assertCount(1, $target->sentData);
    }

    // Membership

    public function test_a_tracked_socket_that_dropped_off_its_channel_is_put_back()
    {
        $connection = $this->open();
        $this->subscribe($connection);
        $connection->resetEvents();
        $channel = $this->channelManager->find('1234', 'office');
        $channel->unsubscribe($connection);
        $this->wsHandler->forks = [-1];

        $this->wsHandler->onMessage($connection, new Mocks\Message(['event' => 'lobby.whoami', 'channel' => 'office']));

        $this->assertTrue($channel->hasConnection($connection));
        $connection->assertNotSentEvent('lobby.whoami:error');
        $this->assertSame(1, $this->wsHandler->forkCalls);
    }

    public function test_a_client_event_without_a_channel_goes_nowhere()
    {
        config(['websockets.apps.0.enable_client_messages' => true]);
        $sender = $this->open();
        $other = $this->open();
        $this->subscribe($sender);
        $this->subscribe($other);
        $other->resetEvents();

        $this->wsHandler->onMessage($sender, new Mocks\Message(['event' => 'client-typing', 'data' => []]));

        $other->assertNothingSent();
        $this->assertSame(0, $this->wsHandler->forkCalls);
        $this->assertNotNull($this->loggedLine('error', 'onMessage unhandled error'));
    }

    public function test_unsubscribing_from_a_channel_without_a_name_is_an_error()
    {
        $connection = $this->open();
        $message = ['event' => 'websocket.unsubscribe', 'data' => [], 'channel' => ''];

        $this->wsHandler->onMessage($connection, new Mocks\Message($message));

        $this->assertSame([[
            'event' => 'websocket.unsubscribe:error',
            'data' => ['message' => 'Channel not found', 'meta' => $message],
        ]], $connection->sentData);
    }

    /** @dataProvider brokenMembers */
    public function test_a_presence_subscribe_that_breaks_half_way_is_undone(string $member)
    {
        $connection = $this->open();

        $this->wsHandler->onMessage($connection, new Mocks\SignedMessage([
            'event' => 'websocket.subscribe',
            'data' => ['channel' => 'presence-room', 'channel_data' => $member],
        ], $connection, 'presence-room', $member));

        $this->assertSame([[
            'event' => 'websocket.subscribe:error',
            'data' => ['message' => 'Subscription failed'],
            'channel' => 'presence-room',
        ]], $connection->sentData);
        $this->assertFalse($this->channelManager->find('1234', 'presence-room')->hasConnection($connection));
        $this->assertNotNull($this->loggedLine('error', 'Subscribe to presence-room failed'));
    }

    public static function brokenMembers(): array
    {
        return [
            'no member at all' => ['null'],
            // Listed before the id is read, so leaving breaks, too.
            'member without an id' => ['{"user_info":{"name":"Ada"}}'],
        ];
    }

    public function test_closing_a_connection_without_an_app_announces_nothing()
    {
        Event::fake([ConnectionClosed::class]);
        $connection = new Mocks\Connection;
        $connection->socketId = '1.1';

        $this->wsHandler->call('finalizeConnectionClose', $connection);
        $this->wsHandler->call('initializeAppConnection', $connection);

        Event::assertNotDispatched(ConnectionClosed::class);
        $this->assertFalse(isset($connection->lastPongedAt));
    }

    public function test_the_tracking_can_be_written_at_once()
    {
        $connection = $this->open();
        $this->subscribe($connection);
        $this->assertSame([], WebsocketService::getActiveChannels());

        $this->wsHandler->call('flushCacheBufferImmediate');

        $this->assertSame(['office'], WebsocketService::getActiveChannels());
        $this->assertSame([$connection->socketId], WebsocketService::getChannelConnections('office'));
    }

    // Pings

    public function test_every_ping_of_many_is_answered()
    {
        $connection = $this->open();

        for ($i = 0; $i < 101; $i++) {
            $this->wsHandler->onMessage($connection, new Mocks\Message(['event' => 'websocket.ping']));
        }

        $this->assertCount(101, $connection->sentData);
        $this->assertSame([['event' => 'websocket.pong']], array_values(array_unique($connection->sentData, SORT_REGULAR)));
    }

    public function test_a_ping_is_answered_when_the_pong_cannot_be_stored()
    {
        $handler = new InProcessHandler(new class($this->loop) extends LocalChannelManager {
            public function connectionPonged($connection): PromiseInterface
            {
                return reject(new \RuntimeException('redis down'));
            }
        });
        $connection = $this->open();
        $connection->lastPongedAt = 0;

        $handler->onMessage($connection, new Mocks\Message(['event' => 'websocket.ping']));

        $connection->assertSentEvent('websocket.pong');
        $this->assertEqualsWithDelta(time(), $connection->lastPongedAt, 2);
        $this->assertNotNull(
            $this->loggedLine('error', 'connectionPonged failed for ' . $connection->socketId . ': redis down')
        );
    }

    public function test_a_frame_that_only_looks_like_a_ping_is_reported()
    {
        $this->app->instance('sentry', $sentry = new FakeSentry);
        $connection = $this->open();
        $frame = new class([]) extends Mocks\Message {
            public function getPayload(): string
            {
                return '{"event":"websocket.ping"';
            }
        };

        $this->wsHandler->onMessage($connection, $frame);

        $connection->assertNothingSent();
        $this->assertInstanceOf(\JsonException::class, $sentry->captured[0]);
        $this->assertNotNull($this->loggedLine('error', 'onMessage unhandled error: Syntax error'));
    }

    public function test_only_a_slow_ping_is_logged()
    {
        $this->wsHandler->call('logPingLatency', hrtime(true));
        $this->assertNull($this->loggedLine('warning', 'Slow ping'));

        $this->wsHandler->call('logPingLatency', hrtime(true) - 5_000_000);
        $this->assertNotNull($this->loggedLine('warning', 'Slow ping'));
    }

    // Connections that do not open

    /** @dataProvider brokenLookups */
    public function test_an_app_lookup_that_breaks_refuses_the_connection(callable $answer, string $reason)
    {
        $manager = $this->createMock(AppManager::class);
        $manager->method('findByKey')->willReturnCallback($answer);
        $this->app->instance(AppManager::class, $manager);
        $connection = $this->newConnection();

        $this->wsHandler->onOpen($connection);

        $this->assertSame([[
            'event' => 'websocket.error',
            'data' => ['message' => 'Internal server error', 'code' => 1011],
        ]], $connection->sentData);
        $this->assertSame(1011, $connection->closeCode);
        $this->assertNotNull($this->loggedLine('error', 'Opening the connection failed: ' . $reason));
    }

    public static function brokenLookups(): array
    {
        return [
            'exception' => [fn () => reject(new \RuntimeException('no database')), 'no database'],
            'no exception' => [fn () => reject('gone'), 'The app lookup for this connection failed.'],
            'pending' => [
                fn () => new Promise(fn () => null),
                'The app manager must settle findByKey() synchronously.',
            ],
        ];
    }

    public function test_a_refused_client_may_be_gone_already()
    {
        $connection = new FlakyConnection;
        $connection->httpRequest = $this->newConnection('UnknownKey')->httpRequest;
        $connection->failures = 1;

        $this->wsHandler->onOpen($connection);

        $connection->assertNothingSent();
        $this->assertNotNull($this->loggedLine('warning', 'Connection refused'));
    }

    public function test_an_app_at_its_capacity_turns_the_next_one_away()
    {
        config(['websockets.apps.0.capacity' => 1]);
        $this->newActiveConnection(['office']);
        $connection = $this->newConnection();

        $this->wsHandler->onOpen($connection);

        $this->assertSame(
            ['event' => 'websocket.error', 'data' => ['message' => 'Over capacity', 'code' => 4100]],
            $connection->sentData[0]
        );
        $this->assertTrue($connection->closed);
    }
}
