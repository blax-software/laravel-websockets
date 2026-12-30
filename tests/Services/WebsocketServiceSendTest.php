<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Services;

use BlaxSoftware\LaravelWebSockets\Broadcast\BroadcastClient;
use BlaxSoftware\LaravelWebSockets\Services\WebsocketService;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\BroadcastPeer;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;

class WebsocketServiceSendTest extends TestCase
{
    private ?BroadcastPeer $peer = null;

    private string $path;

    public function setUp(): void
    {
        parent::setUp();

        $this->path = static::runtimePath('service.sock');
        config(['websockets.broadcast_socket' => $this->path]);
        BroadcastClient::reset();
        ServiceWithFakeClient::$client = null;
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

    public function test_send_goes_over_the_broadcast_socket()
    {
        $peer = $this->peer();

        $result = WebsocketService::send('metrics.tick', ['count' => 1], 'metrics');
        WebsocketService::send('metrics.note', 'just text');

        $this->assertEquals((object) ['success' => true, 'method' => 'broadcast_socket'], $result);
        $this->assertSame([
            ['event' => 'metrics.tick', 'channel' => 'metrics', 'data' => ['count' => 1]],
            ['event' => 'metrics.note', 'channel' => 'websocket', 'data' => ['data' => 'just text']],
        ], $peer->received());
    }

    public function test_app_whisp_sends_the_inner_event()
    {
        $peer = $this->peer();

        $result = WebsocketService::send('app.whisp', [
            'event' => 'chat.typing',
            'data' => ['on' => true],
            'sockets' => ['1.1'],
            'channel' => 'chat',
        ]);
        WebsocketService::send('app.whisp', [], 'lobby');

        $this->assertTrue($result->success);
        $this->assertSame([
            ['event' => 'chat.typing', 'channel' => 'chat', 'data' => ['on' => true], 'sockets' => ['1.1']],
            ['event' => 'info:message', 'channel' => 'lobby', 'data' => []],
        ], $peer->received());
    }

    public function test_whisper_and_broadcast_except_use_the_broadcast_socket()
    {
        $peer = $this->peer();

        $this->assertTrue(WebsocketService::whisper('a', ['x' => 1], ['1.1'], 'chat'));
        $this->assertTrue(WebsocketService::broadcastExcept('b', 'text', ['1.1']));

        $this->assertSame([
            ['event' => 'a', 'channel' => 'chat', 'data' => ['x' => 1], 'sockets' => ['1.1']],
            ['event' => 'b', 'channel' => 'websocket', 'data' => ['data' => 'text'], 'exclude_sockets' => ['1.1']],
        ], $peer->received());
    }

    public function test_whisper_and_broadcast_except_report_false_without_a_server()
    {
        $this->assertFalse(WebsocketService::whisper('a', [], ['1.1']));
        $this->assertFalse(WebsocketService::broadcastExcept('a', [], ['1.1']));
    }

    public function test_send_falls_back_to_a_websocket_connection_without_the_broadcast_socket()
    {
        $client = ServiceWithFakeClient::$client = new FakeWebSocketClient;

        $result = ServiceWithFakeClient::send('chat.message', ['text' => 'Hi'], 'chat');

        $this->assertEquals((object) ['event' => 'chat.message:response'], $result);
        $this->assertSame([
            ['event' => 'websocket.subscribe', 'data' => ['channel' => 'websocket']],
            ['event' => 'chat.message', 'channel' => 'chat', 'data' => ['text' => 'Hi']],
        ], $client->sent);
        $this->assertTrue($client->closed);
    }

    /**
     * @dataProvider refusedMessages
     */
    public function test_send_falls_back_when_the_broadcast_socket_refuses(string $event, array $data)
    {
        $this->peer(['{"success":false}']);
        $client = ServiceWithFakeClient::$client = new FakeWebSocketClient;

        ServiceWithFakeClient::send($event, $data);

        $this->assertSame(['event' => $event, 'channel' => 'websocket', 'data' => $data], $client->sent[1]);
    }

    public function refusedMessages(): array
    {
        return [
            'plain' => ['chat.message', ['text' => 'Hi']],
            'app.whisp' => ['app.whisp', ['event' => 'chat.typing', 'data' => []]],
        ];
    }

    public function test_send_reports_a_failure_instead_of_throwing()
    {
        $client = ServiceWithFakeClient::$client = new FakeWebSocketClient;
        $client->failure = new \RuntimeException('Connection refused');

        $this->assertEquals(
            (object) ['success' => false, 'error' => 'Connection refused'],
            ServiceWithFakeClient::send('chat.message', [])
        );
    }

    public function test_send_reports_a_failure_when_the_suggested_client_is_not_installed()
    {
        if (class_exists(\WebSocket\Client::class)) {
            $this->markTestSkipped('textalk/websocket is installed.');
        }

        $result = WebsocketService::send('chat.message', []);

        $this->assertFalse($result->success);
        $this->assertStringContainsString('WebSocket\Client', $result->error);
    }

    public function test_the_list_of_signed_in_sockets_is_written_without_the_lock_when_it_stays_taken()
    {
        Cache::lock('ws_socket_authed_users_lock', 100)->get();

        // A second passes with every look at the clock.
        $seconds = 0;
        Carbon::setTestNow(function (Carbon $now) use (&$seconds) {
            return $now->addSeconds($seconds++);
        });

        WebsocketService::setUserAuthed('1.1', (object) ['id' => 7]);

        $this->assertSame(['1.1' => 7], WebsocketService::getAuthedUsers());
    }

    public function test_the_list_of_signed_in_sockets_works_on_a_store_without_locks()
    {
        Cache::extend('plain', fn () => Cache::repository(new PlainStore));
        config(['cache.stores.plain' => ['driver' => 'plain'], 'cache.default' => 'plain']);

        WebsocketService::setUserAuthed('1.1', (object) ['id' => 7]);
        WebsocketService::setUserAuthed('2.2', (object) ['id' => 8]);
        WebsocketService::clearUserAuthed('1.1');

        $this->assertSame(['2.2' => 8], WebsocketService::getAuthedUsers());
    }
}

class ServiceWithFakeClient extends WebsocketService
{
    public static ?FakeWebSocketClient $client = null;

