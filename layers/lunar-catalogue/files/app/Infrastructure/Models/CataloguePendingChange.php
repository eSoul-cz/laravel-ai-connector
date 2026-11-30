<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use App\Domain\Catalogue\PendingChangeStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What an assistant proposed for one product of the Lunar catalogue, waiting for a person who may manage products. A product has at most
 * one open change (`open_product_id` is unique); a later proposal is merged into it. `changes` holds, per field and language (`name:cs`)
 * and for the collections, the value the assistant saw (`from`) and the proposed one (`to`), with who proposed it.
 *
 * @property int $id
 * @property int $product_id
 * @property int|null $open_product_id
 * @property PendingChangeStatus $status
 * @property array<string, array<string, mixed>> $changes
 * @property int $revision
 * @property string $author_provider
 * @property int $author_id
 * @property string $author_name
 * @property string|null $assistant
 * @property string|null $decided_by_provider
 * @property int|null $decided_by_id
 * @property string|null $decided_by_name
 * @property Carbon|null $decided_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['product_id', 'open_product_id', 'status', 'changes', 'revision', 'author_provider', 'author_id', 'author_name', 'assistant', 'decided_by_provider', 'decided_by_id', 'decided_by_name', 'decided_at'])]
class CataloguePendingChange extends Model
{
    protected $table = 'ai_connector_catalogue_changes';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => PendingChangeStatus::class,
            'changes' => 'array',
            'decided_at' => 'datetime',
        ];
    }
}
