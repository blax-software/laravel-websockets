<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Ipc;

use BlaxSoftware\LaravelWebSockets\Ipc\SocketPairIpc;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Factory as LoopFactory;

/**
 * The child's end without a fork, and what happens when an end breaks.
 */
class SocketPairIpcChildSideTest extends TestCase
{
    public function test_a_child_whose_parent_is_gone_gets_false_not_a_warning()
    {
        $ipc = SocketPairIpc::create(LoopFactory::create());
        $ipc->setupChild();

        $this->assertFalse($ipc->sendToParent('anyone there?'));

        $ipc->closeChild();
    }

    public function test_the_parent_side_is_set_up_once()
    {
        $ipc = SocketPairIpc::create(LoopFactory::create());
        $ipc->setupParent(fn () => null);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('IPC already configured');

        $ipc->setupParent(fn () => null);
    }

    public function test_the_child_side_is_set_up_once()
    {
        $ipc = SocketPairIpc::create(LoopFactory::create());
        $ipc->setupChild();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('IPC already configured');

        $ipc->setupChild();
    }

    public function test_a_frame_cut_off_by_the_end_of_the_child_is_still_delivered()
    {
        $loop = LoopFactory::create();
        $ipc = SocketPairIpc::create($loop);

        $pid = pcntl_fork();
        if ($pid === 0) {
            $frame = "whole\n\ncut off";
            socket_write($ipc->getChildSocket(), $frame, strlen($frame));
            posix_kill(getmypid(), SIGKILL);
        }

        $received = [];
        $ipc->setupParent(function (string $frame) use (&$received) {
            $received[] = $frame;
        }, function () use (&$received) {
            $received[] = '(closed)';
        });
        $loop->addTimer(5, fn () => $loop->stop());
        $loop->futureTick(function () use ($loop, &$received) {
            $check = function () use ($loop, &$received, &$check) {
                end($received) === '(closed)' ? $loop->stop() : $loop->addTimer(0.005, $check);
            };
            $check();
        });
        $loop->run();
        pcntl_waitpid($pid, $status);

        $this->assertSame(['whole', 'cut off', '(closed)'], $received);
    }

    public function test_the_child_socket_is_there_before_the_fork()
    {
        $ipc = SocketPairIpc::create(LoopFactory::create());

        $this->assertSame(5, socket_write($ipc->getChildSocket(), 'hello', 5));
    }

    public function test_running_out_of_file_descriptors_is_an_exception()
    {
        if (! function_exists('posix_setrlimit')) {
            $this->markTestSkipped('Needs posix_setrlimit() (PHP 8.3)');
        }

        $loop = LoopFactory::create();
        SocketPairIpc::create($loop);
        $limits = posix_getrlimit(POSIX_RLIMIT_NOFILE);
        $error = null;

        posix_setrlimit(POSIX_RLIMIT_NOFILE, 3, (int) $limits[1]);
        try {
            SocketPairIpc::create($loop);
        } catch (\Throwable $error) {
        } finally {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, (int) $limits[0], (int) $limits[1]);
        }

        $this->assertInstanceOf(\RuntimeException::class, $error);
        $this->assertSame('Failed to create socket pair: Too many open files', $error->getMessage());
    }
}
