<?php

namespace Grafite\Cache;

use Exception;
use Illuminate\Support\Arr;
use Grafite\Cache\Stores\SqliteStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;
use Grafite\Cache\Commands\ForgetLikeCommand;
use Grafite\Cache\Commands\CreateCacheDatabase;
use Grafite\Cache\Commands\PurgeCacheLocksTable;
use Grafite\Cache\Commands\CreateCacheLocksTable;

class CacheProvider extends ServiceProvider
{
    /**
     * Boot method.
     *
     * @return void
     */
    public function boot()
    {
        Cache::extend('sqlite', function ($app) {
            return Cache::repository(new SqliteStore);
        });

        CacheConnection::register();

        Cache::macro('forgetPrefix', fn ($prefix) => (new SqliteStore)->forgetPrefix((string) $prefix));

        // Scans the whole table: prefer forgetPrefix, or `sql-cache:forget-like` for maintenance.
        Cache::macro('forgetLike', fn ($query) => (new SqliteStore)->forgetLike((string) $query));

        Cache::macro('forgetTag', fn ($tag) => (new SqliteStore)->forgetTag($tag));

        Cache::macro('forgetTags', fn ($tags) => (new SqliteStore)->forgetTags(Arr::wrap($tags)));

        Cache::macro('getTag', fn ($tag) => (new SqliteStore)->getTag($tag));

        Cache::macro('key', function ($key, $tags = []) {
            if (str_contains($key, ':')) {
                throw new Exception("Cache Key cannot contain ':'", 1);
            }

            if (empty($tags)) {
                return $key;
            }

            $compiledKey = $key . ':' . collect($tags)->implode('|');

            if (strlen($compiledKey) > 255) {
                throw new Exception("Cache Key is too long.", 1);
            }

            return $compiledKey;
        });
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
        $this->commands([
            CreateCacheDatabase::class,
            CreateCacheLocksTable::class,
            PurgeCacheLocksTable::class,
            ForgetLikeCommand::class,
        ]);
    }
}
