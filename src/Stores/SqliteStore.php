<?php

namespace Grafite\Cache\Stores;

use Closure;
use Throwable;
use Grafite\Cache\CacheConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Cache\TagSet;
use Illuminate\Support\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Cache\TaggedCache;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SqlServerConnection;

/**
 * SqliteStore delegates to DatabaseStore but with an sqlite connection instead
 */
class SqliteStore extends DatabaseStore
{
    public function __construct()
    {
        $connection = app('db')->connection(CacheConnection::NAME);

        parent::__construct($connection, config('cache.stores.sqlite.table', 'cache'), config('cache.stores.sqlite.prefix', ''));
    }

    /**
     * Begin executing a new tags operation.
     *
     * @param  array|mixed  $names
     * @return \Illuminate\Cache\TaggedCache
     */
    public function tags($names)
    {
        return new TaggedCache($this, new TagSet($this, is_array($names) ? $names : func_get_args()));
    }

    /**
     * Remove every item carrying the given tag (see the `key` macro).
     */
    public function forgetTag(string $tag): bool
    {
        $this->whereHasTag($this->table(), $tag)->delete();

        return true;
    }

    /**
     * Remove every item carrying all of the given tags.
     */
    public function forgetTags(array $tags): bool
    {
        $tags = array_unique(array_map('strval', $tags));

        if (empty($tags)) {
            return true;
        }

        $query = $this->table();

        foreach ($tags as $tag) {
            $this->whereHasTag($query, $tag);
        }

        $query->delete();

        return true;
    }

    /**
     * Remove every item whose key starts with the given prefix.
     *
     * Uses GLOB rather than LIKE: SQLite's LIKE is case-insensitive, so it
     * cannot use the BINARY primary-key index, while a GLOB pattern with a
     * literal prefix becomes an index range search. The match is
     * case-sensitive, like cache key lookups. Prefixes that begin with a
     * digit or "-" still match correctly but fall back to a table scan,
     * because the key column has NUMERIC affinity.
     *
     * An empty prefix deletes nothing; use flush() to clear the cache.
     */
    public function forgetPrefix(string $prefix): bool
    {
        if ($prefix === '') {
            return true;
        }

        $this->wherePrefix($this->table(), $prefix)->delete();

        return true;
    }

    /**
     * Remove every item whose key contains the given text anywhere.
     *
     * This scans the whole cache table, so keep it off latency-sensitive
     * paths. Prefer forgetPrefix() when the text is at the start of the key,
     * or the chunked `sql-cache:forget-like` command for maintenance.
     * "%" and "_" are matched literally. The match ignores ASCII case
     * and does not apply the store prefix.
     *
     * An empty query deletes nothing; use flush() to clear the cache.
     */
    public function forgetLike(string $query): bool
    {
        if ($query === '') {
            return true;
        }

        $this->whereContains($this->table(), $query)->delete();

        return true;
    }

    /**
     * Remove every item whose key contains the given text, in batches.
     *
     * Keys are walked once in primary-key order and each batch is deleted in
     * its own short statement, so other workers are never held behind a single
     * long write lock. Returns the number of rows removed. An empty query
     * deletes nothing.
     */
    public function forgetLikeInChunks(string $query, int $chunk = 500, ?callable $progress = null): int
    {
        if ($query === '') {
            return 0;
        }

        $chunk = max(1, min($chunk, $this->maxBindings - 1));
        $deleted = 0;
        $last = null;

        do {
            $select = $this->whereContains($this->table(), $query);

            if (! is_null($last)) {
                $select->where('key', '>', $last);
            }

            $keys = $select->orderBy('key')->limit($chunk)->pluck('key')->all();

            if ($keys === []) {
                break;
            }

            $last = end($keys);
            $count = $this->table()->whereIn('key', $keys)->delete();
            $deleted += $count;

            if ($progress) {
                $progress($count, $deleted);
            }
        } while (count($keys) === $chunk);

        return $deleted;
    }

    /**
     * Constrain the query to keys starting with the store prefix plus the given prefix.
     */
    protected function wherePrefix(Builder $query, string $prefix): Builder
    {
        return $query->whereRaw('"key" GLOB ?', [$this->globPrefix($this->prefix.$prefix)]);
    }

