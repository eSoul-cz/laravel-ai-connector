<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\AiConnector\ToolCallStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One row of the audit log of the AI connector, written through App\Application\Contract\AiConnector\ToolCallAuditLog only and never
 * changed afterwards. It holds no arguments: the size and the hash of them, and the ids of the records the call touched.
 *
 * @property int $id
 * @property string|null $user_provider
 * @property int|null $user_id
 * @property string|null $client_id
 * @property string|null $client_name
 * @property string|null $token_id
 * @property string $tool
 * @property ConnectorEffect $effect
 * @property ToolCallStatus $status
 * @property string|null $detail
 * @property array<string, list<int|string>>|null $affected
 * @property int $argument_bytes
 * @property string $argument_hash
 * @property string|null $ip
 * @property int $duration_ms
 * @property Carbon $called_at
 */
#[Fillable(['user_provider', 'user_id', 'client_id', 'client_name', 'token_id', 'tool', 'effect', 'status', 'detail', 'affected', 'argument_bytes', 'argument_hash', 'ip', 'duration_ms', 'called_at'])]
class ConnectorToolCall extends Model
{
    public $timestamps = false;

    protected $table = 'ai_connector_tool_calls';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'effect' => ConnectorEffect::class,
            'status' => ToolCallStatus::class,
            'affected' => 'array',
            'called_at' => 'datetime',
        ];
    }
}
