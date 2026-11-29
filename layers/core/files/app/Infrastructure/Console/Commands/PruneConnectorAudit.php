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
        $days = max(is_numeric($option) ? (int) $option : config()->integer('ai-connector.audit.retention_days'), 1);

        $deleted = ConnectorToolCall::query()->toBase()->where('called_at', '<', now()->subDays($days))->delete();

        $this->components->info("Deleted {$deleted} audit row(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