    protected static function webSocketClient(string $url, array $options)
    {
        return static::$client;
    }
}

class FakeWebSocketClient
{
    public array $sent = [];

    public bool $closed = false;

    public ?\Throwable $failure = null;

    public function receive(): string
    {
        if ($this->failure) {
            throw $this->failure;
        }

        $last = end($this->sent);

        return $last ? json_encode(['event' => $last['event'] . ':response']) : '{"event":"websocket.connection_established"}';
    }

    public function send(string $payload): void
    {
        $this->sent[] = json_decode($payload, true);
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

class PlainStore implements Store
{
    private array $values = [];

    public function get($key)
    {
        return $this->values[$key] ?? null;
    }

    public function many(array $keys)
    {
        return array_intersect_key($this->values, array_flip($keys));
    }

    public function put($key, $value, $seconds)
    {
        $this->values[$key] = $value;

        return true;
    }

    public function putMany(array $values, $seconds)
    {
        $this->values = $values + $this->values;

        return true;
    }

    public function increment($key, $value = 1)
    {
        return $this->values[$key] = ($this->values[$key] ?? 0) + $value;
    }

    public function decrement($key, $value = 1)
    {
        return $this->increment($key, -$value);
    }

    public function forever($key, $value)
    {
        return $this->put($key, $value, 0);
    }

    public function forget($key)
    {
        unset($this->values[$key]);

        return true;
    }

    public function flush()
    {
        $this->values = [];

        return true;
    }

    public function getPrefix()
    {
        return '';
    }
}
