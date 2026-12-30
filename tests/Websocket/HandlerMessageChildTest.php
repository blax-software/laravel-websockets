<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use BlaxSoftware\LaravelWebSockets\Server\ChildProcesses;
use BlaxSoftware\LaravelWebSockets\Test\Mocks;
use BlaxSoftware\LaravelWebSockets\Test\Models\User;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\RecordsLogs;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\UsesAppControllers;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\FakeSentry;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\InProcessHandler;
use BlaxSoftware\LaravelWebSockets\Websocket\ConnectionSession;
use BlaxSoftware\LaravelWebSockets\Websocket\Handler;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a message child does between the fork and its exit, run in this process
 * (see InProcessHandler). The real fork: HandlerParentSideTest and
 * HandlerChildLifecycleTest.
 */
class HandlerMessageChildTest extends TestCase
{
    use RecordsLogs;
    use UsesAppControllers;

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('websockets.handlers.websocket', InProcessHandler::class);
    }

    public function setUp(): void
    {
        parent::setUp();

        ChildProcesses::flush();
        $this->useApp();
        $this->setHotReload(false);
        $this->recordLogs();
    }

    protected function tearDown(): void
    {
        $this->setHotReload(null);
        $this->forgetApp();

        parent::tearDown();
    }

    private function setHotReload(?bool $on): void
    {
        $flag = new \ReflectionProperty(Handler::class, 'hotReload');
        $flag->setAccessible(true);
        $flag->setValue(null, $on);
    }

    private function connection(): Mocks\Connection
    {
        return $this->newActiveConnection(['office'])->resetEvents();
    }

    /** Send a message and return the frames its child sent to the parent. */
    private function send(Mocks\Connection $connection, string $event, array $data = []): array
    {
        $this->wsHandler->onMessage($connection, new Mocks\Message([
            'event' => $event,
            'data' => $data,
            'channel' => 'office',
        ]));

        $this->assertTrue($this->wsHandler->ipc->closed, 'The child always closes its end');

        return $this->wsHandler->ipc->sent();
    }

    private function user(): User
    {
        return User::forceCreate(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'x']);
    }

    public function test_the_child_answers_and_exits()
    {
        $frames = $this->send($this->connection(), 'lobby.whoami', ['name' => 'Ada']);

        $this->assertSame([[
            'event' => 'lobby.whoami:response',
            'data' => ['user' => null, 'name' => 'Ada'],
            'channel' => 'office',
        ]], $frames);
        $this->assertSame(1, $this->wsHandler->exits);
        $this->assertSame(0, ChildProcesses::count(), 'Nothing after the exit runs in the child');
    }

    public function test_the_request_holds_only_this_message()
    {
        $connection = $this->connection();
        $this->send($connection, 'lobby.whoami', ['name' => 'Ada']);

        $this->assertNull($this->send($connection, 'lobby.whoami')[0]['data']['name']);
    }

    public function test_the_session_lasts_from_message_to_message()
    {
        $connection = $this->connection();
        // An app on Redis or files: the store outlives the reset in the child.
        config(['cache.default' => 'file', 'cache.stores.file.path' => static::runtimePath('cache')]);

        $this->assertSame(1, $this->send($connection, 'lobby.count')[0]['data']['count']);
        $this->assertSame(2, $this->send($connection, 'lobby.count')[0]['data']['count']);
        $this->assertSame(2, (new ConnectionSession($connection->socketId))->get('count'));
    }

    public function test_deferred_callbacks_run_after_the_answer()
    {
        if (! class_exists(DeferredCallbackCollection::class)) {
            require_once __DIR__ . '/Fixtures/DeferredCallbackCollectionStub.php';
        }

        $deferred = new class($this->wsHandler) {
            public ?int $framesBefore = null;

            public function __construct(private InProcessHandler $handler)
            {
            }

            public function invokeWhen(callable $when): void
            {
                if ($when('any callback')) {
                    $this->framesBefore = count($this->handler->ipc->frames);
                }
            }
        };
        $this->app->instance(DeferredCallbackCollection::class, $deferred);

        $this->send($this->connection(), 'lobby.whoami');

        $this->assertSame(1, $deferred->framesBefore);
    }

    // Who is signed in

    public function test_the_guard_knows_the_user_of_the_connection()
    {
        $connection = $this->connection();
        $connection->user = $user = $this->user();
        // A queued message forks later, when the guard is somebody else's.
        auth()->logout();

        $this->wsHandler->call('forkWithSocketPair', $connection, $this->channelManager->find('1234', 'office'), [
            'event' => 'lobby.whoami', 'data' => [], 'channel' => 'office',
        ]);

        $this->assertSame($user->id, $this->wsHandler->ipc->sent()[0]['data']['user']);
    }

    public function test_a_guest_does_not_inherit_the_user_of_another_connection()
    {
        $connection = $this->connection();
        auth()->setUser($this->user());

        $this->wsHandler->call('forkWithSocketPair', $connection, $this->channelManager->find('1234', 'office'), [
            'event' => 'lobby.whoami', 'data' => [], 'channel' => 'office',
        ]);

        $this->assertNull($this->wsHandler->ipc->sent()[0]['data']['user']);
    }

    public function test_a_user_the_guard_does_not_take_still_gets_an_answer()
    {
        $connection = $this->connection();
        $connection->user = (object) ['id' => 7];

        $this->wsHandler->call('forkWithSocketPair', $connection, $this->channelManager->find('1234', 'office'), [
            'event' => 'lobby.seat', 'data' => [], 'channel' => 'office',
        ]);

        $this->assertSame([], $this->wsHandler->ipc->sent(), 'lobby.seat returns true: no frame, no error');
    }

    // Database trouble

    public function test_a_lost_database_is_tried_again()
    {
        // The answer and the error that reports it both fail, once.
        $lost = new \RuntimeException('SQLSTATE[HY000] [2006] MySQL server has gone away');
        $this->wsHandler->sendFailures = [$lost, $lost];

        $frames = $this->send($this->connection(), 'lobby.whoami');

        $this->assertSame(['lobby.whoami:response'], array_column($frames, 'event'));
        $this->assertSame([500], $this->wsHandler->pauses);
    }

    public function test_after_two_retries_the_client_is_told()
    {
        $lost = new \RuntimeException('Broken', 0, new \RuntimeException('Too many connections'));
        $this->wsHandler->sendFailures = array_fill(0, 6, $lost);

        $frames = $this->send($this->connection(), 'lobby.whoami');

        $this->assertSame([['event' => 'lobby.whoami:error', 'data' => ['message' => 'Broken']]], $frames);
        $this->assertSame([500, 1000], $this->wsHandler->pauses);
        $this->assertNotNull($this->loggedLine('error', 'DB connection error persisted after 2 retries'));
        $this->assertSame(
            'lobby.whoami',
            $this->loggedLine('error', 'DB connection failure in child process')->context['event']
        );
    }

    public function test_a_reconnect_that_fails_counts_as_a_try()
    {
        config(['database.default' => 'not-configured']);
        $lost = new \RuntimeException('Connection refused');
        $this->wsHandler->sendFailures = [$lost, $lost];

        $frames = $this->send($this->connection(), 'lobby.whoami');
        config(['database.default' => 'sqlite']);

        $this->assertSame('Connection refused', $frames[0]['data']['message']);
        $this->assertSame([500, 1000], $this->wsHandler->pauses);
        $this->assertNotNull($this->loggedLine('error', 'DB reconnect failed on retry attempt 1'));
    }

    /** The controller catches its own exceptions, so the retry never sees them. */
    public function test_a_database_error_inside_a_controller_is_answered_not_retried()
    {
        $frames = $this->send($this->connection(), 'lobby.lostDatabase');

        $this->assertSame(['lobby.lostDatabase:error'], array_column($frames, 'event'));
        $this->assertStringContainsString('server has gone away', $frames[0]['data']['message']);
        $this->assertSame([], $this->wsHandler->pauses);
    }

    public function test_the_pause_before_a_retry_is_in_milliseconds()
    {
        $handler = new class($this->channelManager) extends Handler {
            public function pause(int $milliseconds): float
            {
                $start = microtime(true);
                $this->pauseBeforeRetry($milliseconds);

                return (microtime(true) - $start) * 1000;
            }
        };

        $this->assertGreaterThanOrEqual(5, $handler->pause(5));
    }

    // Exceptions that get past the controller

    /** @return \Throwable[] the answer fails, and the controller's report of that, too */
    private function escaping(\Throwable $exception): array
    {
        return [$exception, $exception];
    }

    public function test_an_escaped_exception_is_answered_and_reported()
    {
        $this->app->instance('sentry', $sentry = new FakeSentry);
        config(['websockets.crash_message' => 'Server error']);
        $this->wsHandler->sendFailures = $this->escaping($exception = new \RuntimeException('secret detail'));

        $frames = $this->send($this->connection(), 'lobby.whoami');

        $this->assertSame([['event' => 'lobby.whoami:error', 'data' => ['message' => 'Server error']]], $frames);
        // Once by the controller, once by the child; both before the exit.
        $this->assertSame([$exception, $exception], $sentry->captured);
        $this->assertSame(1, $sentry->flushes);
        $this->assertNull($this->loggedLine('error', 'DB connection failure'));
    }

    public function test_an_exception_the_app_does_not_report_stays_out_of_sentry()
    {
        $this->app->instance('sentry', $sentry = new FakeSentry);
        $this->wsHandler->sendFailures = $this->escaping(ValidationException::withMessages(['seat' => 'Taken']));

        $frames = $this->send($this->connection(), 'lobby.whoami');

        $this->assertSame('Taken', $frames[0]['data']['message']);
        $this->assertSame([], $sentry->captured);
    }

    public function test_reporting_that_breaks_does_not_stop_the_child()
    {
        $this->app->instance('sentry', $sentry = new FakeSentry(down: true));
        $this->app->bind(ExceptionHandler::class, fn () => throw new \RuntimeException('no handler'));
        // The controller does not report a validation error, only the child tries.
        $this->wsHandler->sendFailures = $this->escaping(ValidationException::withMessages(['seat' => 'Taken']));

        $frames = $this->send($this->connection(), 'lobby.whoami');

        $this->assertSame('Taken', $frames[0]['data']['message']);
        $this->assertSame(1, $sentry->flushes);
        $this->assertSame(1, $this->wsHandler->exits);
    }

    public function test_a_database_layer_that_breaks_on_disconnect_is_answered()
    {
        $connection = $this->connection();
        $database = DB::getFacadeRoot();
        DB::swap(new class {
            public function disconnect(): void
            {
                throw new \RuntimeException('driver crashed');
            }
        });

        $frames = $this->send($connection, 'lobby.whoami');
        DB::swap($database);

        $this->assertSame([['event' => 'lobby.whoami:error', 'data' => ['message' => 'driver crashed']]], $frames);
        $this->assertSame(1, $this->wsHandler->exits);
    }

    public function test_a_missing_redis_manager_does_not_stop_the_child()
    {
        $connection = $this->connection();
        $this->app->forgetInstance('redis');
        $this->app->bind('redis', fn () => throw new \RuntimeException('no redis'));

        $this->assertSame('lobby.whoami:response', $this->send($connection, 'lobby.whoami')[0]['event']);
    }

    // Hot reload

    public function test_hot_reload_reads_the_config_again()
    {
        $connection = $this->connection();
        $project = static::runtimePath('hot');
        (new Filesystem)->ensureDirectoryExists($project . '/config');
        file_put_contents($project . '/config/shop.php', "<?php return ['open' => true];");
        $this->app->setBasePath($project);
        $this->app->useAppPath(__DIR__ . '/Fixtures/app');
        config(['shop' => ['open' => false], 'websockets.hot_reload' => true]);
        $router = $this->app->make('router');
        // Read from the config again, like at the start of a server.
        $this->setHotReload(null);

        $this->assertSame('lobby.whoami:response', $this->send($connection, 'lobby.whoami')[0]['event']);

        $this->assertTrue(config('shop.open'));
        $this->assertNotSame($router, $this->app->make('router'));
    }

    public function test_a_config_file_that_breaks_does_not_stop_the_hot_reload()
    {
        $connection = $this->connection();
        $project = static::runtimePath('hot-broken');
        (new Filesystem)->ensureDirectoryExists($project . '/config');
        file_put_contents($project . '/config/shop.php', '<?php throw new RuntimeException("half saved");');
        $this->app->setBasePath($project);
        $this->app->useAppPath(__DIR__ . '/Fixtures/app');
        $this->setHotReload(true);

        $this->assertSame('lobby.whoami:response', $this->send($connection, 'lobby.whoami')[0]['event']);
        $this->assertNotNull($this->loggedLine('debug', 'Hot reload config refresh failed: half saved'));
    }
}
