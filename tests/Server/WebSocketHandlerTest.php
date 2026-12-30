<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Server;

use BlaxSoftware\LaravelWebSockets\Apps\ConfigAppManager;
use BlaxSoftware\LaravelWebSockets\Contracts\AppManager;
use BlaxSoftware\LaravelWebSockets\Events\ConnectionClosed;
use BlaxSoftware\LaravelWebSockets\Events\NewConnection;
use BlaxSoftware\LaravelWebSockets\Server\WebSocketHandler;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\Connection;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\Message;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use React\Promise\PromiseInterface;

/**
 * The legacy Server\WebSocketHandler after the handshake. Refused connections
 * are in LegacyWebSocketHandlerTest.
 */
class WebSocketHandlerTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->wsHandler = new WebSocketHandler($this->channelManager);
    }

    private function send(Connection $connection, array $payload): void
    {
        $this->wsHandler->onMessage($connection, new Message($payload));
    }

    private function members(string $channel): array
    {
        return array_keys($this->channelManager->find('1234', $channel)?->getConnections() ?? []);
    }

    public function test_a_connection_is_announced_when_it_opens_and_closes()
    {
        Event::fake([NewConnection::class, ConnectionClosed::class]);

        $connection = $this->newActiveConnection(['chat']);
        Event::assertDispatched(NewConnection::class, fn ($event) => $event->appId === '1234' && $event->socketId === $connection->socketId);
        Event::assertNotDispatched(ConnectionClosed::class);

        $this->wsHandler->onClose($connection);
        Event::assertDispatched(ConnectionClosed::class, fn ($event) => $event->appId === '1234' && $event->socketId === $connection->socketId);
        $this->assertSame([], $this->members('chat'));
    }

    public function test_closing_a_connection_that_never_opened_announces_nothing()
    {
        Event::fake([ConnectionClosed::class]);

        $this->wsHandler->onClose($this->newConnection());

        Event::assertNotDispatched(ConnectionClosed::class);
    }

    public function test_no_connection_is_accepted_while_shutting_down()
    {
        $this->channelManager->declineNewConnections();
        $connection = $this->newConnection();

        $this->wsHandler->onOpen($connection);

        $connection->assertNothingSent()->assertClosed();
    }

    /**
     * @dataProvider failingAppLookups
     */
    public function test_a_failing_app_lookup_refuses_the_connection(callable $lookup)
    {
        $this->app->instance(AppManager::class, new class($lookup) extends ConfigAppManager {
            public function __construct(private $lookup)
            {
                parent::__construct();
            }

            public function findByKey($appKey): PromiseInterface
            {
                return ($this->lookup)();
            }
        });
        $connection = $this->newConnection();

        $this->wsHandler->onOpen($connection);

        // The reason stays in the log; the client only sees the close code.
        $connection->assertNothingSent()->assertClosed();
        $this->assertSame(1011, $connection->closeCode);
    }

    public function failingAppLookups(): array
    {
        return [
            'throws' => [fn () => throw new \TypeError('broken')],
            'rejects' => [fn () => \React\Promise\reject(new \RuntimeException('app store down'))],
            'rejects without an exception' => [fn () => \React\Promise\reject('down')],
        ];
    }

    public function test_refusing_a_connection_that_is_already_gone_does_not_throw()
    {
        $connection = new class extends Connection {
            public function close($code = null)
            {
                parent::close($code);
                throw new \RuntimeException('already gone');
            }
        };
        $connection->httpRequest = $this->newConnection('NonWorkingKey')->httpRequest;

        $this->wsHandler->onOpen($connection);

        $connection->assertSentEvent('websocket.error')->assertClosed();
    }

    public function test_an_app_over_its_capacity_refuses_the_next_connection()
    {
        config(['websockets.apps.0.capacity' => 1]);

        $this->newActiveConnection(['chat']);
        $second = $this->newConnection();
        $this->wsHandler->onOpen($second);

        $second->assertSentEvent('websocket.error', ['data' => ['message' => 'Over capacity', 'code' => 4100]])->assertClosed();
    }

    public function test_the_right_origin_is_accepted()
    {
        $connection = $this->newConnection('TestOrigin', ['Origin' => 'https://test.origin.com']);

        $this->wsHandler->onOpen($connection);

        $connection->assertSentEvent('websocket.connection_established');
    }

    public function test_messages_of_a_refused_connection_and_messages_without_an_event_are_dropped()
    {
        $refused = $this->newConnection();
        $this->send($refused, ['event' => 'websocket.ping']);
        $refused->assertNothingSent();

        $connection = $this->newActiveConnection();
        $connection->resetEvents();
        $this->send($connection, ['data' => ['channel' => 'chat']]);
        $connection->assertNothingSent();
    }

    /**
     * @dataProvider delimiters
     */
    public function test_ping_subscribe_and_unsubscribe(string $prefix)
    {
        $connection = $this->newActiveConnection();
        $connection->lastPongedAt = 0;

        $this->send($connection, ['event' => $prefix . 'ping']);
        $connection->assertSentEvent('websocket.pong');
        $this->assertGreaterThan(0, $connection->lastPongedAt);

        $this->send($connection, ['event' => $prefix . 'subscribe', 'data' => ['channel' => 'chat']]);
        $connection->assertSentEvent('websocket_internal.subscription_succeeded', ['channel' => 'chat']);
        $this->assertSame([$connection->socketId], $this->members('chat'));

        $this->send($connection, ['event' => $prefix . 'unsubscribe', 'data' => ['channel' => 'chat']]);
        $this->assertSame([], $this->members('chat'));
    }

    public function delimiters(): array
    {
        return ['websocket.' => ['websocket.'], 'pusher:' => ['pusher:']];
    }

    public function test_client_events_reach_the_other_members_only()
    {
        config(['websockets.apps.0.enable_client_messages' => true]);
        $this->app->forgetInstance(AppManager::class);

        $sender = $this->newActiveConnection(['chat']);
        $member = $this->newActiveConnection(['chat']);
        $stranger = $this->newActiveConnection(['other']);
        $everyone = [$sender, $member, $stranger];
        $reset = fn () => array_map(fn ($connection) => $connection->resetEvents(), $everyone);

        $reset();
        $event = ['event' => 'client-typing', 'channel' => 'chat', 'data' => ['on' => true]];
        $this->send($sender, $event);
        $this->assertSame([[], [$event], []], array_map(fn ($connection) => $connection->sentData, $everyone));

        // Not a member, no channel, no such channel.
        $reset();
        $this->send($stranger, $event);
        $this->send($sender, ['event' => 'client-typing']);
        $this->send($sender, ['event' => 'client-typing', 'channel' => 'nowhere']);
        $this->assertSame([[], [], []], array_map(fn ($connection) => $connection->sentData, $everyone));
    }

    public function test_client_events_need_to_be_enabled()
    {
        $sender = $this->newActiveConnection(['chat']);
        $member = $this->newActiveConnection(['chat']);
        $member->resetEvents();

        $this->send($sender, ['event' => 'client-typing', 'channel' => 'chat']);

        $member->assertNothingSent();
    }

    public function test_an_unknown_event_is_ignored()
    {
        $connection = $this->newActiveConnection(['chat']);
        $connection->resetEvents();

        $this->send($connection, ['event' => 'chat.message', 'channel' => 'chat']);

        $connection->assertNothingSent();
    }

    public function test_a_failing_log_does_not_break_the_connection()
    {
        $failures = 0;
        Event::listen(MessageLogged::class, function ($event) use (&$failures) {
            if (str_starts_with($event->message, '[WebSocket]')) {
                $failures++;
                throw new \RuntimeException('disk full');
            }
        });

        $connection = $this->newConnection();
        $this->wsHandler->onOpen($connection);

        $this->assertSame(1, $failures);
        $connection->assertSentEvent('websocket.connection_established');
        $this->assertFalse($connection->closed);
    }
}
