<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Server;

/**
 * Lets a forked message child answer even when it dies of a fatal error.
 *
 * A fatal error (out of memory, E_ERROR, E_PARSE, E_CORE_ERROR,
 * E_COMPILE_ERROR) skips every catch block, so the child exited without
 * sending the `:error` frame and the client waited forever (#1462). The guard
 * registers a shutdown function in the child; while it is armed and the last
 * error is fatal, it calls the callback, which sends a pre-encoded frame.
 *
 * Shutdown functions run in registration order, so the application's own
 * fatal handler (Laravel's HandleExceptions, inherited from the server
 * process) reports the error first. If that handler dies of a second fatal
 * error or calls exit(), this one never runs; the parent then notices the
 * abnormal exit status instead (see ChildMessageOutcome).
 */
final class ChildFatalErrorGuard
{
    public const FATAL_ERROR_TYPES = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];

    /**
     * Extra memory_limit headroom granted to the callback after an
     * out-of-memory fatal error, so writing the frame cannot fail the same way.
     */
    private const OOM_HEADROOM_BYTES = 16 * 1024 * 1024;

    private bool $armed = true;

    /** @var \Closure(array): void */
    private \Closure $onFatal;

    /**
     * Memory released before the callback runs.
     */
    private ?string $reserve;

    private function __construct(callable $onFatal, int $reserveBytes)
    {
        $this->onFatal = \Closure::fromCallable($onFatal);
        $this->reserve = $reserveBytes > 0 ? str_repeat("\0", $reserveBytes) : null;
    }

    /**
     * Register the guard in the current (child) process. It starts armed.
     *
     * @param  callable(array{type: int, message: string, file: string, line: int}): void  $onFatal
     */
    public static function register(callable $onFatal, int $reserveBytes = 32768): self
    {
        $guard = new self($onFatal, $reserveBytes);

        register_shutdown_function([$guard, 'handleShutdown']);

        return $guard;
    }

    /**
     * Stop reacting to fatal errors, for example once the handler has replied
     * or a catch block has already sent its own error frame.
     */
    public function disarm(): void
    {
        $this->armed = false;
        $this->reserve = null;
    }

    public function isArmed(): bool
    {
        return $this->armed;
    }

    /**
     * @internal called by PHP at shutdown
     *
     * @param  array{type: int, message: string, file: string, line: int}|null  $error  the error to react to, the last one by default
     */
    public function handleShutdown(?array $error = null): void
    {
        if (! $this->armed) {
            return;
        }

        $error ??= error_get_last();

        if ($error === null || ! in_array($error['type'], self::FATAL_ERROR_TYPES, true)) {
            return;
        }

        $this->armed = false;
        $this->reserve = null;

        if (str_starts_with((string) $error['message'], 'Allowed memory size')) {
            $this->raiseMemoryLimit();
        }

        try {
            ($this->onFatal)($error);
        } catch (\Throwable) {
            // The child is dying; there is nobody left to tell.
        }
    }

    private function raiseMemoryLimit(): void
    {
        $limit = (string) ini_get('memory_limit');

        if ($limit === '' || $limit === '-1') {
            return;
        }

        @ini_set('memory_limit', (string) (memory_get_usage(true) + self::OOM_HEADROOM_BYTES));
    }
}
