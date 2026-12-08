<?php

namespace Grafite\Cache\Commands;

use Illuminate\Console\Command;
use Grafite\Cache\CacheConnection;
use Grafite\Cache\Stores\SqliteStore;

class ForgetLikeCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sql-cache:forget-like
        {query : Text to match anywhere in the cache key (matched literally)}
        {--chunk=500 : Number of keys removed per batch}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remove cache entries whose key contains the given text, in batches.';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $query = (string) $this->argument('query');

        if ($query === '') {
            $this->error('A non-empty query is required. Use cache:clear to remove everything.');

            return 1;
        }

        $chunk = (int) $this->option('chunk');

        if ($chunk < 1) {
            $this->error('The --chunk option must be a positive integer.');

            return 1;
        }

        CacheConnection::register();

        $deleted = (new SqliteStore)->forgetLikeInChunks($query, $chunk);

        $this->info("Removed {$deleted} cache entries matching \"{$query}\".");

        return 0;
    }
}
