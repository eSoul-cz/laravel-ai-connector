<?php

declare(strict_types=1);

namespace App\Infrastructure\AiConnector;

use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Infrastructure\Models\ConnectorSetting;
use Illuminate\Database\QueryException;

/**
 * The deploy-time default (`ai-connector.enabled`) and the runtime switch in the database. Read on every request: a switch flipped by
 * an admin or by `ai-connector:disable` holds at once on every server. When the table cannot be read (not migrated yet) the connector is off.
 */
final class DatabaseConnectorSwitch implements ConnectorSwitch
{
    public function isOn(): bool
    {
        if ( ! config()->boolean('ai-connector.enabled')) {
            return false;
        }

        try {
            return ! ConnectorSetting::query()->whereKey(ConnectorSetting::DISABLED)->exists();
        } catch (QueryException) {
            return false;
        }
    }

    public function set(bool $on, ?int $byUserId): void
    {
        if ($on) {
            ConnectorSetting::query()->whereKey(ConnectorSetting::DISABLED)->delete();

            return;
        }

        ConnectorSetting::query()->updateOrCreate(
            ['key' => ConnectorSetting::DISABLED],
            ['value' => '1', 'changed_by' => $byUserId, 'changed_at' => now()],
        );
    }
}
