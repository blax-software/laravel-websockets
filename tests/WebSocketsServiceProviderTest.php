<?php

namespace BlaxSoftware\LaravelWebSockets\Test;

use BlaxSoftware\LaravelWebSockets\Contracts\IdentityFormatter;
use BlaxSoftware\LaravelWebSockets\Identity\DefaultIdentityFormatter;
use BlaxSoftware\LaravelWebSockets\WebSocketsServiceProvider;
use BlaxSoftware\LaravelWebSockets\Websocket\EventRegistry;
use Illuminate\Support\Facades\Route;

class WebSocketsServiceProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        EventRegistry::setSearchPaths([]);

        parent::tearDown();
    }

    private function bootAgain(): void
    {
        (new WebSocketsServiceProvider($this->app))->boot();
    }

    private function websocketRoutes(): int
    {
        return collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => in_array('WS', $route->methods()))->count();
    }

    public function test_websocket_events_are_listed_as_routes_on_the_console_only()
    {
        EventRegistry::setSearchPaths([
            __DIR__ . '/Unit/Fixtures/Controllers' => 'BlaxSoftware\\LaravelWebSockets\\Test\\Unit\\Fixtures\\Controllers',
        ]);
        $console = new \ReflectionProperty($this->app, 'isRunningInConsole');

        $before = $this->websocketRoutes();
        $console->setValue($this->app, false);
        $this->bootAgain();
        $this->assertSame($before, $this->websocketRoutes());

        $console->setValue($this->app, true);
        $this->bootAgain();
        $this->assertGreaterThan($before, $this->websocketRoutes());
    }

    public function test_the_identity_formatter_of_the_app_wins_over_config_and_default()
    {
        $this->assertInstanceOf(DefaultIdentityFormatter::class, $this->app->make(IdentityFormatter::class));

        $this->app->offsetUnset(IdentityFormatter::class);
        config(['websockets.identity_formatter' => FormatterFromConfig::class]);
        $this->bootAgain();
        $this->assertInstanceOf(FormatterFromConfig::class, $this->app->make(IdentityFormatter::class));

        $own = new FormatterFromConfig;
        $this->app->instance(IdentityFormatter::class, $own);
        $this->bootAgain();
        $this->assertSame($own, $this->app->make(IdentityFormatter::class));
    }

    public function test_a_log_channel_of_the_app_is_kept()
    {
        $this->assertSame('daily', config('logging.channels.websocket.driver'));

        config(['logging.channels.websocket' => ['driver' => 'single', 'path' => 'own.log']]);
        $this->bootAgain();

        $this->assertSame('own.log', config('logging.channels.websocket.path'));
    }

    public function test_the_default_websocket_channels_may_be_joined_by_everyone()
    {
        $channels = (fn () => $this->channels)->call(\Illuminate\Support\Facades\Broadcast::driver());

        $this->assertTrue($channels['websocket']());
        $this->assertTrue($channels['websocket.{session}']());
    }

    public function test_the_loop_of_the_app_is_shared()
    {
        $this->app->offsetUnset(\React\EventLoop\LoopInterface::class);
        $this->bootAgain();

        $loop = $this->app->make(\React\EventLoop\LoopInterface::class);
        $this->assertInstanceOf(\React\EventLoop\LoopInterface::class, $loop);
        $this->assertSame($loop, $this->app->make(\React\EventLoop\LoopInterface::class));
    }
}

class FormatterFromConfig implements IdentityFormatter
{
    public function format(mixed $subject, string $socketId): string
    {
        return 'someone';
    }
}
