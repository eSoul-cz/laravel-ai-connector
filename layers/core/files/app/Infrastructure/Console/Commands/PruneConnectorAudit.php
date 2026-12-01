<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Commands;

use App\Infrastructure\Models\ConnectorToolCall;
use Illuminate\Console\Command;

/** Deletes the audit rows older than the retention (90 days by default; the log is in the records of processing, ADR-0004 Decision 11). Scheduled daily. */
final class PruneConnectorAudit extends Command
{
    protected $signature = 'ai-connector:prune-audit {--days= : Retention in days (default: ai-connector.audit.retention_days)}';

    protected $description = 'Delete the audit log of the AI connector older than its retention';

    public function handle(): int
    {
        $option = $this->option('days');

        // An option that is not a whole number of days (0, a negative number, a typo) is refused rather than guessed. Artisan::call()
        // may pass an int, so the value is validated, not pattern-matched.
        $given = filter_var($option, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($option !== null && $given === false) {
            $this->components->error('--days must be a whole number of days, at least 1.');

            return self::FAILURE;
        }

        $days = $given === false ? max(config()->integer('ai-connector.audit.retention_days'), 1) : $given;

        $deleted = ConnectorToolCall::query()->toBase()->where('called_at', '<', now()->subDays($days))->delete();

        $this->components->info("Deleted {$deleted} audit row(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
