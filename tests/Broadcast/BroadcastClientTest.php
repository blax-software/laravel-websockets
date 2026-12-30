<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Broadcast;

use BlaxSoftware\LaravelWebSockets\Broadcast\BroadcastClient;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\BroadcastPeer;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

class BroadcastClientTest extends TestCase
{
    private ?BroadcastPeer $peer = null;

    private string $path;

    /** @var string[] */
    private array $warnings = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->path = static::runtimePath('client.sock');
        config(['websockets.broadcast_socket' => $this->path]);
        BroadcastClient::reset();

        Event::listen(MessageLogged::class, function ($event) {
            if ($event->level === 'warning') {
                $this->warnings[] = $event->message;
            }
        });
    }

    protected function tearDown(): void
    {
        BroadcastClient::reset();
        $this->peer?->stop();
        @unlink($this->path);

        parent::tearDown();
    }

    private function peer(array $replies = []): BroadcastPeer
    {
        return $this->peer = new BroadcastPeer($this->path, $replies);
    }

    public function test_it_sends_broadcasts_whispers_and_exclusions_over_one_connection()
    {
        $peer = $this->peer();
        $client = BroadcastClient::instance();

        $this->assertSame($client, BroadcastClient::instance());
        $this->assertTrue($client->isAvailable());
        $this->assertSame($this->path, $client->getSocketPath());

        $this->assertTrue($client->send('chat.message', ['text' => 'Hi'], 'chat'));
        $this->assertTrue($client->whisper('chat.typing', ['on' => true], ['1.1', '2.2'], 'chat'));
        $this->assertTrue($client->broadcastExcept('chat.message', ['text' => 'All'], ['1.1']));

        $this->assertSame([
            ['event' => 'chat.message', 'channel' => 'chat', 'data' => ['text' => 'Hi']],
            ['event' => 'chat.typing', 'channel' => 'chat', 'data' => ['on' => true], 'sockets' => ['1.1', '2.2']],
            ['event' => 'chat.message', 'channel' => 'websocket', 'data' => ['text' => 'All'], 'exclude_sockets' => ['1.1']],
        ], $peer->received());
        $this->assertSame([1, 1, 1], $peer->connections());
    }

    public function test_a_refused_message_is_reported_as_failed_and_not_sent_again()
    {
        $peer = $this->peer(['{"success":false,"error":"Invalid payload"}']);

        $this->assertFalse(BroadcastClient::instance()->send('chat.message', []));
        $this->assertCount(1, $peer->received());
    }

    public function test_a_written_message_without_an_answer_counts_as_sent_and_the_next_one_reconnects()
    {
        // Closed without an answer, then an empty line.
        $peer = $this->peer([null, '']);
        $client = BroadcastClient::instance();

        $this->assertTrue($client->send('first', []));
        $this->assertTrue($client->send('second', []));

        $this->assertSame(['first', 'second'], array_column($peer->received(), 'event'));
        $this->assertSame([1, 2], $peer->connections());
    }

    public function test_a_connection_the_server_closed_is_opened_again_for_the_same_message()
    {
        // What a restart of the server looks like to a long-running worker.
        $peer = $this->peer([['reply' => '{"success":true}', 'close' => true]]);
        $client = BroadcastClient::instance();

        $this->assertTrue($client->send('before', []));
        usleep(50_000);
        $this->assertTrue($client->send('after', []));

        $this->assertSame(['before', 'after'], array_column($peer->received(), 'event'));
        $this->assertSame([1, 2], $peer->connections());
    }

    public function test_sending_fails_when_no_server_runs()
    {
        $client = BroadcastClient::instance();

        $this->assertFalse($client->isAvailable());
        $this->assertFalse($client->send('chat.message', []));
        $this->assertSame(['[BroadcastClient] Failed to send after 3 attempts'], $this->warnings);
    }

    public function test_sending_fails_when_a_dead_server_left_its_socket_file_behind()
    {
        fclose(stream_socket_server('unix://' . $this->path));
        $this->assertFileExists($this->path);

        $this->assertFalse(BroadcastClient::instance()->send('chat.message', []));
        $this->assertCount(4, $this->warnings);
        $this->assertStringStartsWith('[BroadcastClient] Failed to connect: Connection refused', $this->warnings[0]);
    }
}
