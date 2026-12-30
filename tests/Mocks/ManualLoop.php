<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Mocks;

use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\EventLoop\Timer\Timer;
use React\EventLoop\TimerInterface;

/**
 * An event loop whose clock and signals belong to the test: streams and ticks
 * run for real, timers fire on advance() and signal handlers on signal().
 */
class ManualLoop implements LoopInterface
{
    private StreamSelectLoop $loop;

    private float $now = 0.0;

    /** @var array<int, array{timer: Timer, due: float}> */
    private array $timers = [];

    /** @var array<int, callable[]> */
    private array $signals = [];

    public int $stops = 0;

    public function __construct()
    {
        $this->loop = new StreamSelectLoop();
    }

    /**
     * Let $seconds pass and fire every timer that comes due, in order.
     */
    public function advance(float $seconds): void
    {
        $end = $this->now + $seconds;

        while (true) {
            $next = null;
            foreach ($this->timers as $id => $entry) {
                if ($entry['due'] <= $end && ($next === null || $entry['due'] < $this->timers[$next]['due'])) {
                    $next = $id;
                }
            }

            if ($next === null) {
                break;
            }

            $timer = $this->timers[$next]['timer'];
            $this->now = $this->timers[$next]['due'];

            if ($timer->isPeriodic()) {
                $this->timers[$next]['due'] += $timer->getInterval();
            } else {
                unset($this->timers[$next]);
            }

            ($timer->getCallback())($timer);
        }

        $this->now = $end;
    }

    /**
     * Deliver a signal to the handlers registered for it.
     */
    public function signal(int $signal): void
    {
        foreach ($this->signals[$signal] ?? [] as $listener) {
            $listener($signal);
        }
    }

    public function addTimer($interval, $callback)
    {
        return $this->remember(new Timer($interval, $callback, false));
    }

    public function addPeriodicTimer($interval, $callback)
    {
        return $this->remember(new Timer($interval, $callback, true));
    }

    private function remember(Timer $timer): Timer
    {
        $this->timers[spl_object_id($timer)] = ['timer' => $timer, 'due' => $this->now + $timer->getInterval()];

        return $timer;
    }

    public function cancelTimer(TimerInterface $timer)
    {
        unset($this->timers[spl_object_id($timer)]);
    }

    public function addSignal($signal, $listener)
    {
        $this->signals[$signal][] = $listener;
    }

    public function removeSignal($signal, $listener)
    {
        $this->signals[$signal] = array_filter(
            $this->signals[$signal] ?? [],
            fn ($known) => $known !== $listener
        );
    }

    public function addReadStream($stream, $listener)
    {
        $this->loop->addReadStream($stream, $listener);
    }

    public function addWriteStream($stream, $listener)
    {
        $this->loop->addWriteStream($stream, $listener);
    }

    public function removeReadStream($stream)
    {
        $this->loop->removeReadStream($stream);
    }

    public function removeWriteStream($stream)
    {
        $this->loop->removeWriteStream($stream);
    }

    public function futureTick($listener)
    {
        $this->loop->futureTick($listener);
    }

    public function run()
    {
        $this->loop->run();
    }

    public function stop()
    {
        $this->stops++;
        $this->loop->stop();
    }
}
