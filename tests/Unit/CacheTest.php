<?php

namespace Tests\Unit;

use Throwable;
use Tests\TestCase;
use ReflectionProperty;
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

    public function testPutManyIsChunkedBelowTheBindLimit()
    {
        $this->freshDatabase();
        $this->setMaxBindings(9); // 3 rows per upsert

        $values = [];
        foreach (range(1, 7) as $i) {
            $values["key{$i}"] = "value{$i}";
        }

        $connection = DB::connection(CacheConnection::NAME);
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->assertTrue(Cache::putMany($values, 60));

        $inserts = array_filter(
            $connection->getQueryLog(),
            fn ($query) => str_starts_with(strtolower($query['query']), 'insert')
        );
        $connection->disableQueryLog();

        $this->assertCount(3, $inserts);
        foreach ($inserts as $insert) {
            $this->assertLessThanOrEqual(9, count($insert['bindings']));
        }

        $this->assertSame($values, Cache::many(array_keys($values)));
    }

    public function testPutManyIsAtomicAcrossChunks()
    {
        $this->freshDatabase();
        $this->setMaxBindings(9); // 3 rows per upsert

        $values = [
            'a' => 1, 'b' => 2, 'c' => 3, // first chunk is written...
            'd' => 4, 'e' => fn () => 'not serializable', // ...second chunk throws
        ];

        try {
            Cache::putMany($values, 60);
            $this->fail('Expected serialization of a closure to throw.');
        } catch (Throwable $e) {
            $this->assertStringContainsString('Closure', $e->getMessage());
        }

        $this->assertSame(0, DB::connection(CacheConnection::NAME)->table('cache')->count());
    }

    public function testManyIsChunkedAndKeepsRequestedOrder()
    {
        $this->freshDatabase();

        foreach (['a', 'b', 'c', 'd', 'e', 'old'] as $key) {
            Cache::put($key, "value-{$key}", 60);
        }

        DB::connection(CacheConnection::NAME)
            ->table('cache')
            ->where('key', 'old')
            ->update(['expiration' => time() - 10]);

        $this->setMaxBindings(7); // 3 keys per select, expired cleanup fits too

        $connection = DB::connection(CacheConnection::NAME);
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $result = Cache::many(['e', 'missing', 'b', 'old', 'a', 'd', 'nope', 'c']);

        $log = $connection->getQueryLog();
        $connection->disableQueryLog();

        $this->assertSame([
            'e' => 'value-e',
            'missing' => null,
            'b' => 'value-b',
            'old' => null,
            'a' => 'value-a',
            'd' => 'value-d',
            'nope' => null,
            'c' => 'value-c',
        ], $result);

        $selects = array_filter($log, fn ($query) => str_starts_with(strtolower($query['query']), 'select'));
        $this->assertCount(3, $selects);
        foreach ($log as $query) {
            $this->assertLessThanOrEqual(7, count($query['bindings']));
        }

        $this->assertFalse($connection->table('cache')->where('key', 'old')->exists());
    }

    public function testBulkOperationsHandleMoreKeysThanSqliteAllowsInOneStatement()
    {
        $this->freshDatabase();
        config(['cache.stores.sqlite.encrypted' => false]);

        // Above SQLite's stock limit of 32,766 host parameters. Some builds (e.g. macOS)
        // raise it to 250,000; the chunk-size tests above cover those.
        $values = [];
        for ($i = 0; $i < 33000; $i++) {
            $values["bulk-{$i}"] = $i;
        }

        $this->assertTrue(Cache::putMany($values, 60));
        $this->assertSame($values, Cache::many(array_keys($values)));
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

    /**
     * Lower the store's bind limit so chunking is observable with small inputs.
     */
    protected function setMaxBindings(int $limit): void
    {
        (new ReflectionProperty(Cache::store()->getStore(), 'maxBindings'))
            ->setValue(Cache::store()->getStore(), $limit);
    }
}
