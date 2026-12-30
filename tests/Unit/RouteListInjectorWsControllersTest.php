<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Unit;

use BlaxSoftware\LaravelWebSockets\Routing\RouteListInjector;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Websocket\EventRegistry;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;

/**
 * The controllers of the app in app/Websocket/Controllers in the route list.
 */
class RouteListInjectorWsControllersTest extends TestCase
{
    private const CONTROLLERS = [
        'RouteListChatController' => 'class RouteListChatController extends \BlaxSoftware\LaravelWebSockets\Websocket\Controller {
            public $need_auth = false;
            public function message() {}
            public function boot() {}
            public static function helper() {}
            protected function internal() {}
        }',
        'Admin/RouteListUserController' => 'class RouteListUserController { public function index() {} }',
        'RouteListUntypedController' => 'class RouteListUntypedController { public bool $need_auth; public function show() {} }',
        'RouteListBaseController' => 'abstract class RouteListBaseController { public function hidden() {} }',
        'RouteListEmptyController' => 'class RouteListEmptyController {}',
        'RouteListWrongNameController' => 'class RouteListOtherNameController { public function hidden() {} }',
    ];

    private string $appPath;

    private \Closure $autoloader;

    public function setUp(): void
    {
        parent::setUp();

        $this->appPath = static::runtimePath('app');
        $files = new Filesystem;

        foreach (self::CONTROLLERS as $name => $code) {
            $path = "{$this->appPath}/Websocket/Controllers/{$name}.php";
            $namespace = 'App\Websocket\Controllers' . (str_contains($name, '/') ? '\\' . dirname($name) : '');
            $files->ensureDirectoryExists(dirname($path));
            $files->put($path, "<?php\nnamespace {$namespace};\n{$code}\n");
        }
        $files->put("{$this->appPath}/Websocket/Controllers/README.md", 'no controller');

        $this->autoloader = function (string $class) {
            $file = $this->appPath . '/' . str_replace(['App\\', '\\'], ['', '/'], $class) . '.php';
            if (str_starts_with($class, 'App\\Websocket\\Controllers\\') && is_file($file)) {
                require_once $file;
            }
        };
        spl_autoload_register($this->autoloader);

        $this->app->useAppPath($this->appPath);
        EventRegistry::setSearchPaths([]);
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->autoloader);
        EventRegistry::setSearchPaths([]);

        parent::tearDown();
    }

    public function test_every_public_method_of_a_controller_is_an_event()
    {
        $this->assertSame([
            'admin-route-list-user.index' => [
                'class' => 'App\Websocket\Controllers\Admin\RouteListUserController',
                'method' => 'index',
                'source' => 'ws-controller',
                'needAuth' => true,
            ],
            'route-list-chat.message' => [
                'class' => 'App\Websocket\Controllers\RouteListChatController',
                'method' => 'message',
                'source' => 'ws-controller',
                'needAuth' => false,
            ],
            'route-list-untyped.show' => [
                'class' => 'App\Websocket\Controllers\RouteListUntypedController',
                'method' => 'show',
                'source' => 'ws-controller',
                'needAuth' => true,
            ],
        ], RouteListInjector::collect());
    }

    public function test_an_app_without_websocket_controllers_has_none()
    {
        $this->app->useAppPath(static::runtimePath('elsewhere'));

        $this->assertSame([], RouteListInjector::collect());
    }

    public function test_outside_a_laravel_application_there_are_none_either()
    {
        EventRegistry::map();
        Container::setInstance(new Container);

        try {
            $this->assertSame([], RouteListInjector::collect());
        } finally {
            Container::setInstance($this->app);
        }
    }
}
