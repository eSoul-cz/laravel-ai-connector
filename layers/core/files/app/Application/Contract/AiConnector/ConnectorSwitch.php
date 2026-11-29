<?php

declare(strict_types=1);

namespace App\Application\Contract\AiConnector;

/**
 * The switch of the whole connector. It has two layers: the deploy-time default (`AI_CONNECTOR_ENABLED`, off) and a runtime
 * switch stored in the database, which an admin (the connections page) or an operator (`ai-connector:disable`) flips without a
 * deploy. The connector is on only when both allow it; the answer is read on every request.
 */
interface ConnectorSwitch
{
    public function isOn(): bool;

    /** Turns the runtime switch off (every route of the connector answers 404 and every tool call is refused) or back on. */
    public function set(bool $on, ?int $byUserId): void;
}
