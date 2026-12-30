<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Server;

use BlaxSoftware\LaravelWebSockets\Server\Loggers\ConnectionLogger;
use BlaxSoftware\LaravelWebSockets\Server\Loggers\HttpLogger;
use BlaxSoftware\LaravelWebSockets\Server\Loggers\WebSocketsLogger;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\Message;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;
use Symfony\Component\Console\Output\BufferedOutput;

class LoggersTest extends TestCase
{
    private BufferedOutput $console;

    public function setUp(): void
    {
        parent::setUp();

        $this->console = new BufferedOutput;
    }

    private function logConnections(bool $verbose): void
    {
        $this->app->bind(ConnectionLogger::class, fn () => (new ConnectionLogger($this->console))->enable()->verbose($verbose));
        $this->app->bind(WebSocketsLogger::class, fn () => (new WebSocketsLogger($this->console))->enable()->verbose($verbose));
    }

    public function test_the_life_of_a_websocket_is_logged_and_handled()
    {
        $this->logConnections(false);
        $logger = WebSocketsLogger::decorate($this->wsHandler);
        $connection = $this->newConnection();

        $logger->onOpen($connection);
        $connection->assertSentEvent('websocket.connection_established');
        $id = "[1234][{$connection->socketId}]";

        $logger->onMessage($connection, new Message(['event' => 'websocket.subscribe', 'data' => ['channel' => 'chat']]));
        $this->assertCount(1, $this->channelManager->find('1234', 'chat')->getConnections());

        $logger->onError($connection, new \RuntimeException('broken pipe'));
        $logger->onClose($connection);
        $this->assertNull($this->channelManager->find('1234', 'chat'));

        $output = $this->console->fetch();
        $this->assertStringContainsString("[TestKey] New connection opened.\n", $output);
        $this->assertStringContainsString("{$id} Received message \n", $output);
        $this->assertStringContainsString("{$id} Sending message \n", $output);
        $this->assertStringContainsString("[1234] Exception `RuntimeException` thrown: `broken pipe`\n", $output);
        $this->assertStringContainsString("{$id} Connection closed\n", $output);
        $this->assertStringNotContainsString('websocket.subscribe', $output);
    }

    public function test_verbose_adds_the_payloads_and_the_trace()
    {
        $this->logConnections(true);
        $logger = WebSocketsLogger::decorate($this->wsHandler);
        $connection = $this->newConnection();

        $logger->onOpen($connection);
        $logger->onMessage($connection, new Message(['event' => 'websocket.ping']));
        $logger->onError($connection, new \RuntimeException('broken pipe'));

        $output = $this->console->fetch();
        $this->assertStringContainsString('Received message {"event":"websocket.ping"}', $output);
        $this->assertStringContainsString('Sending message {"event":"websocket.pong"}', $output);
        $this->assertStringContainsString('#0 ', $output);
    }

    public function test_the_connection_logger_stands_in_for_its_connection()
    {
        $this->logConnections(false);
        $connection = $this->newConnection();
        $logged = ConnectionLogger::decorate($connection);

        $logged->socketId = '1.1';
        $this->assertSame('1.1', $connection->socketId);
        $this->assertSame('1.1', $logged->socketId);
        $this->assertTrue(isset($logged->socketId));

        unset($logged->socketId);
        $this->assertFalse(isset($connection->socketId));

        $logged->close(4001);
        $this->assertSame(4001, $connection->closeCode);
        $this->assertStringContainsString('[][] Closing connection', $this->console->fetch());
    }

    public function test_the_http_logger_passes_everything_on_and_logs_errors()
    {
        $this->app->bind(HttpLogger::class, fn () => (new HttpLogger($this->console))->enable());
        $app = new class implements MessageComponentInterface {
            public array $calls = [];

            public function onOpen(ConnectionInterface $conn)
            {
                $this->calls[] = ['open', $conn];
            }

            public function onMessage(ConnectionInterface $from, $msg)
            {
                $this->calls[] = ['message', $from, $msg];
            }

            public function onClose(ConnectionInterface $conn)
            {
                $this->calls[] = ['close', $conn];
            }

            public function onError(ConnectionInterface $conn, \Exception $e)
            {
                $this->calls[] = ['error', $conn, $e];
            }
        };
        $connection = $this->newConnection();
        $error = new \RuntimeException('bad request');
        $logger = HttpLogger::decorate($app);

        $logger->onOpen($connection);
        $logger->onMessage($connection, 'GET / HTTP/1.1');
        $logger->onClose($connection);
        $this->assertSame('', $this->console->fetch());
        $logger->onError($connection, $error);

        $this->assertSame([
            ['open', $connection],
            ['message', $connection, 'GET / HTTP/1.1'],
            ['close', $connection],
            ['error', $connection, $error],
        ], $app->calls);
        $this->assertSame("Exception `RuntimeException` thrown: `bad request`\n", $this->console->fetch());

        $logger->verbose(true)->onError($connection, $error);
        $this->assertStringContainsString('#0 ', $this->console->fetch());
    }

    public function test_console_messages_also_go_to_the_log_and_a_failing_log_does_not_matter()
    {
        $levels = [];
        Event::listen(MessageLogged::class, function ($event) use (&$levels) {
            if (str_starts_with($event->message, '[WebSocket]')) {
                $levels[] = $event->level;
                throw new \RuntimeException('disk full');
            }
        });
        $this->logConnections(false);
        $connection = $this->newConnection();
        $logged = ConnectionLogger::decorate($connection);

        $logged->send('{"event":"a"}');
        $logged->close();

        $this->assertSame(['info', 'warning'], $levels);
        $connection->assertSentEvent('a')->assertClosed();
    }
}