    /**
     * Constrain the query to keys containing the given text, matched literally.
     */
    protected function whereContains(Builder $query, string $text): Builder
    {
        return $query->whereRaw('"key" LIKE ? ESCAPE \'\\\'', ['%'.$this->escapeLike($text).'%']);
    }

    /**
     * Build a GLOB pattern matching keys that start with the given literal text.
     */
    protected function globPrefix(string $prefix): string
    {
        return strtr($prefix, ['[' => '[[]', '*' => '[*]', '?' => '[?]']).'*';
    }

    /**
     * Escape LIKE wildcards (and the escape character itself).
     */
    protected function escapeLike(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * Get the values of every unexpired item carrying the given tag.
     */
    public function getTag(string $tag): Collection
    {
        return $this->whereHasTag($this->table(), $tag)
            ->where('expiration', '>', $this->currentTime())
            ->select('value')
            ->cursor()
            ->map(fn ($item) => $this->unserialize(((object) $item)->value))
            ->values()
            ->collect();
    }

    /**
     * Constrain the query to keys whose tag segment contains the given tag.
     *
     * Tagged keys are stored as "{prefix}{key}:{tag}|{tag}". The match runs
     * inside SQLite so only matching rows ever reach PHP. `instr` compares
     * bytes exactly, so there are no wildcards to escape and no case folding.
     */
    protected function whereHasTag(Builder $query, string $tag): Builder
    {
        $start = mb_strlen($this->prefix) + 1;
        $body = 'substr("key", ?)';

        if ($this->prefix !== '') {
            $query->whereRaw('substr("key", 1, ?) = ?', [$start - 1, $this->prefix]);
        }

        return $query
            ->whereRaw("instr({$body}, ':') > 0", [$start])
            ->whereRaw(
                "instr('|' || substr({$body}, instr({$body}, ':') + 1) || '|', ?) > 0",
                [$start, $start, '|'.$tag.'|']
            );
    }

    /**
     * The most host parameters a single statement may bind. 999 is SQLite's
     * compiled default before 3.32.0, so this is safe on every build.
     */
    protected int $maxBindings = 999;

    /**
     * Store multiple items, upserting in chunks that stay below the bind limit.
     *
     * Rows are serialized one chunk at a time so only a single chunk is held in
     * memory, and multi-chunk writes run in one transaction so they stay atomic.
     */
    public function putMany(array $values, $seconds)
    {
        $chunkSize = $this->putManyChunkSize();

        $write = function () use ($values, $seconds, $chunkSize) {
            $expiration = $this->getTime() + $seconds;
            $affected = 0;
            $batch = [];

            foreach ($values as $key => $value) {
                $batch[] = [
                    'key' => $this->prefix.$key,
                    'value' => $this->serialize($value),
                    'expiration' => $expiration,
                ];

                if (count($batch) === $chunkSize) {
                    $affected += $this->table()->upsert($batch, 'key');
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $affected += $this->table()->upsert($batch, 'key');
            }

            return $affected > 0;
        };

        return count($values) > $chunkSize ? $this->runInTransaction($write) : $write();
    }

    /**
     * Retrieve multiple items, querying the keys in chunks below the bind limit.
     * Results keep the order of the requested keys.
     */
    public function many(array $keys)
    {
        if (count($keys) === 0) {
            return [];
        }

        $results = array_fill_keys($keys, null);

        $currentTime = $this->currentTime();

        $valuesByKey = [];

        foreach (array_chunk(array_keys($results), $this->manyChunkSize()) as $chunk) {
            $values = $this->table()
                ->whereIn('key', array_map(fn ($key) => $this->prefix.$key, $chunk))
                ->get()
                ->map(fn ($value) => is_array($value) ? (object) $value : $value);

            // Expired rows are removed and reported as misses. The chunk size leaves
            // room for this delete, which binds two keys per row plus the time.
            [$values, $expired] = $values->partition(fn ($cache) => $cache->expiration > $currentTime);

            if ($expired->isNotEmpty()) {
                $this->forgetManyIfExpired($expired->pluck('key')->all(), prefixed: true);
            }

            foreach ($values as $cache) {
                $valuesByKey[$cache->key] = $cache;
            }
        }

        return Arr::map($results, function ($value, $key) use ($valuesByKey) {
            if ($cache = $valuesByKey[$this->prefix.$key] ?? null) {
                return $this->unserialize($cache->value);
            }

            return $value;
        });
    }

    /**
     * Rows per upsert: each row binds key, value and expiration.
     */
    protected function putManyChunkSize(): int
    {
        return max(1, intdiv($this->maxBindings, 3));
    }

    /**
     * Keys per read: the expired-row cleanup binds two keys per row plus the time.
     */
    protected function manyChunkSize(): int
    {
        return max(1, intdiv($this->maxBindings - 1, 2));
    }

    public function add($key, $value, $seconds)
    {
        if (! is_null($this->get($key))) {
            return false;
        }

        $key = $this->prefix.$key;

        $value = $this->serialize($value);

        $expiration = $this->getTime() + $seconds;

        if (! $this->getConnection() instanceof SqlServerConnection) {
            return $this->table()->insertOrIgnore(compact('key', 'value', 'expiration')) > 0;
        }

        try {
            return $this->table()->insert(compact('key', 'value', 'expiration'));
        } catch (QueryException) {
            // ...
        }

        return false;
    }

    /**
     * Increment or decrement inside a transaction that uses the configured
     * transaction_mode (e.g. IMMEDIATE) on every Laravel and PHP version.
     *
     * @param  string  $key
     * @param  int|float  $value
     * @param  \Closure  $callback
     * @return int|false
     */
    protected function incrementOrDecrement($key, $value, Closure $callback)
    {
        return $this->runInTransaction(
            fn () => $this->performIncrementOrDecrement($key, $value, $callback)
        );
    }

    /**
     * Run the callback in a transaction that uses the configured transaction_mode.
     *
     * Laravel 12+ on PHP 8.4+ applies transaction_mode natively, so we defer
     * to the connection there. Otherwise we issue BEGIN/COMMIT ourselves via raw
     * statements, which bypasses PDO's transaction tracking (PDO on PHP < 8.4
     * does not recognise a manually issued BEGIN).
     */
    protected function runInTransaction(Closure $callback): mixed
    {
        $mode = config('database.connections.'.CacheConnection::NAME.'.transaction_mode');

        if (is_null($mode)
            || $mode === 'DEFERRED'
            || CacheConnection::transactionModeHandledNatively()
            || $this->connection->transactionLevel() > 0
        ) {
            return $this->connection->transaction($callback);
        }

        $this->connection->unprepared("BEGIN {$mode} TRANSACTION");

        try {
            $result = $callback();

            $this->connection->unprepared('COMMIT');
        } catch (Throwable $e) {
            try {
                $this->connection->unprepared('ROLLBACK');
            } catch (Throwable) {
                // SQLite may have already rolled back; surface the original error.
            }

            throw $e;
        }

        return $result;
    }

    /**
     * Mirrors the body of DatabaseStore::incrementOrDecrement (identical in Laravel 11-13).
     *
     * @param  string  $key
     * @param  int|float  $value
     * @param  \Closure  $callback
     * @return int|false
     */
    protected function performIncrementOrDecrement($key, $value, Closure $callback)
    {
        $prefixed = $this->prefix.$key;

        $cache = $this->table()->where('key', $prefixed)->first();

        if (is_null($cache)) {
            return false;
        }

        $cache = is_array($cache) ? (object) $cache : $cache;

        $current = $this->unserialize($cache->value);

        $new = $callback((int) $current, $value);

        if (! is_numeric($current)) {
            return false;
        }

        $this->table()->where('key', $prefixed)->update([
            'value' => $this->serialize($new),
        ]);

        return $new;
    }

    protected function serialize($value)
    {
        $result = serialize($value);

        if (($this->connection instanceof PostgresConnection ||
             $this->connection instanceof SQLiteConnection) &&
            str_contains($result, "\0")
        ) {
            $result = base64_encode($result);
        }

        if (config('cache.stores.sqlite.encrypted', false)) {
            $result = encrypt($result);
        }

        return $result;
    }

    protected function unserialize($value)
    {
        if (config('cache.stores.sqlite.encrypted', false)) {
            $value = decrypt($value);
        }

        if (($this->connection instanceof PostgresConnection ||
             $this->connection instanceof SQLiteConnection) &&
            ! Str::contains($value, [':', ';'])
        ) {
            $value = base64_decode($value);
        }

        return unserialize($value);
    }
}