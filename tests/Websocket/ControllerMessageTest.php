<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use App\Websocket\Controllers\LedgerController;
use BlaxSoftware\LaravelWebSockets\ChannelManagers\LocalChannelManager;
use BlaxSoftware\LaravelWebSockets\Channels\Channel;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\Connection;
use BlaxSoftware\LaravelWebSockets\Test\Models\User;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\RecordsLogs;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\UsesAppControllers;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\FakeSentry;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\RecordingIpc;
use BlaxSoftware\LaravelWebSockets\Websocket\Controller;
use BlaxSoftware\LaravelWebSockets\Websocket\MockConnectionSocketPair;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * From a client's message to the controller method and its answer
 * (AGENTS.md sections 1 to 4).
 */
class ControllerMessageTest extends TestCase
{
    use RecordsLogs;
    use UsesAppControllers;

    private Connection $connection;

    private Channel $channel;

    public function setUp(): void
    {
        parent::setUp();

        if (! class_exists(PersonalAccessToken::class)) {
            require_once __DIR__ . '/Fixtures/PersonalAccessTokenStub.php';
        }

        $this->useApp();
        $this->recordLogs();

        LedgerController::$steps = [];
        LedgerController::$stopAt = null;

        $this->channel = new Channel('office');
        $this->connection = new Connection;
        $this->connection->user = null;
        $this->connection->socketId = '1.1';
    }

    protected function tearDown(): void
    {
        PersonalAccessToken::$users = [];
        $this->forgetApp();

        parent::tearDown();
    }

    private function send(string $event, array $data = [], $connection = null): mixed
    {
        request()->replace($data);

        return Controller::controll_message(
            $connection ?? $this->connection,
            $this->channel,
            ['event' => $event, 'data' => $data, 'channel' => 'office'],
            $this->channelManager
        );
    }

