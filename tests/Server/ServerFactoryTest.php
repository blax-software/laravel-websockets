<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Server;

use BlaxSoftware\LaravelWebSockets\Facades\WebSocketRouter;
use BlaxSoftware\LaravelWebSockets\Server\HealthHandler;
use BlaxSoftware\LaravelWebSockets\Server\MockableConnection;
use BlaxSoftware\LaravelWebSockets\Test\TestCase;
use React\Promise\Deferred;
use React\Socket\Connector;

class ServerFactoryTest extends TestCase
{
    /** Send a plain HTTP request to the server under test and return the answer. */
    private function request(string $request): string
    {
        $address = $this->server->socket->getAddress();
        $answer = new Deferred;

        (new Connector(['tls' => ['verify_peer' => false, 'verify_peer_name' => false], 'dns' => false], $this->loop))
            ->connect($address)
            ->then(function ($connection) use ($request, $answer) {
                $received = '';
                $connection->on('data', function ($data) use (&$received) {
                    $received .= $data;
                });
                $connection->on('close', function () use (&$received, $answer) {
                    $answer->resolve($received);
                });
                $connection->write($request);
            }, fn ($error) => $answer->reject($error));

        return $this->await($answer->promise());
    }

    public function test_health_is_served_over_http()
    {
        $this->startServer();

        $answer = $this->request("GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n");

        $this->assertStringStartsWith('HTTP/1.1 200 OK', $answer);
        $this->assertStringEndsWith('{"ok":true}', $answer);
    }

    public function test_an_unknown_path_is_a_404()
    {
        $this->startServer();

        $this->assertStringStartsWith('HTTP/1.1 404', $this->request("GET /nowhere HTTP/1.1\r\nHost: localhost\r\n\r\n"));
    }

    public function test_a_certificate_turns_on_tls()
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 1);
        openssl_x509_export($certificate, $certificatePem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents($path = static::runtimePath('server.pem'), $certificatePem . $keyPem);
        config(['websockets.ssl' => ['local_cert' => $path, 'verify_peer' => false]]);

        $this->startServer();

        $this->assertStringStartsWith('tls://127.0.0.1:', $this->server->socket->getAddress());
        $this->assertStringEndsWith('{"ok":true}', $this->request("GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n"));
    }

    public function test_registered_routes_are_listed_until_the_server_starts()
    {
        $this->assertTrue(WebSocketRouter::getCustomRoutes()['get']->has('/test'));
        $this->assertCount(0, WebSocketRouter::getRoutes());

        WebSocketRouter::registerRoutes();

        $this->assertNotNull(WebSocketRouter::getRoutes()->get('/test'));
    }

    public function test_the_health_endpoint_ignores_everything_but_the_request()
    {
        $connection = $this->newConnection();
        $health = new HealthHandler;

        $health->onMessage($connection, 'hello');
        $health->onError($connection, new \RuntimeException('reset'));
        $health->onClose($connection);

        $connection->assertNothingSent();
        $this->assertFalse($connection->closed);
    }

    public function test_a_mockable_connection_only_carries_its_identity()
    {
        $connection = new MockableConnection('1234', '1.1');

        $this->assertSame('1234', $connection->app->id);
        $this->assertSame('1.1', $connection->socketId);
        $this->assertNull($connection->send('{}'));
        $this->assertNull($connection->close());
    }
}
