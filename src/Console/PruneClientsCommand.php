<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Console;

use ESoul\LaravelAiConnector\Registration\ClientStore;
use Illuminate\Console\Command;

/** Removes dynamically registered clients that never got a token, or none for a while, with their tokens (ADR-0004, Decision 7). */
final class PruneClientsCommand extends Command
{
    protected $signature = 'ai-connector:prune-clients {--days= : Days without a token (default: ai-connector.registration.prune_after_days)}';

    protected $description = 'Remove dynamically registered AI connector clients that have not been used for a while';

    public function handle(ClientStore $clients): int {
        $option = $this->option('days');
        $days = is_numeric($option) ? (int) $option : config()->integer('ai-connector.registration.prune_after_days', 30);

        $removed = $clients->pruneDynamic(now()->subDays(max($days, 1)));

        $this->components->info("Removed {$removed} unused client(s).");

        return self::SUCCESS;
    }
}
