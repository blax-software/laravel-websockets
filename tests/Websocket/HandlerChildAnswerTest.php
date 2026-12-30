<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use BlaxSoftware\LaravelWebSockets\Channels\Channel;
use BlaxSoftware\LaravelWebSockets\Test\Mocks;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\UsesAppControllers;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\InProcessHandler;
use BlaxSoftware\LaravelWebSockets\Websocket\ConnectionSession;
use Illuminate\Support\Defer\DeferredCallbackCollection;

/**
 * Laravel 9 and 10 have no defer(). There, every answer used to be followed by
 * an :error frame, and wsSession() was never saved.
 *
 * In a file of its own, sorted before the tests that load the stand-in for the
 * missing class: once it is loaded, this can't be tested in the same process.
 */
class HandlerChildAnswerTest extends TestCase
{
    use UsesAppControllers;

    protected function tearDown(): void
    {
        $this->forgetApp();

        parent::tearDown();
    }

    public function test_without_defer_there_is_one_answer_and_a_saved_session()
    {
        if (class_exists(DeferredCallbackCollection::class)) {
            $this->markTestSkipped('defer() exists here');
        }

        $this->useApp();
        $connection = new Mocks\Connection;
        $connection->socketId = '1.1';
        $connection->user = null;
        $handler = new InProcessHandler($this->channelManager);

        $handler->call('forkWithSocketPair', $connection, new Channel('office'), [
            'event' => 'lobby.count',
            'data' => [],
            'channel' => 'office',
        ]);

        $this->assertSame(['lobby.count:response'], array_column($handler->ipc->sent(), 'event'));
        $this->assertSame(1, (new ConnectionSession('1.1'))->get('count'));
    }
}
