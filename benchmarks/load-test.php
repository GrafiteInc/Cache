<?php

/**
 * Load test: simulated web users + queue workers sharing one cache.sqlite.
 *
 * Every step forks fresh processes that each boot their own Laravel app (and
 * their own SQLite connection), so the numbers reflect real multi-process
 * contention on a single cache file.
 *
 *   composer benchmark
 *   composer benchmark -- --users=50 --workers=1,2,4,8 --duration=30 --encrypted
 *
 * Options:
 *   --users=50                       Simulated web users (one request per ~1s each).
 *   --workers=1,2,4,8,16,32,64,128   Queue worker counts to step through.
 *   --duration=20                    Seconds to run each step.
 *   --encrypted                      Turn on the store's `encrypted` option.
 */

use Grafite\Cache\CacheConnection;
use Grafite\Cache\CacheProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../vendor/autoload.php';

if (! function_exists('pcntl_fork')) {
    fwrite(STDERR, "The pcntl extension is required to run the load test.\n");
    exit(1);
}

$options = getopt('', ['users::', 'workers::', 'duration::', 'encrypted']);

$users = (int) ($options['users'] ?? 50);
$duration = (float) ($options['duration'] ?? 20);
$encrypted = array_key_exists('encrypted', $options);
$workerSteps = array_map('intval', explode(',', $options['workers'] ?? '1,2,4,8,16,32,64,128'));

$tmp = sys_get_temp_dir().'/grafite-cache-bench-'.getmypid();
$database = $tmp.'/cache.sqlite';

@mkdir($tmp, 0777, true);

const SEED_ITEMS = 1000;
const SEED_COUNTERS = 20;
const VALUE_BYTES = 1024;
const BUCKETS_PER_E = 50; // Histogram resolution: buckets are ~2% wide.

/**
 * Boot a Laravel app wired to the benchmark cache file.
 */
function bootApp(string $database, bool $encrypted)
{
    $app = Application::create(
        options: ['extra' => ['providers' => [CacheProvider::class], 'dont-discover' => ['*']]],
    );

    $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    $app['config']->set('cache.default', 'sqlite');
    $app['config']->set('cache.stores.sqlite', [
        'driver' => 'sqlite',
        'table' => 'cache',
        'database' => $database,
        'prefix' => '',
        'encrypted' => $encrypted,
    ]);

    // Rebuild the sqlite_cache connection from the config above.
    CacheConnection::register();

    return $app;
}

/**
 * Run a callback in a child process and return its pid.
 */
function spawn(callable $callback): int
{
    $pid = pcntl_fork();

    if ($pid === -1) {
        fwrite(STDERR, "Could not fork.\n");
        exit(1);
    }

    if ($pid === 0) {
        $code = 0;

        try {
            $callback();
        } catch (Throwable $e) {
            fwrite(STDERR, 'Child '.getmypid().' failed: '.$e->getMessage()."\n");
            $code = 1;
        }

        exit($code);
    }

    return $pid;
}

function waitFor(array $pids): void
{
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
}

function cleanUp(string $tmp): void
{
    foreach (glob("{$tmp}/*") as $file) {
        unlink($file);
    }

    @rmdir($tmp);
}

function payload(): string
{
    return bin2hex(random_bytes(VALUE_BYTES / 2));
}

/**
 * Recreate the cache database and seed it. Runs in a child so the parent never
 * holds an SQLite connection across fork().
 */
function prepareDatabase(string $database, bool $encrypted): void
{
    foreach (['', '-wal', '-shm'] as $suffix) {
        @unlink($database.$suffix);
    }

    waitFor([spawn(function () use ($database, $encrypted) {
        bootApp($database, $encrypted);

        Artisan::call('sql-cache:make:database');

        $items = [];

        for ($i = 0; $i < SEED_ITEMS; $i++) {
            $items["item-{$i}"] = payload();
        }

        Cache::putMany($items, 3600);

        for ($i = 0; $i < SEED_COUNTERS; $i++) {
            Cache::put("counter-{$i}", 0, 3600);
        }
    })]);
}

function bucket(int $microseconds): int
{
    return (int) round(log(max($microseconds, 1)) * BUCKETS_PER_E);
}

/**
 * Time one cache call, recording latency (µs) and any error.
 */
