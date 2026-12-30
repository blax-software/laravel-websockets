<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures;

use Clue\React\Redis\Factory;

/**
 * Notes where the channel manager wants to connect. The clients are lazy, so
 * nothing is dialled.
 */
class RecordingRedisFactory extends Factory
{
    /** @var string[] */
    public static array $targets = [];

    public function createLazyClient($target)
    {
        self::$targets[] = $target;

        return parent::createLazyClient($target);
    }
}
