<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A principal the connector is disabled for (`ai-connector:block-user`, the connections page): named by its auth provider and id
 * (the key is both, there is no foreign key, a principal may be in any table). No row, no block. A row has no key of its own for
 * Eloquent: read and write it through the query (`where` both columns), never through an instance.
 *
 * @property string $user_provider
 * @property int $user_id
 * @property Carbon $blocked_at
 * @property int|null $blocked_by
 */
#[Fillable(['user_provider', 'user_id', 'blocked_at', 'blocked_by'])]
class ConnectorUserBlock extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'ai_connector_user_blocks';

    protected $primaryKey = null;

    public static function blocks(string $provider, int $id): bool
    {
        return self::query()->where('user_provider', $provider)->where('user_id', $id)->exists();
    }

    /**
     * @param  list<int>  $ids
     * @return list<int> those of the ids of this provider that are blocked
     */
    public static function blockedAmong(string $provider, array $ids): array
    {
        return array_values(array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            self::query()->where('user_provider', $provider)->whereIn('user_id', $ids)->pluck('user_id')->all(),
        ));
    }

    /** @return list<int> every blocked id of this provider */
    public static function blockedOf(string $provider): array
    {
        return array_values(array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            self::query()->where('user_provider', $provider)->pluck('user_id')->all(),
        ));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['blocked_at' => 'datetime'];
    }
}
