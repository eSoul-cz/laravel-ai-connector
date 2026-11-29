<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A runtime setting of the connector, kept in the database so that a cache clear cannot switch the connector back on. The only
 * key today is `disabled` (a row means off).
 *
 * @property string $key
 * @property string|null $value
 * @property int|null $changed_by
 * @property Carbon $changed_at
 */
#[Fillable(['key', 'value', 'changed_by', 'changed_at'])]
class ConnectorSetting extends Model
{
    public const string DISABLED = 'disabled';

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'ai_connector_settings';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['changed_at' => 'datetime'];
    }
}
