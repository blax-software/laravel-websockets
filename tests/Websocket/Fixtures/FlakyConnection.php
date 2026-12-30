<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures;

use BlaxSoftware\LaravelWebSockets\Test\Mocks\Connection;

/**
 * A client whose socket refuses the next $failures frames.
 */
class FlakyConnection extends Connection
{
    public int $failures = 0;

    public function send($data)
    {
        if ($this->failures > 0) {
            $this->failures--;

            throw new \RuntimeException('Broken pipe');
        }

        parent::send($data);
    }
}
