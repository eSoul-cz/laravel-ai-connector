<?php

declare(strict_types=1);

namespace App\Infrastructure\AiConnector;

use App\Application\Contract\AiConnector\ToolCallAuditLog;
use App\Application\Dto\AiConnector\ToolCallRecord;
use App\Infrastructure\Models\ConnectorToolCall;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Client;
use Throwable;

/**
 * Writes the audit row, and one structured line to the log (channel `ai-connector.audit.log_channel`, default the application's own) that
 * Loki can count: calls, denials, errors. Neither holds arguments. The name of the assistant is copied into the row, because the log
 * outlives the client.
 */
final class EloquentToolCallAuditLog implements ToolCallAuditLog
{
    private const int MAX_AFFECTED_IDS = 50;

    public function record(ToolCallRecord $record): void
    {
        $clientName = $this->clientName($record->clientId);
        $affected = array_map(static fn (array $ids): array => array_slice($ids, 0, self::MAX_AFFECTED_IDS), $record->affected);

        ConnectorToolCall::query()->create([
            'user_provider' => $record->userProvider,
            'user_id' => $record->userId,
            'client_id' => $record->clientId,
            'client_name' => $clientName,
            'token_id' => $record->tokenId,
            'tool' => $record->tool,
            'effect' => $record->effect,
            'status' => $record->status,
            'detail' => $record->detail,
            'affected' => $affected === [] ? null : $affected,
            'argument_bytes' => $record->argumentBytes,
            'argument_hash' => $record->argumentHash,
            'ip' => $record->ip,
            'duration_ms' => $record->durationMs,
            'called_at' => $record->calledAt,
        ]);

        $channel = config('ai-connector.audit.log_channel');

        Log::channel(is_string($channel) && $channel !== '' ? $channel : null)->info('ai-connector.tool_call', [
            'tool' => $record->tool,
            'effect' => $record->effect->value,
            'status' => $record->status->value,
            'detail' => $record->detail,
            'user_provider' => $record->userProvider,
            'user_id' => $record->userId,
            'client_id' => $record->clientId,
            'duration_ms' => $record->durationMs,
        ]);
    }

    /** The name is a copy for the reader of the log: a client that cannot be read must not cost the call its audit row. */
    private function clientName(?string $clientId): ?string
    {
        if ($clientId === null) {
            return null;
        }

        try {
            $name = Client::query()->whereKey($clientId)->value('name');
        } catch (Throwable) {
            return null;
        }

        return is_string($name) ? $name : null;
    }
}
