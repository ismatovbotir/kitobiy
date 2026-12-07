<?php

namespace App\Console\Commands;

use App\Services\BookReading\TestSetQueue;
use Illuminate\Console\Command;

/**
 * Runs a test-set reading requested on the admin page "Test". The scheduler
 * starts it every minute; without a request it does nothing.
 */
class RunTestSet extends Command
{
    /**
     * @var string
     */
    protected $signature = 'kitobiy:run-test-set';

    /**
     * @var string
     */
    protected $description = 'Run the test-set reading requested on the admin page';

    public function handle(TestSetQueue $queue): int
    {
        $file = $queue->runWaiting();

        $this->line($file === null ? 'No reading requested.' : "Report saved: {$file}");

        return self::SUCCESS;
    }
}
