<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Server;

use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;

/**
 * Bookkeeping for the fork-per-message children of `websockets:serve`.
 *
 * Every forked child inherits the server's listening socket. A child that
 * outlives the server (the ATC engine in learn-atc blocks its child for up to
 * two hours) kept the port bound, so the restarted server failed with
 * EADDRINUSE until that child died (#2465). Two independent guards:
 *
 *  - the parent tracks every child PID and, on shutdown, SIGTERMs the ones
 *    still running, waits a bounded grace period, SIGKILLs the survivors and
 *    reaps them ({@see terminateAll()});
 *  - the child closes its copy of the listening socket right after fork, so
 *    even a child that escapes the shutdown cannot hold the port
 *    ({@see prepareChild()}).
 *
 * State is static on purpose: the Handler forks, the StartServer command shuts
 * down, and both live in the same single-threaded server process.
 */
final class ChildProcesses
{
    /**
     * Running children of this process.
     *
     * @var array<int, array{event: ?string, started_at: float, on_exit: ?callable}>
     */
    private static array $children = [];

    /**
     * Listening sockets a forked child must close.
     *
     * @var resource[]
     */
    private static array $listeners = [];

    /**
     * Set once terminateAll() starts, so exit callbacks can tell a child
     * stopped by the shutdown from one that crashed.
     */
    private static bool $terminating = false;

    /**
     * Signals the server process installs handlers for. A forked child gets
     * the default dispositions back (see restoreDefaultSignals()).
     */
    private const SERVER_SIGNALS = ['SIGTERM', 'SIGINT', 'SIGCHLD'];

    /**
     * Record a freshly forked child.
     *
     * $onExit is called once with the raw wait status when the child is
     * reaped, or with null when it was reaped somewhere this registry could
     * not see (its status is then unknown).
     */
    public static function track(int $pid, ?string $event = null, ?callable $onExit = null): void
    {
        if ($pid <= 0) {
            return;
        }

        self::$children[$pid] = [
            'event' => $event,
            'started_at' => microtime(true),
            'on_exit' => $onExit,
        ];
    }

    /**
     * PIDs of the tracked children.
     *
     * @return int[]
     */
    public static function pids(): array
    {
        return array_keys(self::$children);
    }

    public static function count(): int
    {
        return count(self::$children);
    }

    /**
     * Reap every child that has already exited, without blocking.
     *
     * Safe from a SIGCHLD handler, a timer or the shutdown path: WNOHANG only
     * collects children that are gone. Untracked children are reaped too.
     *
     * @return int number of children reaped
     */
    public static function reapExited(): int
    {
        // Only without ext-pcntl.
        // @codeCoverageIgnoreStart
        if (! function_exists('pcntl_waitpid')) {
            return 0;
        }
        // @codeCoverageIgnoreEnd

        $reaped = 0;
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            $reaped++;
            self::finish($pid, $status);
        }

