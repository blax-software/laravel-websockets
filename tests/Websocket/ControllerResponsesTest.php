<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Websocket;

use BlaxSoftware\LaravelWebSockets\Channels\Channel;
use BlaxSoftware\LaravelWebSockets\Test\Mocks\Connection;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Concerns\RecordsLogs;
use BlaxSoftware\LaravelWebSockets\Test\Websocket\Fixtures\RecordingIpc;
use BlaxSoftware\LaravelWebSockets\Websocket\Controller;
use BlaxSoftware\LaravelWebSockets\Websocket\Controllers\ExampleController;
use BlaxSoftware\LaravelWebSockets\Websocket\Controllers\PusherController;
use BlaxSoftware\LaravelWebSockets\Websocket\MockConnectionSocketPair;

/**
 * progress(), success(), error(), broadcast() and whisper()
 * (AGENTS.md section 2), and the two controllers the package brings.
 */
class ControllerResponsesTest extends TestCase
{
    use RecordsLogs;

    private Channel $office;

    public function setUp(): void
    {
        parent::setUp();

        $this->recordLogs();
        $this->office = $this->channelManager->findOrCreate('1234', 'office');
    }

    private function member(string $socketId, string $channel = 'office'): Connection
    {
        $connection = new Connection;
        $connection->socketId = $socketId;
        $this->channelManager->findOrCreate('1234', $channel)->saveConnection($connection);

        return $connection;
    }

    private function controller($connection, ?Channel $channel): Controller
    {
        return new Controller($connection, $channel, 'desk.open[u1]', $this->channelManager);
    }

    public function test_progress_and_success_carry_their_suffix()
    {
        $connection = $this->member('1.1');
        $controller = $this->controller($connection, $this->office);

        $this->assertTrue($controller->progress(['step' => 1]));
        $this->assertTrue($controller->progress('half', 'desk.close', 'cellar'));
        $this->assertTrue($controller->success(['ok' => true]));
        $this->assertTrue($controller->success(null, 'desk.close', 'cellar'));

        $this->assertSame([
            ['event' => 'desk.open[u1]:progress', 'data' => ['step' => 1], 'channel' => 'office'],
            ['event' => 'desk.close:progress', 'data' => 'half', 'channel' => 'cellar'],
            ['event' => 'desk.open[u1]:response', 'data' => ['ok' => true], 'channel' => 'office'],
            ['event' => 'desk.close:response', 'data' => null, 'channel' => 'cellar'],
        ], $connection->sentData);
    }

    public function test_a_payload_with_only_a_data_key_is_sent_as_it_is()
    {
        $connection = $this->member('1.1');

        $this->controller($connection, $this->office)->success(['data' => [1, 2]]);

        $this->assertSame(['data' => [1, 2]], $connection->sentData[0]['data']);
    }

    public function test_an_error_text_becomes_the_message_and_is_logged()
    {
        $connection = $this->member('1.1');

        $line = __LINE__ + 1;
        $this->assertTrue($this->controller($connection, $this->office)->error('Closed'));

        $this->assertSame([
            'event' => 'desk.open[u1]:error',
            'data' => ['message' => 'Closed', 'trace' => $line],
            'channel' => 'office',
        ], $connection->sentData[0]);
        $this->assertNotNull($this->loggedLine('error', 'Send error: Closed'));
    }

    public function test_broadcast_reaches_the_others_on_the_channel()
    {
        $sender = $this->member('1.1');
        $other = $this->member('2.2');
        $stranger = $this->member('3.3', 'cellar');

        $this->controller($sender, $this->office)->broadcast('Lunch', 'desk.news');

        $this->assertSame(
            [['event' => 'desk.news', 'data' => ['message' => 'Lunch'], 'channel' => 'office']],
            $other->sentData
        );
        $sender->assertNothingSent();
        $stranger->assertNothingSent();

        $this->controller($sender, $this->office)->broadcast(['n' => 2], including_self: true);

        $this->assertSame(
            [['event' => 'desk.open[u1]', 'data' => ['n' => 2], 'channel' => 'office']],
            $sender->sentData
        );
    }

