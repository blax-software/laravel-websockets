<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Websocket;

use BlaxSoftware\LaravelWebSockets\Server\ChildProcesses;

/**
 * Parent-side view of one forked message child: did it answer, and how did it
 * end?
 *
 * When a child exits abnormally (killed by a signal, or a non-zero exit after
 * a fatal error) without having sent a final `<event>:response` or
 * `<event>:error` frame, the client would wait forever. The crash callback
 * then sends the error frame in the child's place.
 *
 * The verdict waits for BOTH the end of the IPC stream and the reaped exit
 * status. A SIGCHLD reaper can collect the child before the loop has read the
 * child's last frames, so deciding at reap time alone would send an `:error`
 * ahead of a `:response` that is still in the socket buffer.
 */
final class ChildMessageOutcome
{
    /** @var string[] */
    private array $finalFramePrefixes;

    private bool $replied = false;

    private bool $streamClosed = false;

    private bool $exited = false;

    private ?int $status = null;

    private bool $settled = false;

    /** @var \Closure(int): void */
    private \Closure $onCrash;

    /**
     * @param  callable(int): void  $onCrash  receives the raw wait status
     */
    public function __construct(string $event, callable $onCrash)
    {
        $this->finalFramePrefixes = [
            '{"event":' . json_encode($event . ':response'),
            '{"event":' . json_encode($event . ':error'),
        ];
        $this->onCrash = \Closure::fromCallable($onCrash);
    }

    /**
     * Inspect a frame the child sent. Final frames for this message are
     * encoded by the controller with "event" as the first key.
     */
    public function frameReceived(mixed $data): void
    {
        if ($this->replied || ! is_string($data)) {
            return;
        }

        foreach ($this->finalFramePrefixes as $prefix) {
            if (str_starts_with($data, $prefix)) {
                $this->replied = true;

                return;
            }
        }
    }

    public function streamClosed(): void
    {
        $this->streamClosed = true;
        $this->settle();
    }

    /**
     * @param  int|null  $status  raw wait status, or null when unknown
     */
    public function exited(?int $status): void
    {
        $this->exited = true;
        $this->status = $status;
        $this->settle();
    }

    public function replied(): bool
    {
        return $this->replied;
    }

    private function settle(): void
    {
        if ($this->settled || ! $this->streamClosed || ! $this->exited) {
            return;
        }

        $this->settled = true;

        if ($this->replied || $this->status === null || ! ChildProcesses::exitedAbnormally($this->status)) {
            return;
        }

        ($this->onCrash)($this->status);
    }
}
