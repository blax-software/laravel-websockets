<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Commands;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\Concerns\InteractsWithTime;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

trait RunsConsoleCommands
{
    use InteractsWithTime;

    /** @var string[] level: message */
    protected array $logged = [];

    protected ?int $exitCode = null;

    protected BufferedOutput $console;

    /**
     * Run a command and return what it printed. With a command object, that
     * object runs instead of the registered one of the same name.
     */
    protected function runCommand($command, array $arguments = [], bool $verbose = false): string
    {
        $this->console = new BufferedOutput(
            $verbose ? OutputInterface::VERBOSITY_VERBOSE : OutputInterface::VERBOSITY_NORMAL
        );
        $kernel = $this->app->make(Kernel::class);

        if (is_object($command)) {
            $kernel->registerCommand($command);
            $command = $command->getName();
        }

        $this->exitCode = $kernel->call($command, $arguments, $this->console);

        return $this->console->fetch();
    }

    protected function collectLogs(): void
    {
        Event::listen(MessageLogged::class, function ($event) {
            $this->logged[] = "{$event->level}: {$event->message}";
        });
    }
}