    public function test_broadcast_without_a_channel_is_an_error_for_the_sender()
    {
        $sender = $this->member('1.1');

        $this->controller($sender, null)->broadcast('Lunch');

        $this->assertSame('desk.open[u1]:error', $sender->sentData[0]['event']);
        $this->assertSame('Channel not found', $sender->sentData[0]['data']['message']);
        $this->assertNull($sender->sentData[0]['channel']);
    }

    public function test_whisper_reaches_each_named_socket_once_on_any_channel()
    {
        $sender = $this->member('1.1');
        $target = $this->member('22', 'cellar');
        $this->channelManager->findOrCreate('1234', 'attic')->saveConnection($target);
        $bystander = $this->member('3.3');

        $this->controller($sender, $this->office)->whisper('Psst', 'desk.hint', ['22']);

        $this->assertSame(
            [['event' => 'desk.hint', 'data' => ['message' => 'Psst'], 'channel' => 'office']],
            $target->sentData
        );
        $sender->assertNothingSent();
        $bystander->assertNothingSent();
    }

    public function test_in_a_message_child_the_parent_delivers()
    {
        $ipc = new RecordingIpc;
        $controller = $this->controller(new MockConnectionSocketPair($this->member('1.1'), $ipc), $this->office);

        $controller->broadcast('Lunch', 'desk.news', null, true);
        $controller->whisper(['n' => 1], 'desk.hint', ['2.2'], 'cellar');

        $this->assertStringStartsWith('B:', $ipc->frames[0]);
        $this->assertSame([
            'event' => 'desk.news',
            'data' => ['message' => 'Lunch'],
            'channel' => 'office',
            'including_self' => true,
        ], json_decode(substr($ipc->frames[0], 2), true));

        $this->assertStringStartsWith('W:', $ipc->frames[1]);
        $this->assertSame([
            'event' => 'desk.hint',
            'data' => ['n' => 1],
            'channel' => 'cellar',
            'socket_ids' => ['2.2'],
        ], json_decode(substr($ipc->frames[1], 2), true));
    }

    public function test_a_subclass_can_read_the_uniquifier_of_an_event()
    {
        $subclass = new class($this->member('1.1'), $this->office, 'x.y', $this->channelManager) extends Controller {
            public static function uniquifier(string $event): ?string
            {
                return self::get_uniquifyer($event);
            }
        };

        $this->assertSame('[u1]', $subclass::uniquifier('desk.open[u1]'));
        $this->assertNull($subclass::uniquifier('desk.open'));
    }

    public function test_the_example_controller_greets_the_user()
    {
        $user = new \BlaxSoftware\LaravelWebSockets\Test\Models\User(['name' => 'Ada']);
        auth()->setUser($user);
        $connection = $this->member('1.1');

        $example = new ExampleController($connection, $this->office, 'example.index', $this->channelManager);

        $this->assertTrue($example->need_auth);
        $this->assertSame(
            ['data' => ['Hi mom!'], 'meta' => ['user' => $user]],
            $example->index($connection, [], 'office')
        );
    }

    public function test_the_pusher_controller_confirms_to_guests()
    {
        $connection = $this->member('1.1');
        $pusher = new PusherController($connection, $this->office, 'pusher.subscribe', $this->channelManager);

        $this->assertFalse($pusher->need_auth);
        $this->assertTrue($pusher->subscribe($connection, [], 'office'));
        $this->assertTrue($pusher->unsubscribe($connection, [], 'office'));

        // unsubscribe() names the event of subscribe(), today.
        $confirmation = ['event' => 'channel:joined:response', 'data' => [], 'channel' => 'office'];
        $this->assertSame([$confirmation, $confirmation], $connection->sentData);
    }
}
