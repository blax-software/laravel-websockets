<?php

namespace BlaxSoftware\LaravelWebSockets\Test\Mocks;

/**
 * The other end of the broadcast socket, in a process of its own because
 * BroadcastClient blocks. It writes every line it gets to a log, numbered by
 * connection, and answers with the next scripted reply:
 *
 * - a string is sent as a line
 * - null closes the connection without an answer
 * - ['reply' => string, 'close' => true] answers and closes
 *
 * After the last one it keeps answering {"success":true}.
 */
class BroadcastPeer
{
    private int $pid;

    private string $log;

    public function __construct(string $socketPath, array $replies = [])
    {
        $this->log = $socketPath . '.log';
        @unlink($socketPath);
        file_put_contents($this->log, '');

        $server = stream_socket_server('unix://' . $socketPath);
        $this->pid = pcntl_fork();

        if ($this->pid === 0) {
            $this->serve($server, $replies);
            // No exit(): that would run PHPUnit's shutdown functions here.
            posix_kill(getmypid(), SIGKILL);
        }

        fclose($server);
    }

    private function serve($server, array $replies): void
    {
        $connections = 0;

        while ($client = @stream_socket_accept($server, 20)) {
            $connections++;

            while (($line = fgets($client)) !== false) {
                file_put_contents($this->log, json_encode([$connections, json_decode($line, true)]) . "\n", FILE_APPEND);

                $reply = $replies === [] ? '{"success":true}' : array_shift($replies);

                if ($reply === null) {
                    break;
                }

                fwrite($client, (is_array($reply) ? $reply['reply'] : $reply) . "\n");

                if (is_array($reply)) {
                    break;
                }
            }

            fclose($client);
        }
    }

    /**
     * The payloads received so far.
     */
    public function received(): array
    {
        return array_column($this->log(), 1);
    }

    /**
     * The number of the connection each payload came in on.
     */
    public function connections(): array
    {
        return array_column($this->log(), 0);
    }

    private function log(): array
    {
        return array_map(fn ($line) => json_decode($line, true), file($this->log, FILE_IGNORE_NEW_LINES));
    }

    public function stop(): void
    {
        posix_kill($this->pid, SIGKILL);
        pcntl_waitpid($this->pid, $status);
    }
}
