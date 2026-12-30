<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures;

use BlaxSoftware\LaravelWebSockets\Ipc\SocketPairIpc;

/**
 * The child's end of the IPC without a socket: keeps what the parent would read.
 */
class RecordingIpc extends SocketPairIpc
{
    /** @var string[] */
    public array $frames = [];

    public bool $closed = false;

    /**
     * @param  \Throwable[]  $failures  thrown by the next sends, one each
     */
    public function __construct(public array $failures = [])
    {
    }

    public function setupChild(): void
    {
    }

    public function sendToParent(string $data): bool
    {
        if ($failure = array_shift($this->failures)) {
            throw $failure;
        }

        $this->frames[] = $data;

        return true;
    }

    public function closeChild(): void
    {
        $this->closed = true;
    }

    /** The frames decoded. */
    public function sent(): array
    {
        return array_map(fn (string $frame) => json_decode($frame, true), $this->frames);
    }
}
