<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\InProcess;

use BlaxSoftware\LaravelWebSockets\Attributes\Websocket;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\QuietExceptionHandler;
use Illuminate\Contracts\Debug\ExceptionHandler;

/**
 * Events for real message children: slow.nap, slow.fatal, slow.answer.
 */
class SlowController
{
    /** Longer than the 10 ms from which the parent notes the latency. */
    #[Websocket]
    public function nap(): array
    {
        usleep(20_000);

        return ['rested' => true];
    }

    /** A fatal error: no catch block runs. */
    #[Websocket]
    public function fatal(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
        app()->instance(ExceptionHandler::class, new QuietExceptionHandler);

        eval('function ws_broadcast() {}');
    }

    #[Websocket]
    public function answer(int $n): array
    {
        return ['n' => $n];
    }
}
