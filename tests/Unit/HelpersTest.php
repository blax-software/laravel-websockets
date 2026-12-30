<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Unit;

use BlaxSoftware\LaravelWebSockets\Broadcast\BroadcastClient;
use BlaxSoftware\LaravelWebSockets\Helpers;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Websocket\ConnectionSession;
use React\Promise\FulfilledPromise;

class HelpersTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        // The client remembers the socket of the server it saw last.
        BroadcastClient::reset();
    }

    protected function tearDown(): void
    {
        Helpers::resetResolverCache();

        parent::tearDown();
    }

    public function test_a_redis_list_becomes_key_and_value()
    {
        $this->assertSame([], Helpers::redisListToArray([]));
        $this->assertSame(['a' => '1', 'b' => '2'], Helpers::redisListToArray(['a', '1', 'b', '2']));
        $this->assertSame(['a' => '1'], Helpers::redisListToArray(['a', '1', 'cut off']));
    }

    public function test_the_promise_class_comes_from_the_config()
    {
        config(['websockets.promise_resolver' => FulfilledPromise::class]);
        Helpers::resetResolverCache();

        $promise = Helpers::createFulfilledPromise(42);

        $this->assertInstanceOf(FulfilledPromise::class, $promise);
        $promise->then(function ($value) use (&$got) {
            $got = $value;
        });
        $this->assertSame(42, $got);
    }

    /** AGENTS.md section 5: "these no-op (return false) if the server isn't running". */
    public function test_the_global_helpers_say_no_without_a_server()
    {
        $this->assertInstanceOf(BroadcastClient::class, ws_client());
        $this->assertSame(BroadcastClient::instance(), ws_client());
        $this->assertFalse(ws_available());
        $this->assertFalse(ws_broadcast('news', ['n' => 1]));
        $this->assertFalse(ws_whisper('hint', ['n' => 1], ['1.1']));
        $this->assertFalse(ws_broadcast_except('news', ['n' => 1], ['1.1']));
    }

    public function test_the_session_helper_is_null_outside_a_message()
    {
        $this->assertNull(wsSession());

        $this->app->instance('ws.session', $session = new ConnectionSession('1.1'));

        $this->assertSame($session, wsSession());
    }

    public function test_functions_an_app_already_has_are_kept()
    {
        $file = (new \ReflectionFunction('ws_broadcast'))->getFileName();

        // Loading the file again must not declare them a second time.
        require $file;

        $this->assertSame($file, (new \ReflectionFunction('ws_broadcast'))->getFileName());
    }
}
