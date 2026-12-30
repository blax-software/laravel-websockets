<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures;

use BlaxSoftware\LaravelWebSockets\Channels\Channel;
use BlaxSoftware\LaravelWebSockets\Ipc\SocketPairIpc;
use BlaxSoftware\LaravelWebSockets\Websocket\Handler;
use Ratchet\ConnectionInterface;

/**
 * The real handler, with the message child running in this process: fork()
 * answers as it does in a child, and exitChild() comes back.
 */
class InProcessHandler extends Handler
{
    /** Answers of the next forks: a pid, or a callable that gives one. When empty: 0, the child. */
    public array $forks = [];

    public bool $forkForReal = false;

    public int $forkCalls = 0;

    public int $exits = 0;

    /** What the last message child sent. */
    public ?RecordingIpc $ipc = null;

    /** @var \Throwable[] thrown by the next sends of the next child */
    public array $sendFailures = [];

    /** @var int[] */
    public array $pauses = [];

    protected function fork(): int
    {
        $this->forkCalls++;

        if ($this->forks !== []) {
            $next = array_shift($this->forks);

            return is_callable($next) ? $next() : $next;
        }

        return $this->forkForReal ? parent::fork() : 0;
    }

    protected function exitChild(): void
    {
        if ($this->forkForReal) {
            parent::exitChild();
        }

        $this->exits++;
    }

    protected function runMessageChild(SocketPairIpc $ipc, ConnectionInterface $connection, Channel $channel, array $message): void
    {
        if (! $this->forkForReal) {
            $ipc = $this->ipc = new RecordingIpc($this->sendFailures);
        }

        parent::runMessageChild($ipc, $connection, $channel, $message);
    }

    protected function pauseBeforeRetry(int $milliseconds): void
    {
        $this->pauses[] = $milliseconds;

        parent::pauseBeforeRetry(0);
    }

    /** Call a protected method, as a consumer's subclass can. */
    public function call(string $method, mixed ...$arguments): mixed
    {
        return $this->{$method}(...$arguments);
    }
}
