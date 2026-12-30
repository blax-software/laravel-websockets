<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

/**
 * Keeps every log line of a test, whatever its channel.
 */
trait RecordsLogs
{
    /** @var MessageLogged[] */
    protected array $logged = [];

    protected function recordLogs(): void
    {
        $this->logged = [];

        Event::listen(MessageLogged::class, function (MessageLogged $line) {
            $this->logged[] = $line;
        });
    }

    protected function loggedLine(string $level, string $start): ?MessageLogged
    {
        foreach ($this->logged as $line) {
            if ($line->level === $level && str_starts_with((string) $line->message, $start)) {
                return $line;
            }
        }

        return null;
    }
}
