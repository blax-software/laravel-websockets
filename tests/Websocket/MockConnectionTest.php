<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use BlaxSoftware\LaravelWebSockets\Cache\IpcCache;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\Connection;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\RecordsLogs;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\RecordingIpc;
use BlaxSoftware\LaravelWebSockets\Websocket\MockConnection;
use BlaxSoftware\LaravelWebSockets\Websocket\MockConnectionSocketPair;

/**
 * The two stand-ins for the client's connection: MockConnection hands frames
 * over in IpcCache files, MockConnectionSocketPair through the socket pair.
 */
class MockConnectionTest extends TestCase
{
    use RecordsLogs;

    private string $key;

    private string $request;

    public function setUp(): void
    {
        parent::setUp();

        $this->recordLogs();
        $this->request = 'test_' . bin2hex(random_bytes(6));
        $this->key = 'dedicated_data_' . $this->request;
    }

    protected function tearDown(): void
    {
        foreach (['', '_1', '_2'] as $iteration) {
            IpcCache::forgetMultiple([
                $this->key . $iteration,
                $this->key . $iteration . '_done',
                $this->key . $iteration . '_complete',
            ]);
        }

        parent::tearDown();
    }

    private function original(): Connection
    {
        $original = new class extends Connection {
            public string $neverSet;
            protected $tenant = 'acme';
            private $sendBuffer = 'private';
        };
        $original->socketId = '1.1';
        $original->app = (object) ['id' => '1234'];
        $original->user = (object) ['id' => 7];
        $original->remoteAddress = '203.0.113.5';
        $original->ip = '203.0.113.5';

        return $original;
    }

    public function test_it_is_a_copy_of_the_connection()
    {
        $original = $this->original();
        $mock = new MockConnection($original);

        $this->assertSame('1.1', $mock->socketId);
        $this->assertSame($original->app, $mock->app);
        $this->assertSame($original->user, $mock->user);
        $this->assertSame('203.0.113.5', $mock->remoteAddress);
        $this->assertSame('203.0.113.5', $mock->ip);
        $this->assertSame('acme', $mock->tenant);
        $this->assertFalse(isset($mock->sendBuffer));
    }

    public function test_each_send_gets_a_slot_of_its_own()
    {
        $mock = new MockConnection($this->original(), $this->request);

        $this->assertSame($mock, $mock->send('{"n":1}'));
        $mock->broadcast(['event' => 'news'], 'office', true);
        $mock->whisper(['event' => 'hint', 'channel' => 'cellar'], ['2.2'], 'office');

        $this->assertSame('{"n":1}', IpcCache::get($this->key));
        $this->assertTrue(IpcCache::get($this->key . '_done'));
        $this->assertSame(
            ['event' => 'news', 'broadcast' => true, 'channel' => 'office', 'including_self' => true],
            json_decode(IpcCache::get($this->key . '_1'), true)
        );
        $this->assertTrue(IpcCache::get($this->key . '_1_done'));
        $this->assertSame(
            ['event' => 'hint', 'channel' => 'cellar', 'whisper' => true, 'socket_ids' => ['2.2']],
            json_decode(IpcCache::get($this->key . '_2'), true)
        );
        $this->assertFalse(IpcCache::has($this->key . '_3'));
    }

    public function test_a_completed_request_takes_no_more_data()
    {
        IpcCache::put($this->key . '_complete', true);

        $mock = new MockConnection($this->original(), $this->request);
        $this->assertSame($mock, $mock->send('late'));

        $this->assertFalse(IpcCache::has($this->key));
        $this->assertNotNull($this->loggedLine('error', '[MockConnection] Send for request: ' . $this->request));
    }

    public function test_a_boolean_is_no_frame()
    {
        $this->expectException(\InvalidArgumentException::class);

        (new MockConnection($this->original(), $this->request))->send(true);
    }

    // MockConnectionSocketPair

    public function test_a_frame_stays_on_one_line()
    {
        $ipc = new RecordingIpc;
        $mock = new MockConnectionSocketPair($this->original(), $ipc);

        $mock->send("a\r\nb\nc\rd");
        $mock->send(['n' => 1]);

        $this->assertSame(['a b c d', '{"n":1}'], $ipc->frames);
    }

    public function test_a_payload_keeps_the_channel_it_names()
    {
        $ipc = new RecordingIpc;
        $mock = new MockConnectionSocketPair($this->original(), $ipc);

        $mock->broadcast(['channel' => 'cellar'], 'office');
        $mock->whisper(null, ['2.2'], 'office');

        $this->assertSame([
            'B:{"channel":"cellar","including_self":false}',
            'W:{"channel":"office","socket_ids":["2.2"]}',
        ], $ipc->frames);
    }

    public function test_connection_data_is_set_here_and_in_the_parent()
    {
        $ipc = new RecordingIpc;
        $original = $this->original();
        $mock = new MockConnectionSocketPair($original, $ipc);

        $mock->setConnectionData('locale', 'de');
        $this->assertSame('de', $mock->locale);
        $this->assertTrue(isset($mock->locale));

        $mock->clearConnectionData('locale');
        $this->assertFalse(isset($mock->locale));

        $mock->resetConnection();
        $mock->close();

        $this->assertSame(['C:SET:locale:"de"', 'C:DEL:locale', 'C:RESET'], $ipc->frames);
        $this->assertFalse($original->closed, 'A child never closes the client connection');

        $mock->user = null;
        $this->assertNull($original->user);
    }
}
