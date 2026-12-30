<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures;

use Illuminate\Contracts\Debug\ExceptionHandler;

/**
 * Keeps the fatal error a test provokes out of the test output.
 */
class QuietExceptionHandler implements ExceptionHandler
{
    public function report(\Throwable $e)
    {
    }

    public function shouldReport(\Throwable $e)
    {
        return false;
    }

    public function render($request, \Throwable $e)
    {
    }

    public function renderForConsole($output, \Throwable $e)
    {
    }
}
