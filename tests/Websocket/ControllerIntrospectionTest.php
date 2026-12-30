<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use BlaxSoftware\LaravelWebSockets\Channels\Channel;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\Connection;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\UsesAppControllers;
use BlaxSoftware\LaravelWebSockets\Websocket\Controller;
use Illuminate\Filesystem\Filesystem;

/**
 * The one-part events that describe the controllers (AGENTS.md section 8).
 */
class ControllerIntrospectionTest extends TestCase
{
    use UsesAppControllers;

    private Connection $connection;

    public function setUp(): void
    {
        parent::setUp();

        $this->useApp();
        config(['websockets.introspection' => true]);
        $this->connection = new Connection;
        $this->connection->user = null;
    }

    protected function tearDown(): void
    {
        $this->forgetApp();

        parent::tearDown();
    }

    private function ask(string $event): mixed
    {
        return Controller::controll_message(
            $this->connection,
            new Channel('office'),
            ['event' => $event, 'channel' => 'office'],
            $this->channelManager
        );
    }

    public function test_it_is_off_unless_switched_on()
    {
        config(['websockets.introspection' => false]);

        $this->assertNull($this->ask('lobby'));

        $this->assertSame('lobby:error', $this->connection->sentData[0]['event']);
        $this->assertSame('Introspection disabled', $this->connection->sentData[0]['data']['message']);
    }

    public function test_it_is_on_in_the_local_environment()
    {
        config(['websockets.introspection' => false]);
        $this->app['env'] = 'local';

        $this->ask('lobby');

        $this->assertSame('lobby:response', $this->connection->sentData[0]['event']);
    }

    public function test_a_prefix_describes_its_controller()
    {
        $info = $this->ask('lobby[u1]');

        $this->assertSame(
            ['event' => 'lobby[u1]:response', 'data' => $info, 'channel' => 'office'],
            $this->connection->sentData[0]
        );
        $this->assertSame('lobby', $info['prefix']);
        $this->assertFalse($info['need_auth']);
        $this->assertSame([], $info['lifecycle']);

        // Events only: no static, magic or inherited method.
        $this->assertSame(
            ['whoami', 'count', 'stream', 'refuse', 'shout', 'hint', 'fail', 'lostDatabase', 'check', 'seat'],
            array_column($info['methods'], 'name')
        );
        $this->assertContains(['name' => 'whoami', 'event' => 'lobby.whoami'], $info['methods']);
        $this->assertContains(
            ['name' => 'seat', 'event' => 'lobby.seat', 'extra_params' => ['$row', '$number']],
            $info['methods']
        );
    }

    public function test_it_names_the_lifecycle_hooks_and_the_auth_default()
    {
        $info = $this->ask('ledger');

        $this->assertTrue($info['need_auth']);
        $this->assertSame(['boot' => true, 'booted' => true, 'unboot' => true], $info['lifecycle']);
    }

    public function test_an_unknown_prefix_is_an_error()
    {
        $this->assertNull($this->ask('nobody'));

        $this->assertSame("No controller found for 'nobody'", $this->connection->sentData[0]['data']['message']);
    }

    public function test_websocket_lists_every_controller()
    {
        $list = $this->ask('websocket');

        $this->assertSame('websocket:response', $this->connection->sentData[0]['event']);
        $this->assertEqualsCanonicalizing(
            ['ledger', 'lobby', 'member', 'plan', 'example', 'pusher'],
            array_column($list['controllers'], 'prefix')
        );
        $this->assertSame(6, $list['total']);
    }

    public function test_a_controller_file_that_does_not_compile_is_left_out()
    {
        $app = static::runtimePath('broken-app');
        (new Filesystem)->ensureDirectoryExists($app . '/Websocket/Controllers');
        file_put_contents($app . '/Websocket/Controllers/TornController.php', '<?php class {');
        $this->forgetApp();
        $this->useApp($app);

        $list = $this->ask('websocket');

        $this->assertEqualsCanonicalizing(['example', 'pusher'], array_column($list['controllers'], 'prefix'));
    }
}
