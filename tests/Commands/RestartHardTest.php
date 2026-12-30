<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Commands;

use BlaxSoftware\LaravelWebSockets\Console\Commands\RestartHard;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;

/**
 * Every process signalled here was started by the test: the --pattern is a
 * random marker that only their command lines carry.
 */
class RestartHardTest extends TestCase
{
    use RunsConsoleCommands;

    private string $marker;

    /** @var resource[] */
    private array $processes = [];

    public function setUp(): void
    {
        parent::setUp();

        if (trim((string) shell_exec('command -v pgrep')) === '') {
            $this->markTestSkipped('pgrep is required');
        }

        $this->marker = 'lws-restart-hard-' . bin2hex(random_bytes(8));
        $this->collectLogs();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process, SIGKILL);
            proc_close($process);
        }

        parent::tearDown();
    }

    /** Start a stand-in for `artisan websockets:serve` and return its pid. */
    private function startProcess(string $code = ''): int
    {
        $process = proc_open(
            [PHP_BINARY, '-n', '-r', $code . 'echo "up"; sleep(30);', $this->marker],
            [1 => ['pipe', 'w']],
            $pipes
        );
        $this->processes[] = $process;
        $this->assertSame('up', fread($pipes[1], 2));

        return proc_get_status($process)['pid'];
    }

    private function signalThatEnded($process): int
    {
        for ($i = 0; $i < 100; $i++) {
            $status = proc_get_status($process);
            if (! $status['running']) {
                return $status['termsig'];
            }
            usleep(10_000);
        }

        $this->fail('The process still runs.');
    }

    public function test_it_ends_the_server_and_waits_for_its_successor()
    {
        $old = $this->startProcess();
        $new = null;
        $endedBy = null;

        // The supervisor: starts the next server once the old one is gone.
        $command = new RestartHardWithClock(function () use (&$new, &$endedBy) {
            $endedBy = $this->signalThatEnded($this->processes[0]);
            $new = $this->startProcess();
        });

        $output = $this->runCommand($command, ['--pattern' => $this->marker]);

        $this->assertSame(0, $this->exitCode);
        $this->assertSame(SIGTERM, $endedBy);
        $this->assertStringContainsString("WebSocket restarted: PID {$old} -> {$new}", $output);
        $this->assertContains('info: Hard restart confirmed', $this->logged);
    }

    public function test_it_reports_when_no_successor_shows_up_in_time()
    {
        $this->startProcess();
        $waits = 0;
        $command = new RestartHardWithClock(function (int $microseconds) use (&$waits) {
            $waits++;
            $this->travel($microseconds / 1000)->milliseconds();
        });
        $this->travelTo(now());

        $output = $this->runCommand($command, ['--pattern' => $this->marker, '--timeout' => 3, '--signal' => 'kill']);

        $this->assertSame(SIGKILL, $this->signalThatEnded($this->processes[0]));
        $this->assertSame(0, $this->exitCode);
        $this->assertSame(6, $waits, 'Half-second steps for three seconds.');
        $this->assertStringContainsString('Did not observe a new PID within 3s', $output);
        $this->assertContains('warning: Hard restart unconfirmed within timeout', $this->logged);
    }

    public function test_there_is_nothing_to_do_without_a_running_server()
    {
        $output = $this->runCommand('websocket:restart-hard', ['--pattern' => $this->marker]);

        $this->assertSame(0, $this->exitCode);
        $this->assertStringContainsString('nothing to restart', $output);
    }

    public function test_it_never_signals_itself()
    {
        $title = cli_get_process_title();
        if (! @cli_set_process_title($this->marker)) {
            $this->markTestSkipped('The process title cannot be changed here.');
        }

        try {
            $output = $this->runCommand('websocket:restart-hard', ['--pattern' => $this->marker]);
        } finally {
            cli_set_process_title($title);
        }

        $this->assertStringContainsString('nothing to restart', $output);
    }

    public function test_an_unknown_signal_is_refused_and_nothing_is_signalled()
    {
        $this->startProcess();

        $output = $this->runCommand('websocket:restart-hard', ['--pattern' => $this->marker, '--signal' => 'HUP']);

        $this->assertSame(1, $this->exitCode);
        $this->assertStringContainsString("Unsupported signal 'HUP'", $output);
        $this->assertTrue(proc_get_status($this->processes[0])['running']);
    }

    public function test_it_fails_when_the_signal_cannot_be_delivered()
    {
        // The server ends between the lookup and the signal.
        $gone = $this->startProcess();
        proc_terminate($this->processes[0], SIGKILL);
        $this->signalThatEnded($this->processes[0]);

        $command = new RestartHardWithClock(fn () => null);
        $command->pid = $gone;
        $output = $this->runCommand($command);

        $this->assertSame(1, $this->exitCode);
        $this->assertStringContainsString('posix_kill failed: No such process', $output);
        $this->assertContains('error: Hard restart failed: posix_kill error', $this->logged);
    }
}

class RestartHardWithClock extends RestartHard
{
    public ?int $pid = null;

    public function __construct(callable $onWait)
    {
        parent::__construct();

        $this->usleep = $onWait;
    }

    protected function findPid(string $pattern): ?int
    {
        return $this->pid ?? parent::findPid($pattern);
    }
}
