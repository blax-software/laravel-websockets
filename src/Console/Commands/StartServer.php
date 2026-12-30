<?php

namespace BlaxSoftware\LaravelWebSockets\Console\Commands;

use BlaxSoftware\LaravelWebSockets\Broadcast\BroadcastSocketServer;
use BlaxSoftware\LaravelWebSockets\Cache\IpcCache;
use BlaxSoftware\LaravelWebSockets\ChannelManagers\LocalChannelManager;
use BlaxSoftware\LaravelWebSockets\Contracts\ChannelManager;
use BlaxSoftware\LaravelWebSockets\Facades\WebSocketRouter;
use BlaxSoftware\LaravelWebSockets\Ipc\SocketPairIpc;
use BlaxSoftware\LaravelWebSockets\Server\Loggers\ConnectionLogger;
use BlaxSoftware\LaravelWebSockets\Server\Loggers\HttpLogger;
use BlaxSoftware\LaravelWebSockets\Server\Loggers\WebSocketsLogger;
use BlaxSoftware\LaravelWebSockets\Server\ChildProcesses;
use BlaxSoftware\LaravelWebSockets\ServerFactory;
use BlaxSoftware\LaravelWebSockets\Services\WebsocketService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use React\EventLoop\Factory as LoopFactory;
use React\EventLoop\LoopInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function React\Promise\all;

