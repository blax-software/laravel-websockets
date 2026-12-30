<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use App\Websocket\Controllers\LobbyController;
use App\Websocket\Controllers\Team\Billing\PlanController;
use App\Websocket\Controllers\Team\MemberController;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\UsesAppControllers;
use BlaxSoftware\LaravelWebSockets\Websocket\ControllerResolver;
use BlaxSoftware\LaravelWebSockets\Websocket\Controllers\PusherController;
use BlaxSoftware\LaravelWebSockets\Websocket\EventRegistry;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;

/**
 * Event name to controller: the resolver for native controllers and the
 * registry for tagged HTTP controllers, on an application's own directories.
 */
class ControllerLookupTest extends TestCase
{
    use UsesAppControllers;

    protected function tearDown(): void
    {
        $this->forgetApp();

        parent::tearDown();
    }

    /** @dataProvider prefixes */
    public function test_a_prefix_finds_its_controller(bool $hotReload, string $prefix, ?string $class)
    {
        $this->useApp(null, $hotReload);

        $found = ControllerResolver::resolve($prefix);

        $this->assertSame($class, $found === null ? null : ltrim($found, '\\'));
    }

    public static function prefixes(): iterable
    {
        foreach (['cached' => false, 'hot reload' => true] as $mode => $hotReload) {
            yield "$mode: app" => [$hotReload, 'lobby', LobbyController::class];
            yield "$mode: package" => [$hotReload, 'pusher', PusherController::class];
            yield "$mode: folder" => [$hotReload, 'team-member', MemberController::class];
            yield "$mode: folder in a folder" => [$hotReload, 'team-billing-plan', PlanController::class];
            yield "$mode: unknown" => [$hotReload, 'nobody', null];
            yield "$mode: unknown in a folder" => [$hotReload, 'team-nobody', null];
            yield "$mode: file without a class" => [$hotReload, 'empty-file', null];
        }
    }

    public function test_the_package_may_keep_controllers_in_folders()
    {
        $this->useApp();
        eval('namespace BlaxSoftware\LaravelWebSockets\Websocket\Controllers\Lookup; class DepthController {}');

        $this->assertSame(
            '\BlaxSoftware\LaravelWebSockets\Websocket\Controllers\Lookup\DepthController',
            ControllerResolver::resolve('lookup-depth')
        );
    }

    public function test_after_the_scan_the_class_name_alone_is_enough()
    {
        $this->useApp();
        $this->assertNull(ControllerResolver::resolve('member'));

        ControllerResolver::clearCache();
        ControllerResolver::preload();
        ControllerResolver::preload();

        $this->assertSame(MemberController::class, ltrim(ControllerResolver::resolve('member'), '\\'));

        // Lobby, Ledger, PlainObject and the package's two, plus Member and
        // Plan with and without their folder. Not the helper or the empty file.
        $this->assertSame(
            ['cached' => 1, 'available' => 9, 'scanned' => true, 'hot_reload' => false],
            ControllerResolver::getStats()
        );
    }

    public function test_the_scan_skips_a_file_that_does_not_compile()
    {
        $app = static::runtimePath('torn-app');
        (new Filesystem)->ensureDirectoryExists($app . '/Websocket/Controllers');
        file_put_contents($app . '/Websocket/Controllers/RaggedController.php', '<?php class {');
        $this->useApp($app);

        ControllerResolver::preload();

        $this->assertSame(2, ControllerResolver::getStats()['available']);
    }

    public function test_before_laravel_is_booted_it_looks_in_the_working_directory()
    {
        $this->useApp();
        $project = static::runtimePath('project');
        (new Filesystem)->copyDirectory(__DIR__ . '/Fixtures/app', $project . '/app');
        $directory = getcwd();
        $container = Container::getInstance();

        try {
            // A bare container has no path(): app_path() throws.
            Container::setInstance(new Container);
            chdir($project);
            ControllerResolver::preload();
        } finally {
            chdir($directory);
            Container::setInstance($container);
        }

        $this->assertSame(9, ControllerResolver::getStats()['available']);
    }

    public function test_an_app_without_websocket_controllers_has_the_package_ones()
    {
        $app = static::runtimePath('empty-app');
        (new Filesystem)->ensureDirectoryExists($app);
        $this->useApp($app, true);

        $this->assertNull(ControllerResolver::resolve('lounge'));
        $this->assertSame(PusherController::class, ltrim(ControllerResolver::resolve('pusher'), '\\'));
    }

    // EventRegistry

    public function test_the_registry_reads_app_http_controllers_by_default()
    {
        $this->useApp();

        $class = 'App\Http\Controllers\Api\StatusController';
        $this->assertEquals([
            'api-status.index' => ['class' => $class, 'method' => 'index', 'needAuth' => false],
            'api-status.secret' => ['class' => $class, 'method' => 'secret', 'needAuth' => true],
        ], EventRegistry::map());
    }

    public function test_the_namespace_of_a_listed_path_follows_from_the_app_directory()
    {
        $this->useApp();
        $app = app_path();

        EventRegistry::setSearchPaths([$app . '/Http/Controllers/Api']);
        $this->assertSame(['status.index', 'status.secret'], $this->sortedEvents());

        EventRegistry::setSearchPaths([$app]);
        $this->assertSame(
            ['http-controllers-api-status.index', 'http-controllers-api-status.secret'],
            $this->sortedEvents()
        );
    }

    public function test_a_path_outside_the_app_or_a_missing_one_has_no_events()
    {
        $this->useApp();

        EventRegistry::setSearchPaths([__DIR__ . '/Concerns', app_path('Nowhere')]);

        $this->assertSame([], EventRegistry::map());
    }

    public function test_a_listed_path_counts_as_app_before_laravel_is_booted()
    {
        $this->useApp();
        $path = app_path('Http/Controllers/Api');
        $container = Container::getInstance();

        try {
            Container::setInstance(new Container);
            EventRegistry::setSearchPaths([$path]);
            // App\StatusController does not exist.
            $this->assertSame([], EventRegistry::map());
        } finally {
            Container::setInstance($container);
        }
    }

    public function test_the_deprecated_prefix_helper_still_kebabs_a_class_name()
    {
        $this->assertSame('flight-school', EventRegistry::defaultPrefixFor('FlightSchoolController'));
    }

    private function sortedEvents(): array
    {
        $events = array_keys(EventRegistry::map());
        sort($events);

        return $events;
    }
}