function measure(array &$stats, callable $operation): void
{
    $start = hrtime(true);
    $failed = false;

    try {
        $operation();
    } catch (Throwable $e) {
        $failed = true;
        $message = $e->getPrevious()?->getMessage() ?? $e->getMessage();
        $message = substr(trim(explode(' (Connection', $message)[0]), 0, 120);
        $stats['errors'][$message] = ($stats['errors'][$message] ?? 0) + 1;
    }

    $elapsed = intdiv(hrtime(true) - $start, 1000);

    $stats['ops'] += $failed ? 0 : 1;
    $stats['max'] = max($stats['max'], $elapsed);
    $index = bucket($elapsed);
    $stats['hist'][$index] = ($stats['hist'][$index] ?? 0) + 1;
}

/**
 * Boot, signal ready, wait for the shared start time, then run the loop.
 */
function participant(string $tmp, string $database, bool $encrypted, string $name, callable $loop): void
{
    mt_srand(crc32($name.getmypid()));

    bootApp($database, $encrypted);

    Cache::get('item-0'); // open the connection before the clock starts

    touch("{$tmp}/ready-{$name}");

    while (! file_exists("{$tmp}/go")) {
        usleep(5000);
    }

    $start = (float) file_get_contents("{$tmp}/go");

    while (microtime(true) < $start) {
        usleep(1000);
    }

    $stats = $loop($start);

    file_put_contents("{$tmp}/result-{$name}.json", json_encode($stats));
}

function webUser(int $user, float $duration): callable
{
    return function (float $start) use ($user, $duration) {
        $request = ['ops' => 0, 'max' => 0, 'hist' => [], 'errors' => []];
        $ops = ['ops' => 0, 'max' => 0, 'hist' => [], 'errors' => []];
        $next = $start + mt_rand(0, 1000) / 1000;
        $end = $start + $duration;

        while (true) {
            while (($now = microtime(true)) < $next) {
                usleep((int) min(($next - $now) * 1_000_000, 50_000));
            }

            if ($next >= $end) {
                break;
            }

            measure($request, function () use (&$ops, $user) {
                for ($i = 0; $i < 5; $i++) {
                    measure($ops, fn () => Cache::get('item-'.mt_rand(0, SEED_ITEMS - 1)));
                }

                measure($ops, fn () => Cache::put("session-{$user}", payload(), 3600));
            });

            $next += mt_rand(800, 1200) / 1000;
        }

        return ['role' => 'web', 'request' => $request, 'ops' => $ops];
    };
}

function queueWorker(int $worker, float $duration): callable
{
    return function (float $start) use ($worker, $duration) {
        $ops = ['ops' => 0, 'max' => 0, 'hist' => [], 'errors' => []];
        $end = $start + $duration;
        $n = 0;

        while (microtime(true) < $end) {
            $roll = mt_rand(1, 100);

            if ($roll <= 70) {
                measure($ops, fn () => Cache::get('item-'.mt_rand(0, SEED_ITEMS - 1)));
            } elseif ($roll <= 90) {
                measure($ops, fn () => Cache::put("job-{$worker}-".($n++ % 100), payload(), 3600));
            } else {
                measure($ops, fn () => Cache::increment('counter-'.mt_rand(0, SEED_COUNTERS - 1)));
            }
        }

        return ['role' => 'worker', 'ops' => $ops];
    };
}

function merge(array $a, array $b): array
{
    $a['ops'] += $b['ops'];
    $a['max'] = max($a['max'], $b['max']);

    foreach ($b['hist'] as $index => $count) {
        $a['hist'][$index] = ($a['hist'][$index] ?? 0) + $count;
    }

    foreach ($b['errors'] as $message => $count) {
        $a['errors'][$message] = ($a['errors'][$message] ?? 0) + $count;
    }

    return $a;
}

/**
 * Percentile in milliseconds, from the histogram.
 */
function percentile(array $stats, float $p): float
{
    $hist = $stats['hist'];
    ksort($hist);

    $total = array_sum($hist);

    if ($total === 0) {
        return 0.0;
    }

    $target = $total * $p;
    $seen = 0;

    foreach ($hist as $index => $count) {
        $seen += $count;

        if ($seen >= $target) {
            return exp($index / BUCKETS_PER_E) / 1000;
        }
    }

    return $stats['max'] / 1000;
}

function ms(float $value): string
{
    return $value < 10 ? number_format($value, 2) : number_format($value, 0);
}