class StartServer extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'websockets:serve
        {--host=0.0.0.0}
        {--port=6001}
        {--cache-driver= : Override cache driver (defaults to app config, typically redis). File driver available as fallback.}
        {--disable-statistics=true : Disable the statistics tracking.}
        {--statistics-interval= : The amount of seconds to tick between statistics saving.}
        {--debug : Forces the loggers to be enabled and thereby overriding the APP_DEBUG setting.}
        {--loop : Programatically inject the loop.}
        {--soft : Use soft shutdown (gracefully close connections) instead of hard shutdown.}
    ';

    /**
     * The console command description.
     *
     * @var string|null
     */
    protected $description = 'Start the LaravelWebSockets server.';

    /**
     * Get the loop instance.
     *
     * @var \React\EventLoop\LoopInterface
     */
    protected $loop;

    /**
     * The Pusher server instance.
     *
     * @var \Ratchet\Server\IoServer
     */
    public $server;

    /**
     * The last restart timestamp.
     *
     * @var int|null
     */
    protected $lastRestart = null;

    /**
     * Whether the last restart signal requested soft shutdown.
     *
     * @var bool
     */
    protected $restartSoftShutdown = false;

    /**
     * The last steer signal timestamp.
     *
     * @var int|null
     */
    protected $lastSteer = null;

    /**
     * The resolved cache store name for signaling.
     *
     * @var string
     */
    protected string $cacheStore = 'file';

    /**
     * Seconds the soft shutdown waits after closing connections, so Ratchet can
     * run the handler's onClose (channel cleanup) before the loop stops.
     */
    protected const SOFT_SHUTDOWN_GRACE_SECONDS = 1.0;

    /**
     * Hard cap on a soft shutdown. Whatever state the connections are in, the
     * loop stops after this long, so a stuck close can never leave the server
     * declining every new connection indefinitely.
     */
    protected const SOFT_SHUTDOWN_DEADLINE_SECONDS = 5.0;

    /**
     * Whether a soft shutdown already stopped the loop (the grace timer, the
     * error path and the deadline may all try).
     */
    protected bool $softShutdownFinished = false;

    /**
     * Waits the given number of seconds. A property, so that a test can stand
     * in for the clock.
     *
     * @var callable
     */
    protected $sleep = 'sleep';

    /**
     * Initialize the command.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

        $this->loop = LoopFactory::create();
    }

    /**
     * Run the command.
     */
    public function handle(): int
    {
        try {
            // Before anything is hung on the loop: the timers, signal handlers
            // and the broadcast socket belong on the loop the server runs.
            if ($loop = $this->option('loop')) {
                $this->loop = $loop;
            }

            \Log::channel('websocket')->debug('websockets:serve command started', [
                'pid' => getmypid(),
                'host' => $this->option('host'),
                'port' => $this->option('port'),
                'cache_driver' => $this->option('cache-driver'),
                'disable_statistics' => $this->option('disable-statistics'),
                'debug' => $this->option('debug'),
                'soft' => $this->option('soft'),
            ]);

            $this->components->info('Handling websocket server with pid ' . getmypid() . '...');

            // For is_fork() helper
            if (! defined('LARAVEL_PARENT_PID')) {
                define('LARAVEL_PARENT_PID', getmypid());
            }

            // For is_websocket() helper
            if (! defined('LARAVEL_IS_WEBSOCKET')) {
                define('LARAVEL_IS_WEBSOCKET', true);
            }

            // Use app's configured cache driver (typically redis) unless explicitly overridden
            // Previously forced to 'file' due to Redis concurrency issues after fork(),
            // but now safe because: (1) cache() is only called in parent process,
            // (2) child processes purge inherited Redis connections and get fresh ones
            $cacheDriver = $this->option('cache-driver') ?: config('cache.default');
            $resolvedCacheDriver = $this->resolveCacheStore($cacheDriver);
            config(['cache.default' => $resolvedCacheDriver]);
            $this->cacheStore = $resolvedCacheDriver;
            \Log::channel('websocket')->debug('Cache driver configured', [
                'driver' => $cacheDriver,
                'resolved_driver' => $resolvedCacheDriver,
            ]);

            WebsocketService::resetAllTracking();
            \Log::channel('websocket')->debug('WebsocketService tracking reset');

            $this->laravel->singleton(LoopInterface::class, function () {
                return $this->loop;
            });
            \Log::channel('websocket')->debug('LoopInterface singleton registered');

            \Log::channel('websocket')->debug('Configuring loggers...');
            $this->configureLoggers();
            \Log::channel('websocket')->debug('Loggers configured');

            \Log::channel('websocket')->debug('Configuring managers...');
            $this->configureManagers();
            \Log::channel('websocket')->debug('Managers configured');

            \Log::channel('websocket')->debug('Configuring statistics...');
            $this->configureStatistics();
            \Log::channel('websocket')->debug('Statistics configured');

            \Log::channel('websocket')->debug('Configuring restart timer...');
            $this->configureRestartTimer();
            \Log::channel('websocket')->debug('Restart timer configured');

            \Log::channel('websocket')->debug('Configuring steer timer...');
            $this->configureSteerTimer();
            \Log::channel('websocket')->debug('Steer timer configured');

            \Log::channel('websocket')->debug('Configuring routes...');
            $this->configureRoutes();
            \Log::channel('websocket')->debug('Routes configured');

            \Log::channel('websocket')->debug('Configuring PCNTL signals...');
            $this->configurePcntlSignal();
            \Log::channel('websocket')->debug('PCNTL signals configured');

            \Log::channel('websocket')->debug('Configuring zombie reaper...');
            $this->configureZombieReaper();
            \Log::channel('websocket')->debug('Zombie reaper configured');

            \Log::channel('websocket')->debug('Configuring broadcast socket...');
            $this->configureBroadcastSocket();
            \Log::channel('websocket')->debug('Broadcast socket configured');

            // $this->configurePongTracker();

            \Log::channel('websocket')->debug('Starting server...');
            $this->startServer();

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Error starting the WebSocket server: ' . $e->getMessage());

            \Log::error('Error starting the WebSocket server: ', [
                'exception' => $e,
            ]);

            // if sentry is defined capture exception
            if (app()->bound('sentry')) {
                app('sentry')->captureException($e);
            }

            return self::FAILURE;
        }
    }

    /**
     * Configure the loggers used for the console.
     *
     * @return void
     */
    protected function configureLoggers()
    {
        \Log::channel('websocket')->debug('Configuring HTTP logger...');
        $this->configureHttpLogger();
        \Log::channel('websocket')->debug('Configuring message logger...');
        $this->configureMessageLogger();
        \Log::channel('websocket')->debug('Configuring connection logger...');
        $this->configureConnectionLogger();
    }

    /**
     * Register the managers that are not resolved
     * in the package service provider.
     *
     * @return void
     */
    protected function configureManagers()
    {
        $this->laravel->singleton(ChannelManager::class, function ($app) {
            $config = $app['config']['websockets'];
            $mode = $config['replication']['mode'] ?? 'local';

            $class = $config['replication']['modes'][$mode]['channel_manager'] ?? LocalChannelManager::class;

            \Log::channel('websocket')->debug('Creating ChannelManager', [
                'mode' => $mode,
                'class' => $class,
            ]);

            try {
                return new $class($this->loop);
            } catch (\Throwable $e) {
                if ($class === LocalChannelManager::class) {
                    throw $e;
                }

                $connectionName = $config['replication']['modes'][$mode]['connection'] ?? 'default';
                $redisHost = config("database.redis.{$connectionName}.host", 'unknown');
                $redisPort = config("database.redis.{$connectionName}.port", 6379);

                \Log::channel('websocket')->error('Failed to initialize replication channel manager; falling back to local mode.', [
                    'mode' => $mode,
                    'class' => $class,
                    'connection' => $connectionName,
                    'redis_host' => $redisHost,
                    'redis_port' => $redisPort,
                    'error' => $e->getMessage(),
                ]);

                $this->components->warn('Replication manager unavailable; using local channel manager fallback.');

                return new LocalChannelManager($this->loop);
            }
        });
    }

    /**
     * Resolve cache store and gracefully fallback to file if unavailable.
     */
    protected function resolveCacheStore(string $driver): string
    {
        try {
            Cache::store($driver)->get('blax:websockets:cache-probe');

            return $driver;
        } catch (\Throwable $e) {
            \Log::channel('websocket')->warning('Configured cache store unavailable, falling back to file.', [
                'configured_store' => $driver,
                'fallback_store' => 'file',
                'error' => $e->getMessage(),
            ]);

            return 'file';
        }
    }

    /**
     * Register the Statistics Collectors that
     * are not resolved in the package service provider.
     *
     * @return void
     */
    protected function configureStatistics()
    {
        // Statistics collection has been removed.
        // A new CLI monitoring system will replace it.
        \Log::channel('websocket')->debug('Statistics disabled (removed)');
    }

    /**
     * Configure the restart timer.
     *
     * @return void
     */
    public function configureRestartTimer()
    {
        $restartData = $this->getLastRestartData();
        $this->lastRestart = $restartData['time'] ?? null;
        $startedAt = now()->getTimestamp();

        \Log::channel('websocket')->debug('Restart timer configured', [
            'initial_restart_time' => $this->lastRestart,
        ]);

        $this->loop->addPeriodicTimer(10, function () use ($startedAt) {
            $restartData = $this->getLastRestartData();
            $currentRestart = $restartData['time'] ?? null;

            // Without a signal to compare with (none sent yet, or the cache was
            // unreadable at boot), only one sent after the start counts: an old
            // one that becomes readable later must not restart the server.
            $isNew = $this->lastRestart !== null
                ? $currentRestart !== $this->lastRestart
                : $currentRestart > $startedAt;

            if ($currentRestart !== null && $isNew) {
                $this->restartSoftShutdown = $restartData['soft'] ?? false;

                \Log::channel('websocket')->info('Restart detected, triggering shutdown...', [
                    'previous_restart' => $this->lastRestart,
                    'current_restart' => $currentRestart,
                    'soft' => $this->restartSoftShutdown,
                ]);

                // Update lastRestart to prevent multiple triggers
                $this->lastRestart = $currentRestart;

                $this->triggerShutdown(true);
            }
        });
    }

    /**
     * Register the routes for the server.
     *
     * @return void
     */
    protected function configureRoutes()
    {
        \Log::channel('websocket')->debug('Registering WebSocket routes...');
        WebSocketRouter::registerRoutes();
        \Log::channel('websocket')->debug('WebSocket routes registered');
    }

    /**
     * Configure the timer that polls for steer signals (cache:clear, etc.).
     *
     * @return void
     */
    public function configureSteerTimer(): void
    {
        $steerData = $this->getSteerData();
        $this->lastSteer = $steerData['time'] ?? null;

        \Log::channel('websocket')->debug('Steer timer configured', [
            'initial_steer_time' => $this->lastSteer,
        ]);

        $this->loop->addPeriodicTimer(5, function () {
            $steerData = $this->getSteerData();
            $currentSteer = $steerData['time'] ?? null;

            if ($currentSteer !== null && $currentSteer !== $this->lastSteer) {
                $action = $steerData['action'] ?? null;
                $this->lastSteer = $currentSteer;

                \Log::channel('websocket')->info("Steer signal received: {$action}");
                $this->handleSteerAction($action);
            }
        });
    }

    /**
     * Read steer signal from cache without crashing the loop on transient outages.
     */
    protected function getSteerData(): array
    {
        try {
            $data = Cache::store($this->cacheStore)->get('blax:websockets:steer');

            return is_array($data) ? $data : [];
        } catch (\Throwable $e) {
            \Log::channel('websocket')->warning('Unable to read websocket steer signal from cache store.', [
                'store' => $this->cacheStore,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Execute a steer action received via the cache signal.
     */
    protected function handleSteerAction(?string $action): void
    {
        switch ($action) {
            case 'cache:clear':
                $this->steerCacheClear();
                break;

            case 'restart':
                $this->restartSoftShutdown = false;
                $this->triggerShutdown(true);
                break;

            case 'restart:soft':
                $this->restartSoftShutdown = true;
                $this->triggerShutdown(true);
                break;

            default:
                \Log::channel('websocket')->warning("Unknown steer action: {$action}");
        }
    }

    /**
     * Clear OPcache and the controller resolution cache so the running
     * server picks up new code from disk without a full restart.
     */
    protected function steerCacheClear(): void
    {
        $cleared = [];

        // 1. Reset OPcache — forces PHP to recompile files from disk
        if (function_exists('opcache_reset')) {
            opcache_reset();
            $cleared[] = 'opcache';
        }

        // 2. Clear controller resolver cache so new/changed controllers are discovered
        if (class_exists(\BlaxSoftware\LaravelWebSockets\Websocket\ControllerResolver::class)) {
            \BlaxSoftware\LaravelWebSockets\Websocket\ControllerResolver::clearCache();
            \BlaxSoftware\LaravelWebSockets\Websocket\ControllerResolver::preload();
            $cleared[] = 'controllers';
        }

        // 3. Same for the #[Websocket] methods of the HTTP controllers
        \BlaxSoftware\LaravelWebSockets\Websocket\EventRegistry::clear();

        \Log::channel('websocket')->info('Steer cache:clear executed', ['cleared' => $cleared]);
        $this->line('Cache cleared: ' . implode(', ', $cleared));
    }

    /**
     * Configure the PCNTL signals for soft shutdown.
     *
     * @return void
     */
    protected function configurePcntlSignal()
    {
        // When the process receives a SIGTERM or a SIGINT
        // signal, it should mark the server as unavailable
        // to receive new connections, close the current connections,
        // then stopping the loop.

        // Only without ext-pcntl.
        // @codeCoverageIgnoreStart
        if (! extension_loaded('pcntl')) {
            \Log::channel('websocket')->error('pcntl extension not loaded');
            throw new \RuntimeException('The pcntl extension is required to handle concurrency.');
        }
        // @codeCoverageIgnoreEnd

        \Log::channel('websocket')->debug('pcntl extension loaded, registering signal handlers...');

        $this->loop->addSignal(SIGTERM, function () {
            \Log::channel('websocket')->info('Received SIGTERM, shutting down...');
            $this->line('Shutting down server...');

            $this->triggerShutdown();
        });
        \Log::channel('websocket')->debug('SIGTERM handler registered');

        $this->loop->addSignal(SIGINT, function () {
            \Log::channel('websocket')->info('Received SIGINT, shutting down...');
            $this->line('Shutting down server...');

            $this->triggerShutdown();
        });
        \Log::channel('websocket')->debug('SIGINT handler registered');
    }

    /**
     * Reap any exited fork-per-message child processes.
     *
     * The fork-per-message model (Handler::forkWithSocketPair) spawns a child
     * per inbound message; each child exit(0)s when it is done. If the parent
     * never waitpid()s them, they linger as <defunct> zombies that consume PID
     * table slots until pcntl_fork() itself fails. This drains ALL currently
     * exited children in one non-blocking sweep (WNOHANG never blocks), so it is
     * safe to call from a SIGCHLD handler, a periodic timer, or the shutdown
     * path. It only ever reaps children that have already exited.
     *
     * @return int number of children reaped this sweep
     */
    protected function reapChildren(): int
    {
        // Also drops each reaped child from the list terminateChildren() stops.
        return ChildProcesses::reapExited();
    }

    /**
     * Stop the fork-per-message children that are still running.
     *
     * A child outlives the server otherwise: the ATC engine in learn-atc blocks
     * its child for up to two hours, kept the listening port bound and made the
     * restarted server fail with EADDRINUSE (#2465). Running children get
     * SIGTERM, then SIGKILL after the grace period, and are reaped. Blocks the
     * loop for at most the grace period plus one second; only called while
     * shutting down.
     */
    protected function terminateChildren(): void
    {
        if (! config('websockets.shutdown.terminate_children', true)) {
            return;
        }

        try {
            $grace = max(0.0, (float) config('websockets.shutdown.child_grace_seconds', 2.0));
            $running = ChildProcesses::count();
            $stats = ChildProcesses::terminateAll($grace);

            if ($stats['terminated'] > 0 || $stats['killed'] > 0 || $stats['remaining'] > 0) {
                \Log::channel('websocket')->info('Stopped fork children on shutdown', $stats + [
                    'tracked' => $running,
                    'grace_seconds' => $grace,
                ]);
            }
        } catch (\Throwable $e) {
            \Log::channel('websocket')->warning('Stopping fork children on shutdown failed: ' . $e->getMessage());
        }
    }

    /**
     * Install the zombie reaper for fork-per-message children.
     *
     * This is independent of, and a superset of, the IPC onClose reaper in
     * Handler: onClose is keyed on SOCKET close, which routinely fires *before*
     * the child's process actually exits, so it frequently reaps nothing and
     * leaves the child behind as a zombie parented to this (live) serve process
     * — where no PID 1 init can ever reach it. Two belt-and-suspenders reapers:
     *
     *   - SIGCHLD handler → prompt reaping the instant any child changes state.
     *     Registered through the loop for consistency with the SIGTERM/SIGINT
     *     handlers; the WNOHANG drain loop makes signal coalescing harmless.
     *   - Periodic timer  → guaranteed backstop that also catches children which
     *     crashed before their IPC socket was set up (no onClose ever fires) and
     *     runs even during idle periods with no socket activity.
     *
     * @return void
     */
    protected function configureZombieReaper(): void
    {
        // Only without ext-pcntl.
        // @codeCoverageIgnoreStart
        if (! function_exists('pcntl_waitpid')) {
            \Log::channel('websocket')->warning('pcntl_waitpid unavailable — fork children cannot be reaped; zombies may accumulate.');
            return;
        }
        // @codeCoverageIgnoreEnd

        // Prompt reaping: SIGCHLD fires as soon as a forked child exits.
        $this->loop->addSignal(SIGCHLD, function () {
            $this->reapChildren();
        });
        \Log::channel('websocket')->debug('SIGCHLD reaper registered');

        // Guaranteed backstop: drains stragglers (e.g. a child that died before
        // setupChild() so no onClose fires, or any child missed by SIGCHLD
        // coalescing) even when there is no socket activity to trigger onClose.
        $this->loop->addPeriodicTimer(10, function () {
            $reaped = $this->reapChildren();
            if ($reaped > 0) {
                \Log::channel('websocket')->debug('Periodic reaper collected ' . $reaped . ' zombie child process(es)');
            }
        });
        \Log::channel('websocket')->debug('Periodic zombie reaper registered (10s)');
    }

    /**
     * Configure the broadcast socket server for efficient broadcasting.
     *
     * This creates a Unix domain socket that external processes (queue workers,
     * HTTP requests, etc.) can connect to for sending broadcasts without the
     * overhead of creating new WebSocket connections.
     *
     * @return void
     */
    protected function configureBroadcastSocket(): void
    {
        if (config('websockets.broadcast_socket_enabled', true) === false) {
            \Log::channel('websocket')->debug('Broadcast socket disabled by config');
            return;
        }

        try {
            $channelManager = $this->laravel->make(ChannelManager::class);
            $broadcastServer = new BroadcastSocketServer($this->loop, $channelManager);
            $broadcastServer->start();

            // Store reference for cleanup on shutdown
            $this->laravel->instance(BroadcastSocketServer::class, $broadcastServer);

            $this->components->info('Broadcast socket listening on ' . $broadcastServer->getSocketPath());
        } catch (\Throwable $e) {
            \Log::channel('websocket')->warning('Failed to start broadcast socket: ' . $e->getMessage());
            $this->components->warn('Broadcast socket failed to start: ' . $e->getMessage());
        }
    }

    /**
     * Configure the tracker that will delete
     * from the store the connections that.
     *
     * @return void
     */
    protected function configurePongTracker()
    {
        $this->loop->addPeriodicTimer(10, function () {
            $this->laravel
                ->make(ChannelManager::class)
                ->removeObsoleteConnections();
        });
    }

    /**
     * Configure the HTTP logger class.
     *
     * @return void
     */
    protected function configureHttpLogger()
    {
        $this->laravel->singleton(HttpLogger::class, function ($app) {
            return (new HttpLogger($this->output))
                ->enable($this->option('debug') ?: ($app['config']['app']['debug'] ?? false))
                ->verbose($this->output->isVerbose());
        });
    }

    /**
     * Configure the logger for messages.
     *
     * @return void
     */
    protected function configureMessageLogger()
    {
        $this->laravel->singleton(WebSocketsLogger::class, function ($app) {
            return (new WebSocketsLogger($this->output))
                ->enable($this->option('debug') ?: ($app['config']['app']['debug'] ?? false))
                ->verbose($this->output->isVerbose());
        });
    }

    /**
     * Configure the connection logger.
     *
     * @return void
     */
    protected function configureConnectionLogger()
    {
        $this->laravel->bind(ConnectionLogger::class, function ($app) {
            return (new ConnectionLogger($this->output))
                ->enable($app['config']['app']['debug'] ?? false)
                ->verbose($this->output->isVerbose());
        });
    }

    /**
     * Start the server.
     *
     * @return void
     */
    protected function startServer()
    {
        // Log comprehensive startup information
        $this->logServerStartupInfo();

        \Log::channel('websocket')->info('Starting WebSocket server...', [
            'host' => $this->option('host'),
            'port' => $this->option('port'),
        ]);

        $this->components->info("Starting the WebSocket server on port {$this->option('port')}...");
        $this->comment('  <fg=yellow;options=bold>Press Ctrl+C to stop the server</>');
        $this->newLine();

        \Log::channel('websocket')->debug('Building server instance...');
        $this->buildServer();
        \Log::channel('websocket')->debug('Server instance built, starting event loop...');

        // Warmup: pre-heat hot code paths to trigger JIT compilation
        // This reduces first-request latency from ~15ms to ~3ms
        $this->warmupCodePaths();

        $this->server->run();
        \Log::channel('websocket')->debug('Event loop stopped, server shutdown complete');
    }

    /**
     * Pre-heat frequently used code paths to trigger JIT compilation
     * and load code into CPU cache before real requests arrive.
     *
     * @return void
     */
    protected function warmupCodePaths(): void
    {
        // Warmup JSON encode/decode (used in every message)
        $testPayload = '{"event":"pusher.ping","data":{}}';
        for ($i = 0; $i < 10; $i++) {
            $decoded = json_decode($testPayload, true);
            json_encode($decoded);
            strpos($testPayload, 'ping');
        }

        // Warmup time() function
        time();

        // Warmup string operations
        $pong = '{"event":"pusher.pong"}';
        strlen($pong);

        // Preload WebSocket controller classes to avoid autoloading latency on first request
        $this->preloadControllers();

        // Warmup database connection (will be re-established in child, but PDO classes get loaded)
        try {
            \DB::connection()->getPdo();
        } catch (\Throwable $e) {
            // Ignore connection errors, we just want to load classes
        }

        \Log::channel('websocket')->debug('Code paths warmed up (JIT pre-compiled)');
    }

    /**
     * Preload all WebSocket controller classes to avoid autoloading latency
     * on first request. This triggers class loading and JIT compilation.
     *
     * Uses ControllerResolver which:
     * - Scans app/Websocket/Controllers/ recursively (including subfolders)
     * - Caches discovered controllers in memory for O(1) lookup
     * - Supports folder-based controllers (e.g., Admin/UserController)
     *
     * NOTE: Skipped when hot_reload is enabled to allow code changes without restart.
     *
     * @return void
     */
    protected function preloadControllers(): void
    {
        // Skip preloading when hot_reload is enabled - this allows code changes without restart
        if (config('websockets.hot_reload', false)) {
            \Log::channel('websocket')->debug('Controller preloading skipped (hot_reload enabled)');
            return;
        }

        // Use ControllerResolver to scan and cache all controllers
        \BlaxSoftware\LaravelWebSockets\Websocket\ControllerResolver::preload();

        $stats = \BlaxSoftware\LaravelWebSockets\Websocket\ControllerResolver::getStats();
        \Log::channel('websocket')->debug('Controllers preloaded', [
            'available' => $stats['available'],
        ]);

        // Preload commonly used classes
        $commonClasses = [
            \BlaxSoftware\LaravelWebSockets\Websocket\Controller::class,
            \BlaxSoftware\LaravelWebSockets\Websocket\ControllerResolver::class,
            \BlaxSoftware\LaravelWebSockets\Websocket\MockConnectionSocketPair::class,
            \BlaxSoftware\LaravelWebSockets\Ipc\SocketPairIpc::class,
            \BlaxSoftware\LaravelWebSockets\Cache\IpcCache::class,
        ];

        foreach ($commonClasses as $class) {
            if (class_exists($class, true)) {
                new \ReflectionClass($class);
            }
        }
    }

    /**
     * Log comprehensive server startup information
     */
    protected function logServerStartupInfo(): void
    {
        $divider = str_repeat('=', 60);

        // System info
        $phpVersion = PHP_VERSION;
        $phpSapi = PHP_SAPI;
        $os = PHP_OS;
        $arch = php_uname('m');

        // IPC Cache info
        $ipcUseTmpfs = IpcCache::isTmpfs();
        $ipcStatus = $ipcUseTmpfs ? '/dev/shm (RAM-backed)' : '/tmp (disk-backed)';

        // Socket pair IPC support
        $socketPairSupported = SocketPairIpc::isSupported();

        // Memory info
        $memoryLimit = ini_get('memory_limit');

        // ReactPHP loop type
        $loopClass = get_class($this->loop);

        // Extensions
        $extensions = [
            'pcntl' => extension_loaded('pcntl') ? 'enabled' : 'disabled',
            'posix' => extension_loaded('posix') ? 'enabled' : 'disabled',
            'sockets' => extension_loaded('sockets') ? 'enabled' : 'disabled',
            'ev' => extension_loaded('ev') ? 'enabled' : 'disabled',
            'event' => extension_loaded('event') ? 'enabled' : 'disabled',
            'uv' => extension_loaded('uv') ? 'enabled' : 'disabled',
        ];

        // IPC polling interval
        $ipcPollInterval = '2ms'; // From Handler::IPC_POLL_INTERVAL

        // Build startup message
        $startupInfo = [
            'php_version' => $phpVersion,
            'php_sapi' => $phpSapi,
            'os' => $os,
            'arch' => $arch,
            'memory_limit' => $memoryLimit,
            'ipc_storage' => $ipcStatus,
            'ipc_tmpfs' => $ipcUseTmpfs,
            'ipc_socket_pair' => $socketPairSupported,
            'ipc_poll_interval' => $ipcPollInterval,
            'event_loop' => $loopClass,
            'extensions' => $extensions,
            'pid' => getmypid(),
            'host' => $this->option('host'),
            'port' => $this->option('port'),
            'cache_driver' => $this->option('cache-driver'),
        ];

        // Log to file
        \Log::channel('websocket')->info($divider);
        \Log::channel('websocket')->info('WEBSOCKET SERVER STARTING');
        \Log::channel('websocket')->info($divider);
        \Log::channel('websocket')->info('PHP Version: ' . $phpVersion . ' (' . $phpSapi . ')');
        \Log::channel('websocket')->info('OS: ' . $os . ' (' . $arch . ')');
        \Log::channel('websocket')->info('Memory Limit: ' . $memoryLimit);
        \Log::channel('websocket')->info('Event Loop: ' . $loopClass);
        \Log::channel('websocket')->info('IPC Storage: ' . $ipcStatus);
        \Log::channel('websocket')->info('Socket Pair IPC: ' . ($socketPairSupported ? 'ENABLED (event-driven, no polling)' : 'disabled'));
        \Log::channel('websocket')->info('IPC Poll Fallback: ' . ($socketPairSupported ? 'not used' : $ipcPollInterval));
        \Log::channel('websocket')->info('Extensions: pcntl=' . $extensions['pcntl'] . ', sockets=' . $extensions['sockets'] . ', ev=' . $extensions['ev']);
        \Log::channel('websocket')->info('PID: ' . getmypid());
        \Log::channel('websocket')->info($divider);

        // Also output to console
        $this->newLine();
        $this->components->twoColumnDetail('<fg=cyan>PHP Version</>', $phpVersion . ' (' . $phpSapi . ')');
        $this->components->twoColumnDetail('<fg=cyan>OS</>', $os . ' (' . $arch . ')');
        $this->components->twoColumnDetail('<fg=cyan>Memory Limit</>', $memoryLimit);
        $this->components->twoColumnDetail('<fg=cyan>Event Loop</>', class_basename($loopClass));
        $this->components->twoColumnDetail(
            '<fg=cyan>IPC Storage</>',
            $ipcUseTmpfs ? '<fg=green>RAM-backed (/dev/shm)</>' : '<fg=yellow>Disk-backed (/tmp)</>'
        );
        $this->components->twoColumnDetail(
            '<fg=cyan>Socket Pair IPC</>',
            $socketPairSupported ? '<fg=green>ENABLED (event-driven)</>' : '<fg=yellow>disabled (will poll)</>'
        );
        $this->components->twoColumnDetail(
            '<fg=cyan>IPC Poll Fallback</>',
            $socketPairSupported ? '<fg=gray>not used</>' : '<fg=yellow>' . $ipcPollInterval . '</>'
        );
        $this->components->twoColumnDetail('<fg=cyan>PCNTL</>', $extensions['pcntl'] === 'enabled' ? '<fg=green>enabled</>' : '<fg=red>disabled</>');
        $this->components->twoColumnDetail('<fg=cyan>Sockets Extension</>', $extensions['sockets'] === 'enabled' ? '<fg=green>enabled</>' : '<fg=yellow>disabled</>');
        $this->components->twoColumnDetail('<fg=cyan>EV Extension</>', $extensions['ev'] === 'enabled' ? '<fg=green>enabled (fast loop)</>' : '<fg=gray>not installed</>');
        $this->newLine();
    }

    /**
     * Build the server instance.
     *
     * Binding retries on EADDRINUSE: during a restart (deploy, supervisor,
     * websocket:steer restart-hard) the previous daemon's socket often
     * lingers for a few seconds after SIGTERM. Crashing immediately turned
     * every restart into a crash-loop of "Failed to listen" errors until the
     * port freed up — waiting out the handover is the correct behaviour. A
     * port that is STILL taken after the retry budget is a real conflict and
     * rethrows.
     *
     * @return void
     */
    protected function buildServer()
    {
        \Log::channel('websocket')->debug('Creating ServerFactory...', [
            'host' => $this->option('host'),
            'port' => $this->option('port'),
        ]);

        $maxAttempts = 30;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                \Log::channel('websocket')->debug('Configuring server with loop and routes...');
                $this->server = $this->laravel->make(ServerFactory::class, [
                    'host' => $this->option('host'),
                    'port' => $this->option('port'),
                ])
                    ->setLoop($this->loop)
                    ->withRoutes(WebSocketRouter::getRoutes())
                    ->setConsoleOutput($this->output)
                    ->createServer();

                // Forked message children close their inherited copy of this
                // socket, so none of them can keep the port bound (#2465).
                if (! ChildProcesses::registerListener($this->server->socket)) {
                    \Log::channel('websocket')->warning('Could not find the listening socket; forked children will keep it open.');
                }

                break;
            } catch (\RuntimeException $e) {
                $isAddrInUse = str_contains($e->getMessage(), 'EADDRINUSE')
                    || str_contains($e->getMessage(), 'Address already in use');

                if (! $isAddrInUse || $attempt === $maxAttempts) {
                    throw $e;
                }

                \Log::channel('websocket')->warning('Port busy (predecessor still shutting down?), retrying bind...', [
                    'port' => $this->option('port'),
                    'attempt' => $attempt,
                    'max_attempts' => $maxAttempts,
                ]);
                $this->components->warn("Port {$this->option('port')} busy, retrying bind ({$attempt}/{$maxAttempts})...");

                ($this->sleep)(1);
            }
        }

        \Log::channel('websocket')->debug('Server created and ready');
    }

    /**
     * Get the last restart data from cache.
     *
     * @return array
     */
    protected function getLastRestartData()
    {
        try {
            $data = Cache::store($this->cacheStore)->get('blax:websockets:restart');
        } catch (\Throwable $e) {
            \Log::channel('websocket')->warning('Unable to read websocket restart signal from cache store.', [
                'store' => $this->cacheStore,
                'error' => $e->getMessage(),
            ]);

            return ['time' => null, 'soft' => false];
        }

        // Handle legacy format (just timestamp) for backwards compatibility
        if (is_numeric($data)) {
            return ['time' => $data, 'soft' => false];
        }

        return $data ?? ['time' => null, 'soft' => false];
    }

    /**
     * Trigger shutdown based on the --soft option or restart signal.
     *
     * @return void
     */
    protected function triggerShutdown(bool $fromRestart = false)
    {
        // Check restart signal's soft flag first, then fall back to command option
        $useSoftShutdown = $fromRestart ? $this->restartSoftShutdown : $this->option('soft');

        \Log::channel('websocket')->debug('Triggering shutdown', [
            'from_restart' => $fromRestart,
            'use_soft_shutdown' => $useSoftShutdown,
        ]);

        if ($useSoftShutdown) {
            $this->triggerSoftShutdown();
        } else {
            $this->triggerHardShutdown();
        }
    }

    /**
     * Trigger a hard shutdown for the process.
     * Immediately stops the loop without gracefully closing connections.
     *
     * @return void
     */
    protected function triggerHardShutdown()
    {
        \Log::channel('websocket')->info('Triggering hard shutdown...');
        $this->line('Hard shutdown initiated, stopping server immediately...');

        // Stop the broadcast socket server
        $this->stopBroadcastSocket();

        // Reap the children that already exited, then stop and reap the ones
        // still running, so none is handed to PID 1 as an orphan.
        $this->reapChildren();
        $this->terminateChildren();

        $this->loop->stop();
    }

    /**
     * Trigger a soft shutdown for the process.
     * Gracefully closes all connections before stopping.
     *
     * @return void
     */
    protected function triggerSoftShutdown()
    {
        \Log::channel('websocket')->info('Triggering soft shutdown...');
        $this->line('Soft shutdown initiated, closing existing connections gracefully...');

        $channelManager = $this->laravel->make(ChannelManager::class);

        // Close the new connections allowance on this server.
        \Log::channel('websocket')->debug('Declining new connections...');
        $channelManager->declineNewConnections();

        // Whatever happens below, the loop stops within the deadline.
        $this->loop->addTimer(static::SOFT_SHUTDOWN_DEADLINE_SECONDS, function () {
            $this->finishSoftShutdown('Soft shutdown deadline reached, stopping loop...');
        });

        // Close all local connections. Ratchet runs the handler's onClose (which
        // unsubscribes the connection from its channels) once each stream closes,
        // so the handler must not be called here as well. Handler::onClose returns
        // void; chaining ->then() on it threw, the error was lost as a promise
        // rejection and the loop never stopped.
        \Log::channel('websocket')->debug('Getting local connections to close...');
        $channelManager->getLocalConnections()
            ->then(function ($connections) {
                \Log::channel('websocket')->debug('Closing connections...', ['count' => count($connections)]);

                foreach ($connections as $connection) {
                    try {
                        $connection->close();
                    } catch (\Throwable $e) {
                        \Log::channel('websocket')->warning('Closing a connection failed during soft shutdown', [
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                $this->loop->addTimer(static::SOFT_SHUTDOWN_GRACE_SECONDS, function () {
                    $this->finishSoftShutdown('All connections closed, stopping loop...');
                });
            })
            ->then(null, function ($reason) {
                \Log::channel('websocket')->warning('Soft shutdown could not list connections', [
                    'error' => $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason,
                ]);
                $this->finishSoftShutdown('Stopping loop after soft shutdown error...');
            });
    }

    /**
     * Stop the loop once at the end of a soft shutdown.
     */
    protected function finishSoftShutdown(string $message): void
    {
        if ($this->softShutdownFinished) {
            return;
        }
        $this->softShutdownFinished = true;

        \Log::channel('websocket')->debug($message);

        // Stop the broadcast socket server
        $this->stopBroadcastSocket();

        // Reap and stop the fork children before we exit (see
        // triggerHardShutdown).
        $this->reapChildren();
        $this->terminateChildren();

        $this->loop->stop();
    }

    /**
     * Stop the broadcast socket server if running.
     *
     * @return void
     */
    protected function stopBroadcastSocket(): void
    {
        try {
            if ($this->laravel->bound(BroadcastSocketServer::class)) {
                $broadcastServer = $this->laravel->make(BroadcastSocketServer::class);
                $broadcastServer->stop();
                \Log::channel('websocket')->debug('Broadcast socket server stopped');
            }
        } catch (\Throwable $e) {
            \Log::channel('websocket')->warning('Error stopping broadcast socket: ' . $e->getMessage());
        }
    }
}
