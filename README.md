![Grafite Cache](GrafiteCache-banner.png)

**Cache** - SQLite based cache driver with some fancy extras like tagging and encryption etc.

[![Build Status](https://github.com/GrafiteInc/Charts/actions/workflows/php-package-tests.yml/badge.svg?branch=main)](https://github.com/GrafiteInc/Charts/actions/workflows/php-package-tests.yml)
[![Maintainability](https://qlty.sh/badges/3e066ff4-428d-48a9-bf2d-55fcd9f4e35e/maintainability.svg)](https://qlty.sh/gh/GrafiteInc/projects/Cache)
[![Packagist](https://img.shields.io/packagist/dt/grafite/cache.svg)](https://packagist.org/packages/grafite/cache)
[![license](https://img.shields.io/github/license/mashape/apistatus.svg)](https://packagist.org/packages/grafite/cache)

The Cache package an SQLite based cache driver with some fancy extras like tagging and encryption.

##### Author(s):
* [Matt Lantz](https://github.com/mlantz) ([@mattylantz](http://twitter.com/mattylantz), mattlantz at gmail dot com)

## Requirements

1. PHP 8.2+

## Compatibility and Support

| Laravel Version | Package Tag | Supported |
|-----------------|-------------|-----------|
| ^11.x | 1.x | yes |
| ^12.x | 1.x | yes |
| ^13.x | 1.x | yes |

### Installation

Start a new Laravel project:
```php
composer create-project laravel/laravel your-project-name
```

Then run the following to add Support
```php
composer require "grafite/cache"
```

Append to the `cache.php` config file in the stores array:
```php
'sqlite' => [
    'driver' => 'sqlite',
    'table' => 'cache',
    'database' => env('CACHE_DATABASE', database_path('cache.sqlite')),
    'prefix' => '',
    'encrypted' => false,

    // Concurrency settings (these are the defaults, omit them to keep them)
    'busy_timeout' => 10000,
    'journal_mode' => 'wal',
    'synchronous' => 'normal',
    'transaction_mode' => 'IMMEDIATE',
],
```

### Multiple workers

The cache connection ships with settings that let several processes (queue workers, Horizon, web requests) share one SQLite file without `database is locked` errors:

| Key | Default | What it does |
|-----|---------|--------------|
| `busy_timeout` | `10000` | Milliseconds a connection waits for a lock before failing. |
| `journal_mode` | `wal` | Write-ahead logging: readers don't block the writer and the writer doesn't block readers. |
| `synchronous` | `normal` | Safe with WAL and much faster than `full`. |
| `transaction_mode` | `IMMEDIATE` | Takes the write lock at the start of `increment`/`decrement` (used by rate limiters), so contending workers wait their turn instead of failing. Accepts `DEFERRED`, `IMMEDIATE` or `EXCLUSIVE`. |

Set any of these to `null` to leave SQLite's own default in place. `transaction_mode` is applied on every supported Laravel and PHP version. Laravel 12+ on PHP 8.4+ handles it natively, and the package handles it everywhere else.

WAL notes:
- SQLite creates `cache.sqlite-wal` and `cache.sqlite-shm` next to the database. The directory must be writable by every user that runs a worker. If you delete the cache database by hand, delete those two files too.
- WAL does not work on network filesystems (NFS, SMB). Keep the cache file on local disk.

If your **queue** also uses SQLite (`QUEUE_CONNECTION=database` with an SQLite connection), that connection belongs to your app, not this package. Add the same keys to `database.connections.sqlite` in `config/database.php`. Laravel only honours `transaction_mode` there on Laravel 12+ with PHP 8.4+.

### Capacity: how many workers?

SQLite lets many processes read at once but only one write at a time. Other writers queue for the lock. A write only fails with `database is locked` after it has waited longer than `busy_timeout` (10 seconds by default). So adding workers makes requests **slower** long before it causes **errors**.

The table below comes from [`benchmarks/load-test.php`](benchmarks/load-test.php):
- **Web traffic:** 50 web users, each making a request about once a second. Each request does 5 cache reads and 1 cache write.
- **Queue workers:** the workers in the first column run non-stop: 70% `get`, 20% `put`, 10% `increment`.
- **Setup:** default settings, Laravel 13, PHP 8.4, SQLite 3.53, Apple M1 Max (10 cores), local NVMe disk, 20 seconds per row.
- **Request columns:** time spent on cache calls within one web request.

| Queue workers | Cache ops/sec | Request p95 | Request p99 | Slowest single op | Errors |
|---|---|---|---|---|---|
| 1 | 6,616 | 2.3 ms | 4.6 ms | 36 ms | 0 |
| 2 | 9,275 | 4.4 ms | 10 ms | 57 ms | 0 |
| 4 | 11,796 | 4.5 ms | 22 ms | 134 ms | 0 |
| 8 | 13,264 | 10 ms | 36 ms | 637 ms | 0 |
| 16 | 14,207 | 11 ms | 61 ms | 1.0 s | 0 |
| 32 | 15,685 | 36 ms | 136 ms | 2.0 s | 0 |
| 64 | 14,125 | 89 ms | 434 ms | 3.6 s | 0 |
| 128 | 16,693 | 133 ms | 634 ms | 3.8 s | 0 |
| 256 | 16,938 | 233 ms | 1.0 s | 4.5 s | 0 |

What this means for a 50-user app:
- **Up to about 8 workers** feels instant: cache time stays under ~40 ms per request even at p99.
- **16–32 workers** still works, but the slowest requests pick up 60–140 ms of cache time.
- **Past ~32 workers, throughput barely increases** because the single writer is saturated. Extra workers only add queueing delay.
- **No errors appeared at any level, even 256 workers.** The slowest write waited 4.5 s, under the 10 s `busy_timeout`. On this hardware, you will feel slow requests long before you see exceptions.

Your numbers will be lower if:
- **Disk or CPU is slower.** Cloud block storage, small VPSs and shared hosts are slower than a laptop NVMe drive, and fewer cores means less parallel work.
- **`encrypted` is on.** It lowered throughput by about 11–17% in the same test.
- **Values are large, or workers write more than in this test.** Every write holds the single write lock.
- **You run `forgetLike`, `forgetTag` or `flush` on a large table.** They hold the write lock for the whole scan. See [Invalidation](#invalidation).

If you need dozens of write-heavy workers, or more than one server, use Redis.

To measure your own server, run (requires the `pcntl` extension):

```bash
composer benchmark -- --users=50 --workers=1,4,8,16,32 --duration=30
```

Add `--encrypted` to test with encryption on.

### Invalidation

| Call | Matches | Cost |
|------|---------|------|
| `Cache::forgetPrefix('user-42:')` | Keys that **start with** the text (case-sensitive) | Indexed range lookup. Safe on request paths. |
| `Cache::forgetTag('bar')` / `Cache::forgetTags([...])` | Keys built with `Cache::key()` that carry the tag(s) | Scans the table. |
| `Cache::forgetLike('user')` | Keys that **contain** the text anywhere | Scans the whole table. Avoid on latency-sensitive paths. |
| `php artisan sql-cache:forget-like user --chunk=500` | Same as `forgetLike` | Scans once, deleting in small batches so other workers aren't blocked. Use for maintenance. |

Design your keys so the part you invalidate by comes first (`user-42:profile`, `user-42:settings`), then use `forgetPrefix`. Notes:
- `forgetPrefix` applies the store `prefix`; `forgetLike` does not.
- Wildcards are matched literally: `%`, `_`, `*`, `?` and `[` have no special meaning.
- `forgetPrefix('')` and `forgetLike('')` delete nothing; use `Cache::flush()` to clear everything.
- A prefix that starts with a digit or `-` still matches correctly but cannot use the index, so it scans.

## Documentation

[https://documentation.grafite.ca/docs/utilities-cache](https://documentation.grafite.ca/docs/utilities-cache)

## License
Support is open-sourced software licensed under the [MIT license](http://opensource.org/licenses/MIT)

### Bug Reporting and Feature Requests
Please add as many details as possible regarding submission of issues and feature requests

### Disclaimer
THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
