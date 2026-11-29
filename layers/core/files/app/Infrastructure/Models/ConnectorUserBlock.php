<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A user the connector is disabled for (`ai-connector:block-user`, the connections page). No row, no block.
 *
 * @property int $user_id
 * @property Carbon $blocked_at
 * @property int|null $blocked_by
 */
#[Fillable(['user_id', 'blocked_at', 'blocked_by'])]
class ConnectorUserBlock extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'ai_connector_user_blocks';

    protected $primaryKey = 'user_id';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['blocked_at' => 'datetime'];
    }
}
