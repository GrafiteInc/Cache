<?php

namespace Tests\Unit;

use Tests\TestCase;
use Grafite\Cache\CacheConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class CacheTest extends TestCase
{
    public function testCacheProvider()
    {
        $this->freshDatabase();

        // Put a value
        Cache::put('foo', 'bar', 60);

        $value = Cache::get('foo');

        $this->assertEquals('bar', $value);
    }

    public function testCacheKeyMaker()
    {
        $this->freshDatabase();

        // Put a value
        $key = cache()->key('foo', ['bar']);

        cache()->put($key, 'bar', 60);

        $value = Cache::get($key);

        $this->assertEquals('bar', $value);
    }

    public function testManyReturnsValuesInRequestedOrder()
    {
        $this->freshDatabase();

        Cache::put('a', 'alpha', 60);
        Cache::put('b', ['nested' => true], 60);
        Cache::put('1', 'one', 60);
        Cache::put('old', 'stale', 60);

        DB::connection(CacheConnection::NAME)
            ->table('cache')
            ->where('key', 'old')
            ->update(['expiration' => time() - 10]);

        $this->assertSame([
            'b' => ['nested' => true],
            'missing' => null,
            'a' => 'alpha',
            1 => 'one',
            'old' => null,
        ], Cache::many(['b', 'missing', 'a', '1', 'old']));
    }

    public function testCacheLocksTable()
    {
        $this->freshDatabase(withLocks: true);

        $lock = cache()->lock('foo-bar', 10);
        $value = 'bar';

        if ($lock->get()) {
            // Lock acquired for 10 seconds...
            $this->assertEquals('bar', $value);

            $lock->release();
        }
    }
}
