<?php

declare(strict_types=1);

namespace BlaxSoftware\LaravelWebSockets\Test\Cache;

use BlaxSoftware\LaravelWebSockets\Cache\IpcCache;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

/**
 * The files behind IpcCache: expiry, clean-up, and storage that is missing.
 * Runs on a directory of its own in place of /dev/shm.
 */
class IpcCacheStorageTest extends TestCase
{
    private string $ram;

    protected function setUp(): void
    {
        $this->ram = sys_get_temp_dir() . '/ipc-' . bin2hex(random_bytes(4));
        mkdir($this->ram);
        $this->useRamDirectory($this->ram);
    }

    protected function tearDown(): void
    {
        $this->useRamDirectory('/dev/shm');
        (new Filesystem)->deleteDirectory($this->ram);
    }

    private function useRamDirectory(string $path): void
    {
        $directory = new \ReflectionProperty(IpcCache::class, 'ramDir');
        $directory->setAccessible(true);
        $directory->setValue(null, $path);
        IpcCache::reset();
    }

    private function file(string $key): string
    {
        return $this->ram . '/laravel-ws-ipc/' . md5($key);
    }

    /** A file as put() writes it, with this expiry. */
    private function write(string $key, int $expiresAt): void
    {
        IpcCache::isTmpfs();
        file_put_contents($this->file($key), sprintf('%010d', $expiresAt) . serialize('value'));
    }

    public function test_an_expired_value_is_gone_and_its_file_too()
    {
        $this->write('old', time() - 1);
        $this->write('young', time() + 60);

        $this->assertNull(IpcCache::get('old'));
        $this->assertFalse(IpcCache::has('old'));
        $this->assertSame('value', IpcCache::get('young'));
    }

    public function test_cleanup_removes_only_what_has_expired()
    {
        $this->write('old', time() - 1);
        $this->write('older', time() - 1000);
        IpcCache::putMultiple(['a' => 1, 'b' => 2]);
        IpcCache::put('forever', 3, 0);
        // A file that can't be read is left alone.
        $socket = stream_socket_server('unix://' . $this->file('socket'));

        $this->assertSame(2, IpcCache::cleanup());

        fclose($socket);
        $this->assertFalse(IpcCache::has('old'));
        $this->assertSame([1, 2, 3], [IpcCache::get('a'), IpcCache::get('b'), IpcCache::get('forever')]);
    }

    public function test_an_unreadable_value_counts_as_missing()
    {
        IpcCache::isTmpfs();
        $socket = stream_socket_server('unix://' . $this->file('socket'));

        $this->assertTrue(IpcCache::has('socket'));
        $this->assertNull(IpcCache::get('socket'));

        fclose($socket);
    }

    public function test_storage_that_disappeared_does_not_throw()
    {
        IpcCache::put('key', 'value');
        (new Filesystem)->deleteDirectory($this->ram);

        $this->assertFalse(IpcCache::put('key', 'value'));
        $this->assertNull(IpcCache::get('key'));
        $this->assertTrue(IpcCache::forget('key'));
        $this->assertSame(0, IpcCache::cleanup());
    }

    public function test_without_a_ram_disk_it_uses_tmp()
    {
        $this->useRamDirectory($this->ram . '/none');
        $key = 'ipc-cache-storage-test-' . getmypid();

        $this->assertFalse(IpcCache::isTmpfs());
        $this->assertTrue(IpcCache::put($key, ['a' => 1]));
        $this->assertFileExists('/tmp/laravel-ws-ipc/' . md5($key));
        $this->assertSame(['a' => 1], IpcCache::get($key));

        IpcCache::forget($key);
    }
}
