<?php

namespace App\Console\Commands;

use App\Services\BookReading\Claude;
use App\Services\BookReading\IntakeReader;
use Illuminate\Console\Command;

/**
 * Reads books sent in by photos. The scheduler runs it every minute (cPanel has
 * cron but no queue worker); each run reads queued books for up to ~50 seconds.
 */
class ReadBookIntakes extends Command
{
    /**
     * @var string
     */
    protected $signature = 'kitobiy:read-intakes {--seconds=50 : Stop taking new books after this long}';

    /**
     * @var string
     */
    protected $description = 'Read queued photo books with Claude';

    public function handle(IntakeReader $reader, Claude $claude): int
    {
        $requeued = $reader->requeueStuck();

        if ($requeued > 0) {
            $this->warn("{$requeued} cut-off reading(s) queued again.");
        }

        if (! $claude->isConfigured()) {
            $this->line('ANTHROPIC_API_KEY is not set; nothing read.');

            return self::SUCCESS;
        }

        $deadline = microtime(true) + (int) $this->option('seconds');
        $read = 0;

        while (microtime(true) < $deadline && ($intake = $reader->claimNext()) !== null) {
            @set_time_limit(300);
            $reader->read($intake);
            $read++;

            $this->line("Read book {$intake->public_id}: {$intake->fresh()->status->value}");
        }

        if ($read === 0) {
            $this->line('No books waiting.');
        }

        return self::SUCCESS;
    }
}
