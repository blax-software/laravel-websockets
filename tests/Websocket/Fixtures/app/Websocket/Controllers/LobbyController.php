<?php

namespace App\Websocket\Controllers;

use BlaxSoftware\LaravelWebSockets\Websocket\Controller;

/**
 * Open to guests. Uses every way of answering.
 */
class LobbyController extends Controller
{
    public $need_auth = false;

    public static function describe(): string
    {
        return 'not an event';
    }

    public function __invoke()
    {
        return 'not an event';
    }

    public function whoami()
    {
        return ['user' => auth()->id(), 'name' => request('name')];
    }

    public function count()
    {
        return ['count' => wsSession()->increment('count')];
    }

    public function stream()
    {
        $this->progress(['step' => 1]);
        $this->progress(['step' => 2], 'lobby.other', 'elsewhere');

        return $this->success(['done' => true]);
    }

    public function refuse()
    {
        return $this->error('Not today');
    }

    public function shout($connection, $data)
    {
        $this->broadcast($data['text'], 'lobby.shouted', null, $data['self'] ?? false);

        return false;
    }

    public function hint($connection, $data)
    {
        $this->whisper($data['text'], 'lobby.hinted', $data['sockets']);

        return false;
    }

    public function fail($connection, $data)
    {
        throw new \RuntimeException('The database password is hunter2');
    }

    public function lostDatabase()
    {
        throw new \RuntimeException('SQLSTATE[HY000] [2006] MySQL server has gone away');
    }

    public function check()
    {
        return request()->validate(['email' => 'required']);
    }

    public function seat($connection, $data, $channel, $row = null, $number = null)
    {
        return true;
    }
}
