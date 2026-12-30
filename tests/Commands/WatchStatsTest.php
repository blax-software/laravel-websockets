<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Commands;

use BlaxSoftware\LaravelWebSockets\Console\Commands\WatchStats;
use BlaxSoftware\LaravelWebSockets\Services\WebsocketService;
use BlaxSoftware\LaravelWebSockets\Test\Models\User;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;

class WatchStatsTest extends TestCase
{
    use RunsConsoleCommands;

    private const HIDE_CURSOR = "\033[?25l";

    private const SHOW_CURSOR = "\033[?25h";

    public function setUp(): void
    {
        parent::setUp();

        WebsocketService::resetAllTracking();
        $this->travelTo(now()->setDateTime(2026, 5, 5, 14, 33, 35));
    }

    protected function tearDown(): void
    {
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_async_signals(false);

        parent::tearDown();
    }

    /** Run until the command has waited $rounds times and return the screen. */
    private function watch(array $arguments = [], bool $verbose = false, ?callable $onWait = null): string
    {
        $command = new WatchStatsUntilStopped($onWait ?? function () {
            throw new StopWatching;
        });

        try {
            $this->runCommand($command, $arguments, $verbose);
            $this->fail('The command watches until it is interrupted.');
        } catch (StopWatching) {
            return $this->console->fetch();
        }
    }

    public function test_it_shows_the_counts_and_refreshes_every_second()
    {
        cache()->forever('ws_active_channels', ['websocket', 'chat']);
        cache()->forever('ws_channel_connections_websocket', ['1.1', '2.2', '3.3']);
        cache()->forever('ws_channel_connections_chat', ['1.1']);
        // One user with two sockets, and a second user.
        cache()->forever('ws_socket_authed_users', ['1.1' => 7, '2.2' => 7, '3.3' => 8]);

        $waits = [];
        $screen = $this->watch([], false, function ($seconds) use (&$waits) {
            $waits[] = $seconds;
            cache()->forever('ws_channel_connections_chat', []);
            if (count($waits) === 2) {
                throw new StopWatching;
            }
        });

        $this->assertSame([1, 1], $waits);
        $screens = explode("\033[2J\033[H", $screen);
        $this->assertCount(3, $screens);

        $this->assertStringContainsString('2026-05-05 14:33:35 — refreshing every 1s (Ctrl+C to exit)', $screens[1]);
        $this->assertMatchesRegularExpression('/Total connections \.* 4/', $screens[1]);
        $this->assertMatchesRegularExpression('/Authenticated users \.* 2/', $screens[1]);
        $this->assertMatchesRegularExpression('/Active channels \.* 2/', $screens[1]);
        $this->assertMatchesRegularExpression('/\| websocket \| 3 +\|/', $screens[1]);
        $this->assertMatchesRegularExpression('/\| chat +\| 1 +\|/', $screens[1]);

        $this->assertMatchesRegularExpression('/Total connections \.* 3/', $screens[2]);
    }

    public function test_it_says_when_there_are_no_channels_and_waits_at_least_a_second()
    {
        $waits = [];
        $screen = $this->watch(['--interval' => 0], false, function ($seconds) use (&$waits) {
            $waits[] = $seconds;
            throw new StopWatching;
        });

        $this->assertSame([1], $waits);
        $this->assertStringContainsString('No active channels.', $screen);
    }

    public function test_verbose_lists_every_connection_with_its_user_and_duration()
    {
        $user = User::forceCreate(['name' => 'Rick', 'email' => 'rick@example.com', 'password' => 'x']);

        cache()->forever('ws_active_channels', ['chat']);
        cache()->forever('ws_channel_connections_chat', ['1.1', '2.2', '3.3', '4.4']);
        cache()->forever('ws_socket_authed_users', ['1.1' => 42, '2.2' => $user->id, '3.3' => 999]);
        cache()->forever('ws_socket_auth_' . str()->slug('1.1'), (object) ['id' => 42, 'name' => 'Morty']);
        cache()->forever('ws_connection_' . str()->slug('1.1'), ['connected_at' => time() - 3725]);
        cache()->forever('ws_connection_' . str()->slug('2.2'), ['socket_id' => '2.2']);

        $rows = $this->rows($this->watch([], true));

        // From the cache, from the database, unknown to both, not signed in.
        $this->assertSame('#42 - Morty', $rows['1.1'][0]);
        $this->assertContains($rows['1.1'][1], ['01:02:05', '01:02:06']);
        $this->assertSame(["#{$user->id} - Rick - rick@example.com", '—'], $rows['2.2']);
        $this->assertSame(['#999', '—'], $rows['3.3']);
        $this->assertSame(['Guest', '—'], $rows['4.4']);
        $this->assertSame(['-', '-'], $rows['4']);
    }

    public function test_verbose_works_without_users_to_look_up()
    {
        cache()->forever('ws_active_channels', ['chat']);
        cache()->forever('ws_channel_connections_chat', ['4.4']);

        $this->assertSame(['Guest', '—'], $this->rows($this->watch([], true))['4.4']);
    }

    /**
     * @dataProvider unusableUserModels
     */
    public function test_verbose_falls_back_to_the_id_when_users_cannot_be_loaded($model)
    {
        config(['auth.providers.users.model' => $model]);
        cache()->forever('ws_active_channels', ['chat']);
        cache()->forever('ws_channel_connections_chat', ['3.3']);
        cache()->forever('ws_socket_authed_users', ['3.3' => 999]);

        $this->assertSame(['#999', '—'], $this->rows($this->watch([], true))['3.3']);
    }

    public function unusableUserModels(): array
    {
        return ['none' => [null], 'no Eloquent model' => [\stdClass::class]];
    }

    /** The table rows as [second column => [user, duration]]. */
    private function rows(string $screen): array
    {
        $this->assertStringContainsString('Live Stats [verbose]', $screen);

        $rows = [];
        foreach (explode("\n", $screen) as $line) {
            if (str_starts_with($line, '|')) {
                $cells = array_map('trim', explode('|', trim($line, '|')));
                $rows[$cells[1]] = [$cells[2], $cells[3]];
            }
        }

        return $rows;
    }

    public function test_the_cursor_comes_back_when_the_command_ends()
    {
        $screen = $this->watch();

        $this->assertStringStartsWith(self::HIDE_CURSOR, $screen);
        $this->assertStringEndsWith(self::SHOW_CURSOR, $screen);
    }

    /**
     * @dataProvider signals
     */
    public function test_an_interrupt_shows_the_cursor_and_ends_the_process(int $signal)
    {
        $before = null;
        $command = new WatchStatsUntilStopped(function () use ($signal, &$before) {
            $before = $this->console->fetch();
            posix_kill(getmypid(), $signal);
            $this->fail('The signal ends the command at once.');
        });

        try {
            $this->runCommand($command);
        } catch (StopWatching) {
        }

        $this->assertTrue($command->terminated);
        $this->assertStringNotContainsString(self::SHOW_CURSOR, $before);
        $this->assertStringStartsWith(self::SHOW_CURSOR, $this->console->fetch());
    }

    public function signals(): array
    {
        return ['Ctrl+C' => [SIGINT], 'kill' => [SIGTERM]];
    }
}


class WatchStatsUntilStopped extends WatchStats
{
    public bool $terminated = false;

    public function __construct(callable $onWait)
    {
        parent::__construct();

        $this->sleep = $onWait;
    }

    protected function terminate(): void
    {
        $this->terminated = true;

        throw new StopWatching;
    }
}
