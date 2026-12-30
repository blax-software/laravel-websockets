<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Commands;

/**
 * Thrown by a test to end a command that would run for ever.
 */
class StopWatching extends \Exception
{
}
