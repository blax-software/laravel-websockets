<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Commands;

use BlaxSoftware\LaravelWebSockets\Console\Commands\ServerInfo;
use BlaxSoftware\LaravelWebSockets\Services\WebsocketService;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;

class ServerInfoTest extends TestCase
{
    use RunsConsoleCommands;

    public function setUp(): void
    {
        parent::setUp();

        WebsocketService::resetAllTracking();
        config([
            'websockets.port' => 6001,
            'websockets.apps.0' => ['id' => '1234', 'key' => 'TestKey', 'host' => 'ws.example.com'],
        ]);
    }

    protected function tearDown(): void
    {
        unset($_ENV['APP_TRAEFIK'], $_ENV['PUSHER_SCHEME']);

        parent::tearDown();
    }

    private function assertRow(string $label, string $value, string $output): void
    {
        $this->assertMatchesRegularExpression('/^ *' . preg_quote($label, '/') . ' \.+ ' . preg_quote($value, '/') . ' *$/m', $output);
    }

    public function test_it_shows_how_to_connect()
    {
        $output = $this->runCommand('websockets:info');

        $this->assertSame(0, $this->exitCode);
        $this->assertRow('Internal URL', 'ws://0.0.0.0:6001/app/1234', $output);
        $this->assertRow('External URL', 'ws://ws.example.com:6001/app/1234', $output);
        $this->assertRow('PUSHER_APP_KEY', 'TestKey', $output);
        $this->assertRow('PUSHER_HOST', 'ws.example.com', $output);
        $this->assertRow('PUSHER_PORT', '6001', $output);
        $this->assertRow('PUSHER_SCHEME', 'ws', $output);
        $this->assertRow('PUSHER_APP_CLUSTER', 'mt1', $output);
        $this->assertStringNotContainsString('Traefik', $output);
        $this->assertStringContainsString('No active channels.', $output);
    }

    public function test_it_adds_the_path_and_the_traefik_address()
    {
        config(['websockets.apps.0.path' => 'live']);
        $_ENV['APP_TRAEFIK'] = 'app.example.com';
        $_ENV['PUSHER_SCHEME'] = 'https';

        $output = $this->runCommand('websockets:info');

        $this->assertRow('External URL', 'https://ws.example.com:6001/app/1234/live', $output);
        $this->assertRow('Traefik URL', 'wss://ws-app.example.com/app/1234/live', $output);
        $this->assertRow('Traefik WS host', 'ws-app.example.com', $output);
    }

    public function test_it_tells_whether_the_broadcast_socket_listens()
    {
        $path = static::runtimePath('info.sock');
        config(['websockets.broadcast_socket' => $path, 'websockets.broadcast_socket_enabled' => true]);
        \BlaxSoftware\LaravelWebSockets\Broadcast\BroadcastClient::reset();

        $output = $this->runCommand('websockets:info');
        $this->assertRow('Broadcast socket', 'enabled', $output);
        $this->assertRow('Socket path', $path . ' (not listening)', $output);

        touch($path);
        $this->assertRow('Socket path', $path . ' (listening)', $this->runCommand('websockets:info'));
        unlink($path);
        \BlaxSoftware\LaravelWebSockets\Broadcast\BroadcastClient::reset();

        config(['websockets.broadcast_socket_enabled' => false]);
        $output = $this->runCommand('websockets:info');
        $this->assertRow('Broadcast socket', 'disabled', $output);
        $this->assertStringNotContainsString('Socket path', $output);
    }

    public function test_it_counts_connections_per_channel()
    {
        cache()->forever('ws_active_channels', ['websocket', 'chat']);
        cache()->forever('ws_channel_connections_websocket', ['1.1', '2.2']);
        cache()->forever('ws_channel_connections_chat', ['1.1']);
        cache()->forever('ws_socket_authed_users', ['1.1' => 7, '2.2' => 7]);

        $output = $this->runCommand('websockets:info');

        $this->assertRow('Total connections', '3', $output);
        $this->assertRow('Authenticated users', '1', $output);
        $this->assertRow('Active channels', '2', $output);
        $this->assertMatchesRegularExpression('/\| websocket \| 2 +\|/', $output);
        $this->assertMatchesRegularExpression('/\| chat +\| 1 +\|/', $output);
    }

    public function test_live_mode_shows_only_the_stats_and_refreshes()
    {
        $waits = [];
        $command = new class(function ($seconds) use (&$waits) {
            $waits[] = $seconds;
            cache()->forever('ws_active_channels', ['chat']);
            if (count($waits) === 2) {
                throw new StopWatching;
            }
        }) extends ServerInfo {
            public function __construct(callable $onWait)
            {
                parent::__construct();
                $this->sleep = $onWait;
            }
        };

        try {
            $this->runCommand($command, ['--live' => true, '--interval' => 5]);
            $this->fail('Live mode runs until it is interrupted.');
        } catch (StopWatching) {
        }

        $this->assertSame([5, 5], $waits);
        $screens = explode("\033[2J\033[H", $this->console->fetch());
        $this->assertStringContainsString('refreshing every 5s', $screens[1]);
        $this->assertStringContainsString('No active channels.', $screens[1]);
        $this->assertStringNotContainsString('PUSHER_APP_KEY', $screens[1]);
        $this->assertRow('Active channels', '1', $screens[2]);
    }
}
