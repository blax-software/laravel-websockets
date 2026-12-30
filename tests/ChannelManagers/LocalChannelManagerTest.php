<?php

namespace BlaxSoftware\LaravelWebSockets\Test\ChannelManagers;

use BlaxSoftware\LaravelWebSockets\ChannelManagers\LocalChannelManager;
use BlaxSoftware\LaravelWebSockets\Channels\Channel;
use BlaxSoftware\LaravelWebSockets\Channels\OpenPresenceChannel;
use BlaxSoftware\LaravelWebSockets\Channels\PresenceChannel;
use BlaxSoftware\LaravelWebSockets\Channels\PrivateChannel;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;

class LocalChannelManagerTest extends TestCase
{
    /**
     * @dataProvider channelTypes
     */
    public function test_the_prefix_of_the_name_decides_the_type(string $name, string $class)
    {
        $channel = $this->channelManager->findOrCreate('1234', $name);

        $this->assertSame($class, get_class($channel));
        $this->assertSame($channel, $this->channelManager->findOrCreate('1234', $name));
        $this->assertNull($this->channelManager->find('other app', $name));
    }

    public function channelTypes(): array
    {
        return [
            ['chat', Channel::class],
            ['private-chat', PrivateChannel::class],
            ['presence-chat', PresenceChannel::class],
            ['openpresence-chat', OpenPresenceChannel::class],
        ];
    }

    public function test_a_connection_without_an_app_is_on_no_channel()
    {
        $this->assertFalse($this->await($this->channelManager->unsubscribeFromAllChannels($this->newConnection())));
    }

    public function test_subscribing_and_unsubscribing_directly()
    {
        $connection = $this->newActiveConnection();

        $this->assertTrue($this->await($this->channelManager->subscribeToChannel($connection, 'chat', new \stdClass)));
        $this->assertTrue($this->await($this->channelManager->unsubscribeFromChannel($connection, 'chat', new \stdClass)));
        $this->assertFalse($this->await($this->channelManager->unsubscribeFromChannel($connection, 'chat', new \stdClass)));
    }

    public function test_presence_members_are_counted_per_channel()
    {
        $this->newPresenceConnection('presence-a', ['user_id' => 1]);
        $this->newPresenceConnection('presence-a', ['user_id' => 2]);
        $this->newPresenceConnection('presence-b', ['user_id' => 1]);

        $this->assertSame(
            ['presence-a' => 2, 'presence-b' => 1, 'presence-empty' => 0],
            $this->await($this->channelManager->getChannelsMembersCount('1234', ['presence-a', 'presence-b', 'presence-empty']))
        );
    }

    public function test_a_pong_is_noted_on_the_connection()
    {
        $connection = $this->newActiveConnection(['chat']);
        $connection->lastPongedAt = 0;

        $this->assertTrue($this->await($this->channelManager->pongConnectionInChannels($connection)));

        $this->assertEqualsWithDelta(time(), $connection->lastPongedAt, 1);
    }

    public function test_every_instance_has_its_own_server_id()
    {
        $id = $this->channelManager->getServerId();

        $this->assertSame($id, $this->channelManager->getServerId());
        $this->assertNotSame($id, (new LocalChannelManager($this->loop))->getServerId());
    }

    public function test_an_updated_connection_replaces_the_old_one_where_it_is_subscribed()
    {
        $connection = $this->newActiveConnection(['chat']);
        $this->newActiveConnection(['other']);
        $updated = clone $connection;

        $this->assertTrue($this->await($this->channelManager->updateConnectionInChannels($updated)));

        $this->assertSame($updated, $this->channelManager->find('1234', 'chat')->getConnection($connection->socketId));
        $this->assertNull($this->channelManager->find('1234', 'other')->getConnection($connection->socketId));
    }

    public function test_local_broadcasts_reach_all_or_all_but_one()
    {
        $first = $this->newActiveConnection(['chat']);
        $second = $this->newActiveConnection(['chat']);
        $channel = $this->channelManager->find('1234', 'chat');
        $payload = (object) ['event' => 'chat.message'];

        $sent = function (callable $broadcast) use ($first, $second) {
            $first->resetEvents();
            $second->resetEvents();
            $this->assertTrue($broadcast());

            return [count($first->sentData), count($second->sentData)];
        };

        $this->assertSame([1, 1], $sent(fn () => $channel->broadcast('1234', $payload)));
        $this->assertSame([1, 1], $sent(fn () => $channel->broadcastLocally('1234', $payload)));
        $this->assertSame([0, 1], $sent(fn () => $channel->broadcastLocallyToEveryoneExcept($payload, $first->socketId, '1234')));
        $this->assertSame([1, 1], $sent(fn () => $channel->broadcastLocallyToEveryoneExcept($payload, null, '1234')));
    }

    public function test_open_presence_tells_the_others_who_came_and_who_left()
    {
        $join = function (string $address) {
            $connection = $this->newConnection();
            $this->wsHandler->onOpen($connection);
            $connection->remoteAddress = $address;
            $this->channelManager->subscribeToChannel($connection, 'openpresence-chat', new \stdClass);

            return $connection;
        };
        $changes = fn ($connection) => array_values(array_filter($connection->sentData, fn ($frame) => $frame['event'] === 'presence.changed'));

        $first = $join('10.0.0.1');
        $first->resetEvents();
        $second = $join('10.0.0.2');

        $both = [$first->socketId, $second->socketId];
        $this->assertEquals([[
            'event' => 'presence.changed',
            'channel' => 'openpresence-chat',
            'data' => ['joined' => $second->socketId, 'total_count' => 2, 'sockets' => $both],
        ]], $changes($first));

        $first->resetEvents();
        $this->channelManager->unsubscribeFromChannel($second, 'openpresence-chat', new \stdClass);
        $this->assertEquals([
            ['removed' => $second->socketId, 'total_count' => 1, 'sockets' => [$first->socketId]],
        ], array_column($changes($first), 'data'));

        // The server's own connections are not announced.
        $first->resetEvents();
        $join('127.0.0.1');
        $first->assertNothingSent();
    }
}