        return $reaped;
    }

    /**
     * Stop every tracked child that is still running.
     *
     * SIGTERM first, then poll for up to $graceSeconds, then SIGKILL whatever
     * is left and wait up to $killWaitSeconds for the kernel to finish it off.
     * Every child that exits is reaped. Blocks for at most
     * $graceSeconds + $killWaitSeconds, so call it only on shutdown.
     *
     * A PID is signalled only while waitpid() confirms it is still an unreaped
     * child of this process, and SIGCHLD is blocked meanwhile so no handler can
     * reap it between that check and the kill. A recycled PID that belongs to
     * another process is therefore never signalled.
     *
     * @return array{terminated: int, killed: int, remaining: int} children sent
     *         SIGTERM, children sent SIGKILL, children still alive at the end
     */
    public static function terminateAll(float $graceSeconds = 2.0, float $killWaitSeconds = 1.0): array
    {
        $stats = ['terminated' => 0, 'killed' => 0, 'remaining' => 0];

        // Only without ext-pcntl.
        // @codeCoverageIgnoreStart
        if (! function_exists('pcntl_waitpid')) {
            return $stats;
        }
        // @codeCoverageIgnoreEnd

        self::$terminating = true;

        $blocked = self::blockSigchld();

        try {
            self::reapExited();

            $running = self::stillRunning(self::pids());
            if ($running === []) {
                return $stats;
            }

            foreach ($running as $pid) {
                if (self::signal($pid, SIGTERM)) {
                    $stats['terminated']++;
                }
            }

            $running = self::waitForExit($running, $graceSeconds);

            if ($running !== []) {
                foreach ($running as $pid) {
                    if (self::signal($pid, SIGKILL)) {
                        $stats['killed']++;
                    }
                }

                $running = self::waitForExit($running, $killWaitSeconds);
            }

            $stats['remaining'] = count($running);

            return $stats;
        } finally {
            self::restoreSigmask($blocked);
        }
    }

    /**
     * Register a listening server whose socket forked children must close.
     *
     * Accepts a stream resource or a ReactPHP server object (Server,
     * SocketServer, SecureServer, TcpServer, UnixServer); for objects the
     * underlying stream is found through their private properties.
     *
     * @param  mixed  $server
     * @return bool whether a socket was found and registered
     */
    public static function registerListener($server): bool
    {
        $stream = self::findStream($server);

        if ($stream === null) {
            return false;
        }

        self::$listeners[(int) $stream] = $stream;

        return true;
    }

    public static function listenerCount(): int
    {
        return count(self::$listeners);
    }

    /**
     * Whether terminateAll() has started in this process.
     */
    public static function isTerminating(): bool
    {
        return self::$terminating;
    }

    /**
     * Run in a freshly forked child, before any handler code.
     *
     * Closes the child's copy of every registered listening socket, forgets
     * the parent's child bookkeeping (siblings are not this child's children),
     * gives the server's signals their default dispositions back and reseeds
     * the random number generator.
     *
     * @return int number of listening sockets closed
     */
    public static function prepareChild(?LoopInterface $loop = null): int
    {
        $closed = self::closeInheritedListeners($loop);

        self::$children = [];
        self::$terminating = false;

        self::restoreDefaultSignals();
        self::reseedRandom();

        return $closed;
    }

    /**
     * Give this process its own Mersenne Twister seed.
     *
     * A forked child inherits the parent's generator state. Once the server
     * has drawn a single mt_rand() (react/dns does for every DNS query id),
     * every message child continues from the same state, so mt_rand(), rand(),
     * array_rand(), shuffle() and str_shuffle() return the same values in each
     * one (learn-atc #3088: question.random served the same two questions in
     * turn). random_int() and random_bytes() use the OS CSPRNG and are not
     * affected.
     */
    public static function reseedRandom(): void
    {
        mt_srand();
    }

    /**
     * Close this process's copy of every registered listening socket.
     *
     * After fork() the child holds its own descriptor for the same kernel
     * socket. fclose() releases only that descriptor: the parent keeps
     * listening, and once the parent exits the port is free even if this
     * child is still running.
     *
     * The ReactPHP server object is deliberately NOT closed: close() pauses it,
     * which removes the stream from the event loop. The ext-ev / ext-event /
     * ext-uv loops keep their watch list in a kernel epoll set that a forked
     * child shares with the parent, so removing the socket there would stop
     * the PARENT from accepting connections. StreamSelectLoop keeps its watch
     * list in plain PHP arrays, so the stream is dropped from it first; a
     * closed stream left in it would break stream_select() should the child
     * ever run that loop.
     *
     * @return int number of sockets closed
     */
    public static function closeInheritedListeners(?LoopInterface $loop = null): int
    {
        $closed = 0;

        foreach (self::$listeners as $stream) {
            if (! is_resource($stream)) {
                continue;
            }

            if ($loop instanceof StreamSelectLoop) {
                $loop->removeReadStream($stream);
            }

            if (@fclose($stream)) {
                $closed++;
            }
        }

        self::$listeners = [];

        return $closed;
    }

    /**
     * Give the server's signals their default dispositions back.
     *
     * The child inherits the server's handlers. Under ext-ev they are libev C
     * handlers that only flag the signal for a loop the child never runs, so a
     * SIGTERM sent to the child did nothing. Under StreamSelectLoop with async
     * signals they ran the parent's shutdown closure inside the child.
     */
    public static function restoreDefaultSignals(): void
    {
        // Only without ext-pcntl.
        // @codeCoverageIgnoreStart
        if (! function_exists('pcntl_signal')) {
            return;
        }
        // @codeCoverageIgnoreEnd

        $signals = [];
        foreach (self::SERVER_SIGNALS as $name) {
            if (defined($name)) {
                $signals[] = constant($name);
            }
        }

        foreach ($signals as $signal) {
            @pcntl_signal($signal, SIG_DFL);
        }

        if (function_exists('pcntl_sigprocmask') && $signals !== []) {
            @pcntl_sigprocmask(SIG_UNBLOCK, $signals);
        }
    }

    /**
     * Whether a raw wait status describes an abnormal exit: killed by a
     * signal, or exited with a non-zero code (PHP exits with 255 after a
     * fatal error).
     */
    public static function exitedAbnormally(int $status): bool
    {
        if (pcntl_wifsignaled($status)) {
            return true;
        }

        return pcntl_wifexited($status) && pcntl_wexitstatus($status) !== 0;
    }

    /**
     * Forget all state. For tests.
     */
    public static function flush(): void
    {
        self::$children = [];
        self::$listeners = [];
        self::$terminating = false;
    }

    /**
     * @param  int[]  $pids
     * @return int[] the PIDs that are still running
     */
    private static function stillRunning(array $pids): array
    {
        $running = [];

        foreach ($pids as $pid) {
            $result = pcntl_waitpid($pid, $status, WNOHANG);

            if ($result === 0) {
                $running[] = $pid;
            } elseif ($result === $pid) {
                self::finish($pid, $status);
            } else {
                // -1: not (any longer) a child of this process, for example
                // reaped by code that bypassed this registry.
                self::finish($pid, null);
            }
        }

        return $running;
    }

    /**
     * @param  int[]  $pids
     * @return int[] the PIDs still running when the time ran out
     */
    private static function waitForExit(array $pids, float $seconds): array
    {
        $deadline = microtime(true) + max(0.0, $seconds);

        while (true) {
            $pids = self::stillRunning($pids);

            if ($pids === [] || microtime(true) >= $deadline) {
                return $pids;
            }

            usleep(20_000);
        }
    }

    private static function finish(int $pid, ?int $status): void
    {
        $entry = self::$children[$pid] ?? null;
        unset(self::$children[$pid]);

        if ($entry === null || $entry['on_exit'] === null) {
            return;
        }

        try {
            ($entry['on_exit'])($status);
        } catch (\Throwable) {
            // An exit callback must never break reaping or the shutdown.
        }
    }

    private static function signal(int $pid, int $signal): bool
    {
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, $signal);
        }

        // Only without ext-posix.
        return false; // @codeCoverageIgnore
    }

    /**
     * @return array<int>|null the previous mask, or null when nothing was blocked
     */
    private static function blockSigchld(): ?array
    {
        // Only without ext-pcntl.
        // @codeCoverageIgnoreStart
        if (! function_exists('pcntl_sigprocmask') || ! defined('SIGCHLD')) {
            return null;
        }
        // @codeCoverageIgnoreEnd

        $previous = [];

        return @pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD], $previous) ? $previous : null;
    }

    private static function restoreSigmask(?array $previous): void
    {
        if ($previous !== null) {
            @pcntl_sigprocmask(SIG_SETMASK, $previous);
        }
    }

    /**
     * Find the stream resource behind a ReactPHP server object.
     *
     * @param  mixed  $server
     * @return resource|null
     */
    private static function findStream($server, int $depth = 0)
    {
        if (is_resource($server)) {
            return get_resource_type($server) === 'stream' ? $server : null;
        }

        if (! is_object($server) || $depth > 4) {
            return null;
        }

        // TcpServer/UnixServer: $master. Server/SocketServer: $server.
        // SecureServer: $tcp. Ratchet's IoServer: $socket.
        foreach (['master', 'server', 'tcp', 'socket'] as $name) {
            $class = new \ReflectionObject($server);

            while ($class !== false && ! $class->hasProperty($name)) {
                $class = $class->getParentClass();
            }

            if ($class === false) {
                continue;
            }

            $property = $class->getProperty($name);
            if (PHP_VERSION_ID < 80100) {
                // PHP 8.0 only.
                $property->setAccessible(true); // @codeCoverageIgnore
            }

            if (! $property->isInitialized($server)) {
                continue;
            }

            $found = self::findStream($property->getValue($server), $depth + 1);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
