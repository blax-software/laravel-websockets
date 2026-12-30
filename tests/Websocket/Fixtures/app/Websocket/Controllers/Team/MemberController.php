<?php

namespace App\Websocket\Controllers\Team;

use BlaxSoftware\LaravelWebSockets\Websocket\Controller;

class MemberController extends Controller
{
    public function index()
    {
        return ['Ada', 'Grace'];
    }
}
