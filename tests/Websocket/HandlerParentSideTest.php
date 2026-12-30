<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use BlaxSoftware\LaravelWebSockets\Server\ChildProcesses;
use BlaxSoftware\LaravelWebSockets\Test\Mocks;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\RecordsLogs;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\RunsTheLoop;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\UsesAppControllers;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\FakeSentry;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\FlakyConnection;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\InProcessHandler;
use BlaxSoftware\LaravelWebSockets\Websocket\EventRegistry;
use Illuminate\Support\Facades\Log;

/**
 * The server's side of a message child, with real forks: relaying, the queue
 * behind max_concurrent_children, and everything that can break on the way.
 */
class HandlerParentSideTest extends TestCase
{
    use RecordsLogs;
    use RunsTheLoop;
    use UsesAppControllers;

    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('websockets.handlers.websocket', InProcessHandler::class);
        $app['config']->set('websockets.max_concurrent_children', 1);
    }

    public function setUp(): void
    {
        parent::setUp();

        ChildProcesses::flush();
        $this->useApp();
        EventRegistry::setSearchPaths([
            __DIR__ . '/Fixtures/InProcess' => __NAMESPACE__ . '\\Fixtures\\InProcess',
        ]);
        $this->wsHandler->forkForReal = true;
        $this->recordLogs();
    }

    protected function tearDown(): void
    {
        ChildProcesses::terminateAll(0.0, 1.0);
        ChildProcesses::flush();
        $this->forgetApp();

        parent::tearDown();
    }

    private function connection(): FlakyConnection
    {
        $connection = new FlakyConnection;
        $connection->httpRequest = $this->newConnection()->httpRequest;
        $this->wsHandler->onOpen($connection);
        $this->wsHandler->onMessage($connection, new Mocks\Message([
            'event' => 'websocket.subscribe',
            'data' => ['channel' => 'office'],
        ]));

        return $connection->resetEvents();
    }

    private function send(FlakyConnection $connection, string $event, array $data = []): void
    {
        $this->wsHandler->onMessage($connection, new Mocks\Message([
            'event' => $event,
            'data' => $data,
            'channel' => 'office',
        ]));
    }

    private function events(FlakyConnection $connection): array
    {
        return array_column($connection->sentData, 'event');
    }

    public function test_the_answer_of_a_real_child_reaches_the_client()
    {
        $connection = $this->connection();

        $this->send($connection, 'slow.nap');
        $this->runLoopUntil(fn () => $connection->sentData !== [] && ChildProcesses::count() === 0);

        $this->assertSame([[
            'event' => 'slow.nap:response',
            'data' => ['rested' => true],
            'channel' => 'office',
        ]], $connection->sentData);
        $this->assertNotNull($this->loggedLine('debug', 'IPC latency: '));
    }

    public function test_a_fatal_error_in_the_child_is_answered_by_the_child()
    {
        $connection = $this->connection();

        $this->send($connection, 'slow.fatal');
        $this->runLoopUntil(fn () => $connection->sentData !== [] && ChildProcesses::count() === 0);

        $this->assertSame([[
            'event' => 'slow.fatal:error',
            'data' => ['message' => 'Internal server error', 'meta' => ['reported' => true, 'fatal' => true]],
            'channel' => 'office',
        ]], $connection->sentData);
    }

    // max_concurrent_children = 1

    public function test_messages_over_the_limit_wait_for_their_turn()
    {
        $connection = $this->connection();

        foreach ([1, 2, 3] as $n) {
            $this->send($connection, 'slow.answer', ['n' => $n]);
        }
        $this->assertSame(1, $this->wsHandler->forkCalls);
        $this->assertSame(1, ChildProcesses::count());

        $this->runLoopUntil(fn () => count($connection->sentData) === 3);

        $this->assertSame([1, 2, 3], array_column(array_column($connection->sentData, 'data'), 'n'));
        $this->assertNotNull($this->loggedLine('warning', 'Fork concurrency limit reached (1)'));
        $this->assertNotNull($this->loggedLine('info', 'Deferred message queue: 1 remaining'));
    }

    public function test_a_waiting_message_of_a_vanished_socket_is_dropped()
    {
        $first = $this->connection();
        $vanished = $this->connection();
        $last = $this->connection();

        $this->send($first, 'slow.answer', ['n' => 1]);
        $this->send($vanished, 'slow.answer', ['n' => 2]);
        $this->send($last, 'slow.answer', ['n' => 3]);
        unset($vanished->app);

        $this->runLoopUntil(fn () => $last->sentData !== []);

        $vanished->assertNothingSent();
        $this->assertSame(2, $this->wsHandler->forkCalls);
    }

    public function test_a_failed_fork_gives_its_slot_back()
    {
        $connection = $this->connection();
        $this->wsHandler->forks = [-1];

        $this->send($connection, 'slow.answer', ['n' => 1]);
        $connection->assertNothingSent();
        $this->assertNotNull($this->loggedLine('error', 'Fork error'));

        $this->send($connection, 'slow.answer', ['n' => 2]);
        $this->runLoopUntil(fn () => $connection->sentData !== []);

        $this->assertSame(2, $connection->sentData[0]['data']['n']);
    }

    /** The slot was counted before the sockets: after max_concurrent_children failures nobody got an answer. */
    public function test_running_out_of_file_descriptors_costs_no_slot()
    {
        if (! function_exists('posix_setrlimit')) {
            $this->markTestSkipped('Needs posix_setrlimit() (PHP 8.3)');
        }

        $connection = $this->connection();
        $channel = $this->channelManager->find('1234', 'office');
        $limits = posix_getrlimit(POSIX_RLIMIT_NOFILE);
        $error = null;

        posix_setrlimit(POSIX_RLIMIT_NOFILE, 3, (int) $limits[1]);
        try {
            $this->wsHandler->call('forkWithSocketPair', $connection, $channel, ['event' => 'slow.answer']);
        } catch (\RuntimeException $error) {
        } finally {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, (int) $limits[0], (int) $limits[1]);
        }
        $this->assertNotNull($error);

        $this->send($connection, 'slow.answer', ['n' => 2]);

        $this->assertSame(1, $this->wsHandler->forkCalls, 'The next message starts at once');
        $this->runLoopUntil(fn () => $connection->sentData !== []);
    }

    // What breaks must not leave the event loop

    public function test_an_answer_that_cannot_be_delivered_is_reported_and_replaced()
    {
        $this->app->instance('sentry', $sentry = new FakeSentry);
        $connection = $this->connection();
        $connection->failures = 1;

        $this->send($connection, 'slow.answer', ['n' => 1]);
        $this->runLoopUntil(fn () => $connection->sentData !== []);

        $this->assertSame([[
            'event' => 'slow.answer:error',
            'data' => ['message' => 'Internal server error'],
            'channel' => 'office',
        ]], $connection->sentData);
        $this->assertSame('Broken pipe', $sentry->captured[0]->getMessage());
        $this->assertStringContainsString(
            'slow.answer:response',
            $this->loggedLine('error', 'handleChildData failed: Broken pipe')->context['data_preview']
        );
    }

    public function test_the_loop_survives_a_dead_client_and_a_dead_sentry()
    {
        $this->app->instance('sentry', $sentry = new FakeSentry(down: true));
        $connection = $this->connection();
        $connection->failures = 2;

        $this->send($connection, 'slow.answer', ['n' => 1]);
        $this->send($connection, 'slow.answer', ['n' => 2]);
        $this->runLoopUntil(fn () => $connection->sentData !== []);

        $this->assertCount(1, $sentry->captured);
        $this->assertSame(['slow.answer:response'], $this->events($connection));
    }

    public function test_the_loop_survives_a_queued_message_that_cannot_start()
    {
        $connection = $this->connection();
        $this->send($connection, 'slow.answer', ['n' => 1]);
        $this->send($connection, 'slow.answer', ['n' => 2]);
        $this->wsHandler->forks = [fn () => throw new \RuntimeException('no memory')];

        $this->runLoopUntil(fn () => $this->loggedLine('error', 'IPC onClose failed') !== null, 'the log line');

        $this->assertSame('IPC onClose failed: no memory', $this->loggedLine('error', 'IPC onClose')->message);
    }

    /** @dataProvider crashes */
    public function test_the_log_says_how_a_child_died(int $waitStatus, string $exit)
    {
        $channel = $this->channelManager->findOrCreate('1234', 'office');

        $this->wsHandler->call('replyForCrashedChild', $this->connection(), $channel, ['event' => 'slow.nap'], 77, $waitStatus);

        $this->assertSame(
            ['event' => 'slow.nap', 'pid' => 77, 'exit' => $exit],
            $this->loggedLine('error', 'Message child died without replying')->context
        );
    }

    /** Raw wait statuses: the signal is in the low byte, the exit code in the one above. */
    public static function crashes(): array
    {
        return ['killed' => [9, 'signal 9'], 'fatal error' => [255 << 8, 'exit code 255']];
    }

    public function test_the_reply_for_a_crashed_child_needs_neither_log_nor_client()
    {
        $connection = $this->connection();
        $channel = $this->channelManager->find('1234', 'office');
        Log::swap(new class {
            public function channel()
            {
                throw new \RuntimeException('disk full');
            }
        });

        // Raw wait status 9: killed by SIGKILL.
        $this->wsHandler->call('replyForCrashedChild', $connection, $channel, ['event' => 'slow.nap'], 1, 9);

        $this->assertSame([[
            'event' => 'slow.nap:error',
            'data' => ['message' => 'Internal server error', 'meta' => ['reported' => false]],
            'channel' => 'office',
        ]], $connection->sentData);

        $connection->failures = 1;
        $this->wsHandler->call('replyForCrashedChild', $connection, $channel, ['event' => 'slow.nap'], 1, 9);
        $this->assertCount(1, $connection->sentData);
    }
}