function runStep(string $tmp, string $database, bool $encrypted, int $users, int $workers, float $duration): array
{
    prepareDatabase($database, $encrypted);

    foreach ([...glob("{$tmp}/ready-*"), ...glob("{$tmp}/result-*")] as $file) {
        unlink($file);
    }

    @unlink("{$tmp}/go");

    $pids = [];

    for ($u = 0; $u < $users; $u++) {
        $pids[] = spawn(fn () => participant($tmp, $database, $encrypted, "web-{$u}", webUser($u, $duration)));
    }

    for ($w = 0; $w < $workers; $w++) {
        $pids[] = spawn(fn () => participant($tmp, $database, $encrypted, "worker-{$w}", queueWorker($w, $duration)));
    }

    $expected = $users + $workers;
    $deadline = microtime(true) + 120;

    while (count(glob("{$tmp}/ready-*")) < $expected) {
        if (microtime(true) > $deadline) {
            fwrite(STDERR, "Timed out waiting for processes to boot.\n");

            foreach ($pids as $pid) {
                posix_kill($pid, SIGKILL);
            }

            waitFor($pids);
            cleanUp($tmp);
            exit(1);
        }

        usleep(20_000);
    }

    file_put_contents("{$tmp}/go", (string) (microtime(true) + 0.5));

    waitFor($pids);

    $empty = ['ops' => 0, 'max' => 0, 'hist' => [], 'errors' => []];
    $request = $webOps = $workerOps = $empty;
    $results = 0;

    foreach (glob("{$tmp}/result-*.json") as $file) {
        $result = json_decode(file_get_contents($file), true);
        $results++;

        if ($result['role'] === 'web') {
            $request = merge($request, $result['request']);
            $webOps = merge($webOps, $result['ops']);
        } else {
            $workerOps = merge($workerOps, $result['ops']);
        }
    }

    $errors = [];

    foreach ([$webOps['errors'], $workerOps['errors']] as $set) {
        foreach ($set as $message => $count) {
            $errors[$message] = ($errors[$message] ?? 0) + $count;
        }
    }

    return [
        'workers' => $workers,
        'missing' => $expected - $results,
        'ops_per_sec' => ($webOps['ops'] + $workerOps['ops']) / $duration,
        'web_p50' => percentile($request, 0.50),
        'web_p95' => percentile($request, 0.95),
        'web_p99' => percentile($request, 0.99),
        'worker_p99' => percentile($workerOps, 0.99),
        'max' => max($webOps['max'], $workerOps['max']) / 1000,
        'errors' => $errors,
    ];
}

$cpu = trim((string) (PHP_OS_FAMILY === 'Darwin'
    ? shell_exec('sysctl -n machdep.cpu.brand_string 2>/dev/null')
    : shell_exec("grep -m1 'model name' /proc/cpuinfo 2>/dev/null | cut -d: -f2")));
$cores = trim((string) (PHP_OS_FAMILY === 'Darwin'
    ? shell_exec('sysctl -n hw.ncpu 2>/dev/null')
    : shell_exec('nproc 2>/dev/null')));

echo "Grafite Cache load test\n";
echo sprintf("PHP %s, SQLite %s, %s (%s cores), %s\n", PHP_VERSION, SQLite3::version()['versionString'], $cpu ?: php_uname('m'), $cores ?: '?', PHP_OS_FAMILY);
echo sprintf(
    "%d web users (5 gets + 1 put per request, ~1 req/s each), workers loop 70%% get / 20%% put / 10%% increment, %ss per step%s\n\n",
    $users,
    $duration,
    $encrypted ? ', encrypted' : ''
);

$header = ['Workers', 'Ops/s', 'Web p50', 'Web p95', 'Web p99', 'Worker p99', 'Max', 'Errors'];
echo '| '.implode(' | ', $header)." |\n";
echo '|'.str_repeat('---|', count($header))."\n";

foreach ($workerSteps as $workers) {
    $row = runStep($tmp, $database, $encrypted, $users, $workers, $duration);

    echo sprintf(
        "| %d | %s | %s ms | %s ms | %s ms | %s ms | %s ms | %d |\n",
        $row['workers'],
        number_format($row['ops_per_sec']),
        ms($row['web_p50']),
        ms($row['web_p95']),
        ms($row['web_p99']),
        ms($row['worker_p99']),
        ms($row['max']),
        array_sum($row['errors']),
    );

    foreach ($row['errors'] as $message => $count) {
        echo "    {$count} x {$message}\n";
    }

    if ($row['missing'] > 0) {
        echo "    {$row['missing']} process(es) did not report results\n";
    }
}

cleanUp($tmp);
