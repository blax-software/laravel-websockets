<?php

namespace BlaxSoftware\LaravelWebSockets\Contracts;

use BlaxSoftware\LaravelWebSockets\Apps\App;
use React\Promise\PromiseInterface;

interface AppManager
{
    /**
     * Get all apps.
     *
     * @return PromiseInterface
     */
    public function all(): PromiseInterface;

    /**
     * Get app by id.
     *
     * @param  string|int  $appId
     * @return PromiseInterface
     */
    public function findById($appId): PromiseInterface;

    /**
     * Get app by app key.
     *
     * The WebSocket handler reads the result inside onOpen, on the server's
     * event loop, so the returned promise must already be settled (resolved
     * with the App or null, or rejected). A still pending promise refuses the
     * connection.
     *
     * @param  string  $appKey
     * @return PromiseInterface
     */
    public function findByKey($appKey): PromiseInterface;

    /**
     * Get app by secret.
     *
     * @param  string  $appSecret
     * @return PromiseInterface
     */
    public function findBySecret($appSecret): PromiseInterface;

    /**
     * Create a new app.
     *
     * @param  $appData
     * @return PromiseInterface
     */
    public function createApp($appData): PromiseInterface;
}
