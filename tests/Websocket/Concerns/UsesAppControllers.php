<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns;

use BlaxSoftware\LaravelWebSockets\Websocket\ControllerResolver;
use BlaxSoftware\LaravelWebSockets\Websocket\EventRegistry;

/**
 * Gives the test application an app/ directory with controllers, by default
 * the one in Fixtures/app, and autoloads App\ from it.
 */
trait UsesAppControllers
{
    /** @var callable[] */
    private array $appAutoloaders = [];

    protected function useApp(?string $path = null, bool $hotReload = false): void
    {
        $path ??= dirname(__DIR__) . '/Fixtures/app';

        $this->app->useAppPath($path);

        spl_autoload_register($this->appAutoloaders[] = static function (string $class) use ($path) {
            if (str_starts_with($class, 'App\\')) {
                $file = $path . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';

                if (is_file($file)) {
                    require $file;
                }
            }
        });

        config(['websockets.hot_reload' => $hotReload]);
        ControllerResolver::clearCache();
        $this->useDefaultHttpControllers();
    }

    /**
     * EventRegistry keeps the search paths of the test before.
     */
    protected function useDefaultHttpControllers(): void
    {
        $paths = new \ReflectionProperty(EventRegistry::class, 'searchPaths');
        $paths->setAccessible(true);
        $paths->setValue(null, null);
        EventRegistry::clear();
    }

    protected function forgetApp(): void
    {
        foreach ($this->appAutoloaders as $autoloader) {
            spl_autoload_unregister($autoloader);
        }

        $this->appAutoloaders = [];
        ControllerResolver::clearCache();
        $this->useDefaultHttpControllers();
    }
}
