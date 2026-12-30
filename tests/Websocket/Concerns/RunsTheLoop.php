<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns;

use BlaxSoftware\LaravelWebSockets\Server\ChildProcesses;

/**
 * Runs the event loop the way websockets:serve does, children reaped, until
 * something has happened.
 */
trait RunsTheLoop
{
    protected function runLoopUntil(callable $done, string $what = 'the expected frame', float $timeout = 5.0): void
    {
        $finished = false;

        $tick = $this->loop->addPeriodicTimer(0.005, function () use ($done, &$finished) {
            ChildProcesses::reapExited();

            if ($finished = (bool) $done()) {
                $this->loop->stop();
            }
        });
        $limit = $this->loop->addTimer($timeout, fn () => $this->loop->stop());

        $this->loop->run();

        $this->loop->cancelTimer($tick);
        $this->loop->cancelTimer($limit);

        $this->assertTrue($finished, "Waited {$timeout}s for {$what}.");
    }
}