    private function user(): User
    {
        return User::forceCreate(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'x']);
    }

    private function onlyFrame(): array
    {
        $this->assertCount(1, $this->connection->sentData);

        return $this->connection->sentData[0];
    }

    public function test_what_a_method_returns_is_the_response()
    {
        $this->connection->user = $user = $this->user();
        auth()->setUser($user);

        $answer = $this->send('ledger.show[a1]', ['page' => 3]);

        $this->assertSame(['user' => $user->id, 'page' => 3, 'channel' => 'office'], $answer);
        $this->assertSame([
            'event' => 'ledger.show[a1]:response',
            'data' => ['user' => $user->id, 'page' => 3, 'channel' => 'office'],
            'channel' => 'office',
        ], $this->onlyFrame());
        $this->assertSame(['boot', 'booted', 'show', 'unboot'], LedgerController::$steps);
    }

    public function test_a_boolean_sends_no_frame_of_its_own()
    {
        $this->assertNull($this->send('lobby.seat'));
        $this->connection->assertNothingSent();
    }

    public function test_an_event_needs_two_parts()
    {
        $this->assertNull($this->send('lobby.whoami.again'));

        $this->assertSame([
            'event' => 'lobby.whoami.again:error',
            'data' => ['message' => 'Event unknown', 'meta' => ['reported' => false]],
            'channel' => 'office',
        ], $this->onlyFrame());
    }

    public function test_an_unknown_method_is_refused()
    {
        $this->assertNull($this->send('lobby.missing'));

        $this->assertSame('lobby.missing:error', $this->onlyFrame()['event']);
        $this->assertSame('Event could not be handled', $this->onlyFrame()['data']['message']);
    }

    /** @dataProvider hooks */
    public function test_a_hook_that_returns_false_stops_the_message(string $hook, array $steps)
    {
        LedgerController::$stopAt = $hook;
        $this->connection->user = $this->user();

        $this->assertNull($this->send('ledger.show'));

        $this->connection->assertNothingSent();
        $this->assertSame($steps, LedgerController::$steps);
    }

    public static function hooks(): array
    {
        return [['boot', ['boot']], ['booted', ['boot', 'booted']]];
    }

    // Auth gate

    public function test_a_controller_without_need_auth_refuses_guests()
    {
        $this->send('ledger.show');

        $this->assertSame('ledger.show:error', $this->onlyFrame()['event']);
        $this->assertSame('Unauthorized', $this->onlyFrame()['data']['message']);
        $this->assertSame(['boot', 'unboot'], LedgerController::$steps);
    }

    public function test_the_configured_resolver_signs_in_by_authtoken()
    {
        $user = $this->user();
        config(['websockets.auth_resolver' => fn (string $token) => $token === 'good' ? $user : null]);

        $this->assertSame($user->id, $this->send('ledger.show', ['authtoken' => 'good'])['user']);
        $this->assertSame($user, $this->connection->user);
    }

    public function test_the_resolver_may_be_bound_in_the_container()
    {
        $user = $this->user();
        $this->app->instance('websockets.auth_resolver', fn (string $token) => $token === 'good' ? $user : null);

        $this->assertSame($user->id, $this->send('ledger.show', ['authtoken' => 'good'])['user']);
    }

    public function test_sanctum_tokens_work_without_a_resolver()
    {
        $user = $this->user();
        PersonalAccessToken::$users = ['1|token' => $user];

        $this->assertSame($user->id, $this->send('ledger.show', ['authtoken' => '1|token'])['user']);
    }

    public function test_an_unknown_token_stays_a_guest()
    {
        config(['websockets.auth_resolver' => fn () => null]);
        $this->app->instance('websockets.auth_resolver', fn () => null);

        $this->send('ledger.show', ['authtoken' => 'bad']);

        $this->assertSame('Unauthorized', $this->onlyFrame()['data']['message']);
    }

    /** @dataProvider protectedEvents */
    public function test_a_resolver_that_breaks_means_unauthorized(string $event)
    {
        config(['websockets.auth_resolver' => fn () => throw new \RuntimeException('no database')]);

        $this->send($event, ['authtoken' => 'good']);

        $this->assertSame($event . ':error', $this->onlyFrame()['event']);
        $this->assertSame('Unauthorized', $this->onlyFrame()['data']['message']);
    }

    public static function protectedEvents(): array
    {
        return ['native controller' => ['ledger.show'], 'attribute' => ['api-status.secret']];
    }

    public function test_the_parent_forgets_its_auth_state_when_the_child_signs_in()
    {
        $user = $this->user();
        config(['websockets.auth_resolver' => fn () => $user]);
        $ipc = new RecordingIpc;

        $this->send('ledger.show', ['authtoken' => 'good'], new MockConnectionSocketPair($this->connection, $ipc));

        $this->assertSame('C:DEL:authLoaded', $ipc->frames[0]);
        $this->assertSame($user->id, json_decode($ipc->frames[1], true)['data']['user']);
    }

    // Maintenance

    public function test_maintenance_refuses_everyone_but_admins()
    {
        cache()->put('platform:maintenance', true);

        $this->send('lobby.whoami');

        $this->assertSame('lobby.whoami:error', $this->onlyFrame()['event']);
        $this->assertTrue($this->onlyFrame()['data']['maintenance']);
        $this->assertSame(
            'We are performing scheduled maintenance and will be back shortly.',
            $this->onlyFrame()['data']['message']
        );

        $admin = $this->user();
        $admin->is_admin = true;
        $this->connection->user = $admin;
        $this->connection->resetEvents();
        $this->send('lobby.whoami');

        $this->assertSame('lobby.whoami:response', $this->onlyFrame()['event']);
    }

    public function test_maintenance_can_carry_its_own_message()
    {
        cache()->put('platform:maintenance', true);
        cache()->put('platform:maintenance:message', 'Back at 18:00');

        $this->send('lobby.whoami');

        $this->assertSame('Back at 18:00', $this->onlyFrame()['data']['message']);
    }

    public function test_a_broken_cache_does_not_block_the_socket()
    {
        $this->app->instance('cache', new class {
            public function get()
            {
                throw new \RuntimeException('cache down');
            }
        });

        $this->send('lobby.whoami');

        $this->assertSame('lobby.whoami:response', $this->onlyFrame()['event']);
    }

    public function test_the_maintenance_message_falls_back_when_the_cache_breaks_in_between()
    {
        $this->app->instance('cache', new class {
            public function get($key)
            {
                return $key === 'platform:maintenance' ? true : throw new \RuntimeException('cache down');
            }
        });

        $this->send('lobby.whoami');

        $this->assertStringStartsWith('We are performing scheduled maintenance', $this->onlyFrame()['data']['message']);
    }

    // Failures

    public function test_an_exception_is_logged_reported_and_answered()
    {
        $this->app->instance('sentry', $sentry = new FakeSentry);

        $this->assertNull($this->send('lobby.fail', ['authtoken' => 'secret', 'seat' => 4]));

        $this->assertSame([
            'message' => 'The database password is hunter2',
            'meta' => ['reported' => true],
        ], $this->onlyFrame()['data']);
        $this->assertSame('The database password is hunter2', $sentry->captured[0]->getMessage());
        $this->assertSame(['seat' => 4], $this->loggedLine('error', 'The database password')->context['data']);
    }

    public function test_a_validation_error_is_answered_but_not_reported()
    {
        $this->app->instance('sentry', $sentry = new FakeSentry);

        $this->send('lobby.check');

        $this->assertSame('lobby.check:error', $this->onlyFrame()['event']);
        $this->assertStringContainsString('email', $this->onlyFrame()['data']['message']);
        $this->assertSame([], $sentry->captured);
        $this->assertNotNull($this->loggedLine('info', 'WS validation failed'));
        $this->assertNull($this->loggedLine('error', ''));
    }

    // #[Websocket] methods of HTTP controllers

    public function test_a_tagged_method_signs_in_by_authtoken_and_reads_the_request()
    {
        $user = $this->user();
        config(['websockets.auth_resolver' => fn () => $user]);
        request()->replace([]);

        Controller::controll_message($this->connection, $this->channel, [
            'event' => 'api-status.secret',
            'data' => ['authtoken' => 'good', 'page' => 2],
            'channel' => 'office',
        ], $this->channelManager);

        // $key is nullable and was not sent.
        $this->assertSame(['user' => $user->id, 'key' => null, 'request' => 2], $this->onlyFrame()['data']);
    }

    public function test_a_tagged_method_answers_even_without_a_request()
    {
        $this->app->bind('request', fn () => throw new \RuntimeException('no request'));
        $this->app->forgetInstance('request');

        Controller::controll_message($this->connection, $this->channel, [
            'event' => 'api-status.index',
            'data' => [],
            'channel' => 'office',
        ], $this->channelManager);

        $this->assertSame(['status' => 'up'], $this->onlyFrame()['data']);
    }

    public function test_a_subclass_can_dispatch_to_a_magic_method()
    {
        $target = new class {
            public function __call($name, $arguments)
            {
                return [$name, $arguments];
            }
        };
        $this->app->instance($target::class, $target);

        $subclass = new class($this->connection, $this->channel, 'x.y', $this->channelManager) extends Controller {
            public static function dispatch($connection, array $target)
            {
                return self::dispatchHttpAttributeTarget($connection, ['event' => 'x.y', 'data' => ['a' => 1]], $target);
            }
        };

        $answer = $subclass::dispatch($this->connection, ['class' => $target::class, 'method' => 'report', 'needAuth' => false]);

        $this->assertSame(['report', []], $answer);
    }
}
