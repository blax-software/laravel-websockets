<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures;

class FakeSentry
{
    /** @var \Throwable[] */
    public array $captured = [];

    public int $flushes = 0;

    public function __construct(public bool $down = false)
    {
    }

    public function captureException(\Throwable $exception): void
    {
        $this->captured[] = $exception;
        $this->failWhenDown();
    }

    public function flush(): void
    {
        $this->flushes++;
        $this->failWhenDown();
    }

    private function failWhenDown(): void
    {
        if ($this->down) {
            throw new \RuntimeException('Sentry is down');
        }
    }
}
