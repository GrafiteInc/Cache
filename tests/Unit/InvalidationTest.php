<?php

namespace Tests\Unit;

use Tests\TestCase;
use Grafite\Cache\CacheConnection;
use Grafite\Cache\Stores\SqliteStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class InvalidationTest extends TestCase
{
    protected function connection()
    {
        return DB::connection(CacheConnection::NAME);
    }

    protected function keys(): array
    {
        return $this->connection()->table('cache')->pluck('key')->map(fn ($key) => (string) $key)->sort()->values()->all();
    }

    protected function putKeys(array $keys): void
    {
        foreach ($keys as $key) {
            Cache::put($key, 'value', 60);
        }
    }

    public function testForgetPrefixRemovesOnlyKeysStartingWithThePrefix()
    {
        $this->freshDatabase();

        $this->putKeys(['user-1', 'user-2', 'admin-user-1', 'User-3', 'use']);

        $this->assertTrue(Cache::forgetPrefix('user-'));

        $this->assertSame(['User-3', 'admin-user-1', 'use'], $this->keys());
    }

    public function testForgetPrefixMatchesGlobMetacharactersLiterally()
    {
        $this->freshDatabase();

        $this->putKeys(['a*1', 'ab', 'a?1', 'ax1', 'a[b]1', 'ab]1', 'b]1']);

        Cache::forgetPrefix('a*');
        $this->assertSame(['a?1', 'a[b]1', 'ab', 'ab]1', 'ax1', 'b]1'], $this->keys());

        Cache::forgetPrefix('a?');
        $this->assertSame(['a[b]1', 'ab', 'ab]1', 'ax1', 'b]1'], $this->keys());

        Cache::forgetPrefix('a[b]');
        $this->assertSame(['ab', 'ab]1', 'ax1', 'b]1'], $this->keys());
    }

    public function testForgetPrefixWithEmptyPrefixDeletesNothing()
    {
        $this->freshDatabase();

        $this->putKeys(['one', 'two']);

        $this->assertTrue(Cache::forgetPrefix(''));

        $this->assertSame(['one', 'two'], $this->keys());
    }

    public function testForgetPrefixHandlesNumericPrefixes()
    {
        $this->freshDatabase();

        $this->putKeys(['123abc', '1234', '0zz', '500', 'abc']);

        Cache::forgetPrefix('123');

        $this->assertSame(['0zz', '500', 'abc'], $this->keys());
    }

    public function testForgetPrefixAppliesTheStorePrefix()
    {
        $this->freshDatabase();

        (new SqliteStore)->put('user-1', 'value', 60);

        app('config')->set('cache.stores.sqlite.prefix', 'app1_');

        $store = new SqliteStore;
        $store->put('user-1', 'value', 60);
        $store->put('post-1', 'value', 60);

        $this->assertTrue($store->forgetPrefix('user-'));

        $this->assertSame(['app1_post-1', 'user-1'], $this->keys());
    }

    public function testForgetPrefixUsesThePrimaryKeyIndex()
    {
        $this->freshDatabase();

        $store = new class extends SqliteStore
        {
            public function prefixQuery(string $prefix)
            {
                return $this->wherePrefix($this->table(), $prefix);
            }
        };

        foreach (['user-', 'a*b', 'x[y]'] as $prefix) {
            $query = $store->prefixQuery($prefix);

            $plan = collect($this->connection()->select('EXPLAIN QUERY PLAN '.$query->toSql(), $query->getBindings()))
                ->map(fn ($row) => ((array) $row)['detail'])
                ->implode(' ');

            $this->assertStringContainsString('USING', $plan, "Prefix [{$prefix}] should use an index: {$plan}");
            $this->assertStringContainsString('INDEX', $plan, "Prefix [{$prefix}] should use an index: {$plan}");
            $this->assertStringNotContainsString('SCAN', $plan, "Prefix [{$prefix}] should not scan: {$plan}");
        }
    }

    public function testForgetLikeMatchesSubstrings()
    {
        $this->freshDatabase();

        $this->putKeys(['user-1', 'admin-user-2', 'post-1']);

        $this->assertTrue(Cache::forgetLike('user'));

        $this->assertSame(['post-1'], $this->keys());
    }

    public function testForgetLikeMatchesWildcardsLiterally()
    {
        $this->freshDatabase();

        $this->putKeys(['user_1', 'userX1', '50%off', '50xoff', 'back\\slash', 'backslash']);

        Cache::forgetLike('user_1');
        Cache::forgetLike('50%');
        Cache::forgetLike('k\\s');

        $this->assertSame(['50xoff', 'backslash', 'userX1'], $this->keys());
    }

    public function testForgetLikeWithEmptyQueryDeletesNothing()
    {
        $this->freshDatabase();

        $this->putKeys(['one', 'two']);

        $this->assertTrue(Cache::forgetLike(''));
        $this->assertTrue(Cache::forgetLike(null));
        $this->assertTrue((new SqliteStore)->forgetLike(''));

        $this->assertSame(['one', 'two'], $this->keys());
    }

    public function testForgetLikeInChunksWithEmptyQueryDeletesNothing()
    {
        $this->freshDatabase();

        $this->putKeys(['one', 'two']);

        $this->assertSame(0, (new SqliteStore)->forgetLikeInChunks(''));

        $this->assertSame(['one', 'two'], $this->keys());
    }

    public function testForgetLikeWithOnlyWildcardsMatchesThemLiterally()
    {
        $this->freshDatabase();

        $this->putKeys(['a', 'b_c', '100%']);

        Cache::forgetLike('%');
        $this->assertSame(['a', 'b_c'], $this->keys());

        Cache::forgetLike('_');
        $this->assertSame(['a'], $this->keys());
    }

    public function testForgetLikeInChunksRemovesEveryMatch()
    {
        $this->freshDatabase();

        $matching = ['a_user_1', 'b_user_2', 'c_user_3', 'd_user_4', 'e_user_5', 'f_user_6', 'g_user_7'];

        $this->putKeys(array_merge($matching, ['a-other', 'userX', 'z-post']));

        $batches = [];

        $deleted = (new SqliteStore)->forgetLikeInChunks('_user_', 2, function ($count) use (&$batches) {
            $batches[] = $count;
        });

        $this->assertSame(7, $deleted);
        $this->assertSame([2, 2, 2, 1], $batches);
        $this->assertSame(['a-other', 'userX', 'z-post'], $this->keys());
    }

    public function testForgetLikeCommandRemovesMatchesInBatches()
    {
        $this->freshDatabase();

        $this->putKeys(['a_user_1', 'b_user_2', 'c_user_3', 'userX']);

        $this->artisan('sql-cache:forget-like', ['query' => '_user_', '--chunk' => 2])
            ->expectsOutput('Removed 3 cache entries matching "_user_".')
            ->assertExitCode(0);

        $this->assertSame(['userX'], $this->keys());
    }

    public function testForgetLikeCommandRejectsInvalidInput()
    {
        $this->freshDatabase();

        $this->putKeys(['one']);

        $this->artisan('sql-cache:forget-like', ['query' => ''])->assertExitCode(1);
        $this->artisan('sql-cache:forget-like', ['query' => 'one', '--chunk' => 0])->assertExitCode(1);

        $this->assertSame(['one'], $this->keys());
    }
}
