<?php

namespace App\Http\Controllers\Api;

use BlaxSoftware\LaravelWebSockets\Attributes\Websocket;

#[Websocket]
class StatusController extends BaseStatusController
{
    public static function make(): self
    {
        return new self;
    }

    public function index()
    {
        return ['status' => 'up'];
    }

    #[Websocket(needAuth: true)]
    public function secret(?string $key)
    {
        return ['user' => auth()->id(), 'key' => $key, 'request' => request('page')];
    }
}
