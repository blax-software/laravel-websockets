<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Broadcast;

use BlaxSoftware\LaravelWebSockets\Broadcast\BroadcastSocketServer;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

class BroadcastSocketServerTest extends TestCase
{
    private BroadcastSocketServer $broadcasts;

    private string $path;

    /** @var string[] level: message */
    private array $logged = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->path = static::runtimePath('server.sock');
        config(['websockets.broadcast_socket' => $this->path]);

        Event::listen(MessageLogged::class, function ($event) {
            $this->logged[] = "{$event->level}: {$event->message}";
        });

        $this->broadcasts = new BroadcastSocketServer($this->loop, $this->channelManager);
    }

    protected function tearDown(): void
    {
        $this->broadcasts->stop();

        parent::tearDown();
    }

    private function tick(int $times = 5): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->loop->futureTick(fn () => $this->loop->stop());
            $this->loop->run();
        }
    }

    /** @return resource */
    private function connect()
    {
        $client = stream_socket_client('unix://' . $this->path);
        stream_set_blocking($client, false);
        $this->tick();

        return $client;
    }

    /** Send raw bytes and read the answers, one per line. */
    private function exchange($client, string $bytes): array
    {
        fwrite($client, $bytes);
        $this->tick();

        return array_map(
            fn ($line) => json_decode($line, true),
            array_filter(explode("\n", (string) stream_get_contents($client)))
        );
    }

    public function test_it_delivers_to_everyone_to_some_or_to_all_but_some()
    {
        $this->broadcasts->start();
        [$a, $b, $c] = [$this->newActiveConnection(['chat']), $this->newActiveConnection(['chat']), $this->newActiveConnection(['other'])];
        $client = $this->connect();

        $send = function (array $payload) use ($client, $a, $b, $c) {
            foreach ([$a, $b, $c] as $connection) {
                $connection->resetEvents();
            }
            $this->assertSame([['success' => true]], $this->exchange($client, json_encode($payload) . "\n"));

            return array_map(fn ($connection) => $connection->sentData, [$a, $b, $c]);
        };

        $frame = ['event' => 'chat.message', 'channel' => 'chat', 'data' => ['text' => 'Hi']];

        $this->assertSame([[$frame], [$frame], []], $send($frame));
        $this->assertSame([[], [$frame], []], $send($frame + ['sockets' => [$b->socketId]]));
        $this->assertSame([[], [$frame], []], $send($frame + ['exclude_sockets' => [$a->socketId]]));
    }

    public function test_messages_are_split_at_newlines_however_they_arrive()
    {
        $this->broadcasts->start();
        $member = $this->newActiveConnection(['websocket']);
        $member->resetEvents();
        $client = $this->connect();

        $this->assertSame([], $this->exchange($client, '{"event":"on'));
        $answers = $this->exchange($client, "e\"}\n\n{\"event\":\"two\"}\n");

        $this->assertSame([['success' => true], ['success' => true]], $answers);
        // No channel means the default one, no data an empty list.
        $this->assertSame([
            ['event' => 'one', 'channel' => 'websocket', 'data' => []],
            ['event' => 'two', 'channel' => 'websocket', 'data' => []],
        ], $member->sentData);
    }

    public function test_a_channel_nobody_is_on_is_a_success_with_a_warning()
    {
        $this->broadcasts->start();

        $this->assertSame(
            [['success' => true, 'warning' => 'No channel subscribers']],
            $this->exchange($this->connect(), '{"event":"chat.message","channel":"empty"}' . "\n")
        );
    }

    /**
     * @dataProvider brokenPayloads
     */
    public function test_a_broken_payload_is_answered_and_the_server_goes_on(string $payload)
    {
        $this->broadcasts->start();
        $this->newActiveConnection(['websocket']);
        $client = $this->connect();

        $answers = $this->exchange($client, $payload . "\n");
        $this->assertCount(1, $answers);
        $this->assertFalse($answers[0]['success']);
        $this->assertNotEmpty($answers[0]['error']);

        $this->assertSame([['success' => true]], $this->exchange($client, '{"event":"still.here"}' . "\n"));
    }

    public function brokenPayloads(): array
    {
        return [
            'not json' => ['hello'],
            'no event' => ['{"channel":"websocket"}'],
            // A TypeError here used to leave the event loop and end the server.
            'data is no list' => ['{"event":"a","data":"text"}'],
            'event is no name' => ['{"event":["a"]}'],
            'channel is no name' => ['{"event":"a","channel":["websocket"]}'],
        ];
    }

    public function test_starting_replaces_a_stale_socket_file_and_stopping_removes_it()
    {
        file_put_contents($this->path, 'stale');

        $this->broadcasts->start();
        clearstatcache();
        $this->assertSame($this->path, $this->broadcasts->getSocketPath());
        $this->assertSame('socket', filetype($this->path));
        // Workers and web requests may run as another user.
        $this->assertSame('0666', substr(sprintf('%o', fileperms($this->path)), -4));

        $client = $this->connect();
        $this->broadcasts->stop();

        $this->assertFileDoesNotExist($this->path);
        fgets($client);
        $this->assertTrue(feof($client), 'Connected clients are disconnected.');
    }

    public function test_a_socket_that_cannot_be_opened_is_logged_and_does_not_throw()
    {
        config(['websockets.broadcast_socket' => static::runtimePath('missing/dir.sock')]);

        (new BroadcastSocketServer($this->loop, $this->channelManager))->start();

        $this->assertStringStartsWith('error: [BroadcastSocket] Failed to start: ', $this->logged[0]);
    }

    public function test_socket_errors_are_logged()
    {
        $this->broadcasts->start();

        $listener = (fn () => $this->server)->call($this->broadcasts);
        $listener->emit('error', [new \RuntimeException('accept failed')]);

        $this->connect();
        $clients = (fn () => $this->clients)->call($this->broadcasts);
        reset($clients)->emit('error', [new \RuntimeException('reset by peer')]);

        $this->assertContains('error: [BroadcastSocket] Server error: accept failed', $this->logged);
        $this->assertContains('warning: [BroadcastSocket] Client error: reset by peer', $this->logged);
        $this->assertSame([], (fn () => $this->clients)->call($this->broadcasts));
    }

    public function test_a_client_that_leaves_is_forgotten()
    {
        $this->broadcasts->start();
        $client = $this->connect();
        $this->assertCount(1, (fn () => $this->clients)->call($this->broadcasts));

        fclose($client);
        $this->tick();

        $this->assertCount(0, (fn () => $this->clients)->call($this->broadcasts));
    }
}
