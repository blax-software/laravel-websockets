<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Events;

use BlaxSoftware\LaravelWebSockets\Events\WebsocketMessageEvent;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Support\Facades\Broadcast;

class WebsocketMessageEventTest extends TestCase
{
    /**
     * @dataProvider sessions
     */
    public function test_it_is_broadcast_at_once_under_its_own_name(?string $session, string $channel)
    {
        $broadcaster = new class extends Broadcaster {
            public array $sent = [];

            public function auth($request)
            {
            }

            public function validAuthenticationResponse($request, $result)
            {
            }

            public function broadcast(array $channels, $event, array $payload = [])
            {
                $this->sent[] = [array_map('strval', $channels), $event, $payload];
            }
        };
        Broadcast::extend('recording', fn () => $broadcaster);
        config(['broadcasting.default' => 'recording', 'broadcasting.connections.recording' => ['driver' => 'recording']]);

        WebsocketMessageEvent::dispatch('chat.message', ['text' => 'Hi'], $session);

        $this->assertSame([[[$channel], 'chat.message', ['text' => 'Hi', 'socket' => null]]], $broadcaster->sent);
    }

    public function sessions(): array
    {
        return [
            'everyone' => [null, 'private-websocket'],
            'one session' => ['abc', 'private-websocket.abc'],
        ];
    }
}
