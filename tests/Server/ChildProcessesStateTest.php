<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Server;

use BlaxSoftware\LaravelWebSockets\Server\ChildProcesses;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;

/**
 * The bookkeeping of ChildProcesses, called in this process. What it does to a
 * real child is in ChildProcessesTest.
 */
class ChildProcessesStateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required');
        }

        ChildProcesses::flush();
    }

    protected function tearDown(): void
    {
        ChildProcesses::flush();
        ChildProcesses::restoreDefaultSignals();

        parent::tearDown();
    }

    public function test_a_failed_fork_is_not_tracked()
    {
        ChildProcesses::track(-1, 'chat.message');
        ChildProcesses::track(0, 'chat.message');

        $this->assertSame([], ChildProcesses::pids());
    }

    public function test_a_prepared_child_has_no_listeners_siblings_or_server_signals()
    {
        $loop = new StreamSelectLoop;
        $open = stream_socket_server('tcp://127.0.0.1:0');
        $closed = stream_socket_server('tcp://127.0.0.1:0');
        $accepted = 0;
        $loop->addReadStream($open, function () use (&$accepted) {
            $accepted++;
        });
        $this->assertTrue(ChildProcesses::registerListener($open));
        $this->assertTrue(ChildProcesses::registerListener($closed));
        fclose($closed);
        ChildProcesses::track(PHP_INT_MAX, 'sibling');
        pcntl_signal(SIGTERM, fn () => $this->fail('The handler of the server ran in the child.'));

        $this->assertSame(1, ChildProcesses::prepareChild($loop));

        $this->assertFalse(is_resource($open));
        $this->assertSame(0, ChildProcesses::listenerCount());
        $this->assertSame(0, ChildProcesses::count());
        $this->assertFalse(ChildProcesses::isTerminating());
        $this->assertSame(SIG_DFL, pcntl_signal_get_handler(SIGTERM));

        // A closed stream left in the loop would break stream_select().
        $loop->run();
        $this->assertSame(0, $accepted);
    }

    public function test_a_failing_exit_callback_does_not_stop_the_reaping()
    {
        $pids = [];
        $exited = [];
        foreach ([1, 2] as $number) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                posix_kill(getmypid(), SIGKILL);
            }
            $pids[] = $pid;
            ChildProcesses::track($pid, 'chat.message', function () use (&$exited, $number) {
                $exited[] = $number;
                throw new \RuntimeException('callback failed');
            });
        }

        ChildProcesses::terminateAll(2.0);

        sort($exited);
        $this->assertSame([1, 2], $exited);
        $this->assertSame(0, ChildProcesses::count());
        $this->assertSame(-1, pcntl_waitpid($pids[0], $status, WNOHANG));
    }

    public function test_it_looks_past_unset_properties_for_the_listening_socket()
    {
        $stream = stream_socket_server('tcp://127.0.0.1:0');
        $server = new class($stream) {
            /** Not initialised yet. */
            protected \stdClass $master;

            private $socket;

            public function __construct($socket)
            {
                $this->socket = $socket;
            }
        };

        $this->assertTrue(ChildProcesses::registerListener($server));
        ChildProcesses::closeInheritedListeners();
        $this->assertFalse(is_resource($stream));

        $this->assertFalse(ChildProcesses::registerListener(new \stdClass));
        $this->assertFalse(ChildProcesses::registerListener('tcp://127.0.0.1:6001'));
    }
}
