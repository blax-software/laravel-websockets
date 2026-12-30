<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Apps;

use BlaxSoftware\LaravelWebSockets\Apps\App;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;

class AppLookupTest extends TestCase
{
    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('websockets.apps', [[
            'id' => '7',
            'key' => 'key',
            'secret' => 'secret',
            'name' => 'Chat',
            'host' => 'ws.example.com',
            'path' => 'live',
            'capacity' => 5,
            'enable_client_messages' => true,
            'enable_statistics' => false,
            'allowed_origins' => ['example.com'],
        ]]);
    }

    public function test_an_app_is_found_by_id_key_and_secret_with_all_its_settings()
    {
        foreach ([App::findById('7'), App::findByKey('key'), App::findBySecret('secret')] as $lookup) {
            $app = $this->await($lookup);

            $this->assertInstanceOf(App::class, $app);
            $this->assertSame(
                ['7', 'key', 'secret', 'Chat', 'ws.example.com', 'live', 5, true, false, ['example.com']],
                [$app->id, $app->key, $app->secret, $app->name, $app->host, $app->path, $app->capacity, $app->clientMessagesEnabled, $app->statisticsEnabled, $app->allowedOrigins]
            );
        }
    }

    public function test_an_unknown_app_is_null()
    {
        $this->assertNull($this->await(App::findById('8')));
        $this->assertNull($this->await(App::findByKey('other')));
        $this->assertNull($this->await(App::findBySecret('other')));
    }
}
