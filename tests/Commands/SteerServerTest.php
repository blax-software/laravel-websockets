<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Commands;

use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use Illuminate\Support\Facades\Cache;

class SteerServerTest extends TestCase
{
    use RunsConsoleCommands;

    public function test_it_leaves_the_action_for_the_server()
    {
        $this->travelTo(now()->setDateTime(2026, 5, 5, 14, 33, 35));

        $output = $this->runCommand('websocket:steer', ['action' => 'cache:clear']);

        $this->assertSame(0, $this->exitCode);
        $this->assertSame(['action' => 'cache:clear', 'time' => now()->getTimestamp()], Cache::get('blax:websockets:steer'));
        $this->assertStringContainsString("Sent 'cache:clear' signal", $output);
    }

    public function test_it_uses_the_named_cache_store()
    {
        config(['cache.stores.other' => ['driver' => 'array']]);

        $this->runCommand('websocket:steer', ['action' => 'restart:soft', '--cache-driver' => 'other']);

        $this->assertSame('restart:soft', Cache::store('other')->get('blax:websockets:steer')['action']);
        $this->assertNull(Cache::get('blax:websockets:steer'));
    }

    public function test_an_unknown_action_is_refused_with_the_list_of_actions()
    {
        $output = $this->runCommand('websocket:steer', ['action' => 'explode']);

        $this->assertSame(1, $this->exitCode);
        $this->assertStringContainsString('Unknown action: explode', $output);
        foreach (['cache:clear', 'restart', 'restart:soft'] as $action) {
            $this->assertStringContainsString("  {$action}  ", $output);
        }
        $this->assertNull(Cache::get('blax:websockets:steer'));
    }
}
