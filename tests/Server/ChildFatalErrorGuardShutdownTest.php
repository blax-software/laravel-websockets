<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Server;

use BlaxSoftware\LaravelWebSockets\Server\ChildFatalErrorGuard;
use PHPUnit\Framework\TestCase;

/**
 * The decisions of the guard, with the shutdown called by hand. That it works
 * in a process that really dies is in ChildFatalErrorGuardTest.
 */
class ChildFatalErrorGuardShutdownTest extends TestCase
{
    private const OUT_OF_MEMORY = 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 20480 bytes)';

    private string $memoryLimit;

    /** @var array[] */
    private array $reported = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->memoryLimit = ini_get('memory_limit');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memoryLimit);

        parent::tearDown();
    }

    private function guard(?callable $onFatal = null, int $reserve = 32768): ChildFatalErrorGuard
    {
        return ChildFatalErrorGuard::register($onFatal ?? function (array $error) {
            $this->reported[] = $error;
        }, $reserve);
    }

    private function error(int $type, string $message = 'boom'): array
    {
        return ['type' => $type, 'message' => $message, 'file' => 'handler.php', 'line' => 7];
    }

    public function test_a_fatal_error_is_reported_once()
    {
        $guard = $this->guard();
        $this->assertTrue($guard->isArmed());

        $guard->handleShutdown($this->error(E_ERROR));
        $guard->handleShutdown($this->error(E_ERROR));

        $this->assertSame([$this->error(E_ERROR)], $this->reported);
        $this->assertFalse($guard->isArmed());
    }

    public function test_errors_that_do_not_end_the_process_are_none_of_its_business()
    {
        error_clear_last();
        $guard = $this->guard();

        $guard->handleShutdown();
        $guard->handleShutdown($this->error(E_WARNING));
        $guard->handleShutdown($this->error(E_USER_ERROR));

        $this->assertSame([], $this->reported);
        $this->assertTrue($guard->isArmed());
        $guard->disarm();
    }

    public function test_a_disarmed_guard_reports_nothing()
    {
        $guard = $this->guard();
        $guard->disarm();

        $guard->handleShutdown($this->error(E_ERROR));

        $this->assertSame([], $this->reported);
    }

    public function test_a_failing_callback_stays_inside()
    {
        $calls = 0;
        $guard = $this->guard(function () use (&$calls) {
            $calls++;
            throw new \RuntimeException('socket closed');
        }, 0);

        $guard->handleShutdown($this->error(E_PARSE));

        $this->assertSame(1, $calls);
    }

    public function test_out_of_memory_leaves_the_callback_room_to_work()
    {
        // A limit the process is close to, as after the error.
        ini_set('memory_limit', (string) (memory_get_usage(true) + 4 * 1024 * 1024));

        $length = 0;
        $guard = $this->guard(function () use (&$length) {
            $length = strlen(str_repeat('x', 8 * 1024 * 1024));
        });
        $guard->handleShutdown($this->error(E_ERROR, self::OUT_OF_MEMORY));

        $this->assertSame(8 * 1024 * 1024, $length);
    }

    public function test_an_unlimited_process_stays_unlimited()
    {
        ini_set('memory_limit', '-1');

        $this->guard()->handleShutdown($this->error(E_ERROR, self::OUT_OF_MEMORY));

        $this->assertSame('-1', ini_get('memory_limit'));
        $this->assertCount(1, $this->reported);
    }
}
