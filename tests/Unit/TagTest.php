<?php

namespace Tests\Unit;

use Tests\TestCase;
use Grafite\Cache\CacheConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class TagTest extends TestCase
{
    protected function connection()
    {
        return DB::connection(CacheConnection::NAME);
    }

    protected function keys(): array
    {
        return $this->connection()->table('cache')->orderBy('key')->pluck('key')->map(fn ($key) => (string) $key)->all();
    }

    protected function putTagged(string $key, array $tags, $value = 'value', int $seconds = 60): void
    {
        Cache::put(Cache::key($key, $tags), $value, $seconds);
    }

    public function testForgetTagRemovesOnlyExactMatches()
    {
        $this->freshDatabase();

        $this->putTagged('one', ['bar']);
        $this->putTagged('two', ['foo', 'bar']);
        $this->putTagged('three', ['ba']);
        $this->putTagged('four', ['Bar']);
        $this->putTagged('five', ['barn', 'foo']);

        $this->assertTrue(Cache::forgetTag('bar'));

        $this->assertSame(['five:barn|foo', 'four:Bar', 'three:ba'], $this->keys());
    }

    public function testForgetTagIgnoresUntaggedEntries()
    {
        $this->freshDatabase();

        Cache::put('plain', 'value', 60);
        Cache::put('rate-limiter-key', 1, 60);
        $this->putTagged('tagged', ['bar']);

        $this->assertTrue(Cache::forgetTag('bar'));

        $this->assertSame(['plain', 'rate-limiter-key'], $this->keys());
    }

    public function testForgetTagsRequiresAllTags()
    {
        $this->freshDatabase();

        Cache::put('plain', 'value', 60);
        $this->putTagged('both', ['a', 'b']);
        $this->putTagged('all', ['c', 'b', 'a']);
        $this->putTagged('only-a', ['a']);
        $this->putTagged('only-b', ['b']);

        $this->assertTrue(Cache::forgetTags(['a', 'b']));

        $this->assertSame(['only-a:a', 'only-b:b', 'plain'], $this->keys());
    }

    public function testForgetTagsWithNoTagsDeletesNothing()
    {
        $this->freshDatabase();

        $this->putTagged('both', ['a', 'b']);

        $this->assertTrue(Cache::forgetTags([]));

        $this->assertSame(['both:a|b'], $this->keys());
    }

    public function testGetTagReturnsMatchingValues()
    {
        $this->freshDatabase();

        Cache::put('plain', 'untagged', 60);
        $this->putTagged('one', ['bar'], 'first');
        $this->putTagged('two', ['foo', 'bar'], ['second']);
        $this->putTagged('three', ['foo'], 'third');

        $values = Cache::getTag('bar');

        $this->assertEqualsCanonicalizing(['first', ['second']], $values->all());
        $this->assertSame([0, 1], $values->keys()->all());
    }

    public function testGetTagSkipsExpiredEntries()
    {
        $this->freshDatabase();

        $this->putTagged('fresh', ['bar'], 'fresh');
        $this->putTagged('stale', ['bar'], 'stale');

        $this->connection()->table('cache')
            ->where('key', 'stale:bar')
            ->update(['expiration' => time() - 10]);

        $this->assertSame(['fresh'], Cache::getTag('bar')->all());
    }

    public function testGetTagWorksWithoutEncryption()
    {
        app('config')->set('cache.stores.sqlite.encrypted', false);

        $this->freshDatabase();

        $this->putTagged('one', ['bar'], 'plain-text');

        $this->assertSame(['plain-text'], Cache::getTag('bar')->all());
    }

    public function testGetTagRoundTripsObjects()
    {
        $this->freshDatabase();

        $this->putTagged('object', ['bar'], new TaggedValue('secret'));

        $value = Cache::getTag('bar')->first();

        $this->assertInstanceOf(TaggedValue::class, $value);
        $this->assertSame('secret', $value->value());
    }

    public function testTagOperationsRespectThePrefix()
    {
        app('config')->set('cache.stores.sqlite.prefix', 'app:');

        $this->freshDatabase();

        // CacheConnection::config() also hands the store prefix to the connection
        // as a *table* prefix, so with any prefix set queries target "app:cache".
        // Clear it here so this test exercises key prefixing only.
        app('config')->set('database.connections.'.CacheConnection::NAME.'.prefix', '');
        app('db')->purge(CacheConnection::NAME);

        $this->putTagged('mine', ['bar'], 'mine');
        $this->putTagged('kept', ['foo'], 'kept');

        // A row written under a different prefix must be left alone.
        $this->connection()->table('cache')->insert([
            'key' => 'other:theirs:bar',
            'value' => 'x',
            'expiration' => time() + 60,
        ]);

        $this->assertSame(['mine'], Cache::getTag('bar')->all());

        Cache::forgetTag('bar');

        $this->assertSame(['app:kept:foo', 'other:theirs:bar'], $this->keys());
    }

    public function testForgetTagRunsASingleDelete()
    {
        $this->freshDatabase();

        $this->putTagged('one', ['bar']);
        Cache::put('plain', 'value', 60);

        $this->connection()->flushQueryLog();
        $this->connection()->enableQueryLog();

        Cache::forgetTag('bar');
        Cache::forgetTags(['bar', 'foo']);

        $queries = array_column($this->connection()->getQueryLog(), 'query');

        $this->assertCount(2, $queries);

        foreach ($queries as $query) {
            $this->assertStringStartsWith('delete from', $query);
        }
    }

    public function testGetTagSelectsOnlyMatchingValues()
    {
        $this->freshDatabase();

        $this->putTagged('one', ['bar']);

        $this->connection()->flushQueryLog();
        $this->connection()->enableQueryLog();

        Cache::getTag('bar');

        $queries = array_column($this->connection()->getQueryLog(), 'query');

        $this->assertCount(1, $queries);
        $this->assertStringStartsWith('select "value" from', $queries[0]);
        $this->assertStringContainsString('instr(', $queries[0]);
    }
}

class TaggedValue
{
    public function __construct(protected string $value)
    {
    }

    public function value(): string
    {
        return $this->value;
    }
}
