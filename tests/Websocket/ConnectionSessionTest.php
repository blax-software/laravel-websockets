<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Websocket\ConnectionSession;

/**
 * wsSession(), AGENTS.md section 6. A new ConnectionSession stands for the
 * next message child.
 */
class ConnectionSessionTest extends TestCase
{
    public function test_what_one_message_saves_the_next_one_reads()
    {
        $session = new ConnectionSession('1.1');
        $this->assertTrue($session->isEmpty());
        $this->assertFalse($session->isDirty());
        $this->assertSame('1.1', $session->getSocketId());

        $session->put('step', 'cart')->put('note', null);
        $this->assertTrue($session->isDirty());
        $this->assertSame([], (new ConnectionSession('1.1'))->all(), 'Nothing is stored before save()');

        $session->save();
        $this->assertFalse($session->isDirty());

        $next = new ConnectionSession('1.1');
        $this->assertSame('cart', $next->get('step'));
        $this->assertTrue($next->has('note'));
        $this->assertFalse($next->has('other'));
        $this->assertSame('none', $next->get('other', 'none'));
        $this->assertSame(['step' => 'cart', 'note' => null], $next->all());
        $this->assertFalse($next->isEmpty());

        $this->assertSame([], (new ConnectionSession('2.2'))->all(), 'Another socket has its own');
    }

    public function test_it_counts()
    {
        $session = new ConnectionSession('1.1');

        $this->assertSame(1, $session->increment('sent'));
        $this->assertSame(6, $session->increment('sent', 5));
        $this->assertSame(6, $session->get('sent'));
    }

    public function test_forgetting_the_last_key_clears_the_stored_session()
    {
        (new ConnectionSession('1.1'))->put('step', 'cart')->save();

        $session = new ConnectionSession('1.1');
        $session->forget('unknown');
        $this->assertFalse($session->isDirty());

        $session->forget('step')->save();

        $this->assertFalse(cache()->has('ws_session_1.1'));
    }

    public function test_an_unchanged_session_is_not_written()
    {
        $session = new ConnectionSession('1.1');
        $session->get('step');
        cache()->put('ws_session_1.1', ['step' => 'from another child']);

        $session->save();

        $this->assertSame(['step' => 'from another child'], cache()->get('ws_session_1.1'));
    }

    public function test_replace_and_flush()
    {
        $session = (new ConnectionSession('1.1'))->put('old', 1)->replace(['new' => 2]);
        $session->save();
        $this->assertSame(['new' => 2], (new ConnectionSession('1.1'))->all());

        $session->flush();

        $this->assertTrue($session->isEmpty());
        $this->assertFalse($session->isDirty());
        $this->assertTrue((new ConnectionSession('1.1'))->isEmpty());
    }
}
