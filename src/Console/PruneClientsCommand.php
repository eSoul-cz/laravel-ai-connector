<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Console;

use ESoul\LaravelAiConnector\Registration\ClientStore;
use Illuminate\Console\Command;

/**
 * Removes dynamically registered clients with their tokens (ADR-0004, Decision 7): those that got no token for `--days`, and
 * sooner, after `--unused-hours`, those that never got one.
 */
final class PruneClientsCommand extends Command
{
    protected $signature = 'ai-connector:prune-clients
        {--days= : Days without a token (default: ai-connector.registration.prune_after_days)}
        {--unused-hours= : Hours after the registration of a client that never got a token (default: ai-connector.registration.prune_unused_after_hours)}';

    protected $description = 'Remove dynamically registered AI connector clients that have not been used for a while';

    public function handle(ClientStore $clients): int {
        $option = $this->option('days');
        $days = is_numeric($option) ? (int) $option : config()->integer('ai-connector.registration.prune_after_days', 30);

        $hoursOption = $this->option('unused-hours');
        $hours = is_numeric($hoursOption) ? (int) $hoursOption : config()->integer('ai-connector.registration.prune_unused_after_hours', 24);

        $removed = $clients->pruneDynamic(now()->subDays(max($days, 1)), now()->subHours(max($hours, 1)));

        $this->components->info("Removed {$removed} unused client(s).");

        return self::SUCCESS;
    }
}
