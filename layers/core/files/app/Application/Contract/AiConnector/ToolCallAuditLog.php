<?php

declare(strict_types=1);

namespace App\Application\Contract\AiConnector;

use App\Application\Dto\AiConnector\ToolCallRecord;

/** The audit log of the AI connector: one record per tool call, written by ConnectorTool around the tool, never by a tool itself. */
interface ToolCallAuditLog
{
    public function record(ToolCallRecord $record): void;
}
