<?php

namespace App\Websocket\Controllers;

use BlaxSoftware\LaravelWebSockets\Websocket\Controller;

/**
 * No $need_auth: signed-in clients only. Each lifecycle step leaves a mark.
 */
class LedgerController extends Controller
{
    public static array $steps = [];

    /** The hook ('boot' or 'booted') that stops the message. */
    public static ?string $stopAt = null;

    public function boot()
    {
        self::$steps[] = 'boot';

        return self::$stopAt === 'boot' ? false : null;
    }

    public function booted()
    {
        self::$steps[] = 'booted';

        return self::$stopAt === 'booted' ? false : null;
    }

    public function unboot(): void
    {
        self::$steps[] = 'unboot';
    }

    public function show($connection, $data, $channel)
    {
        self::$steps[] = 'show';

        return ['user' => auth()->id(), 'page' => $data['page'] ?? null, 'channel' => $channel];
    }
}
