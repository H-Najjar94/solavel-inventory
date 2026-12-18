<?php

namespace App\Models\Tenant;

use App\Tenancy\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/** SolaInv-owned delivery note of one posted shipment. Frozen content, never any money. */
final class DeliveryNote extends Model
{
    use BelongsToOrganization;

    protected $table = 'stock_delivery_notes';

    protected $guarded = ['id'];

    protected $casts = ['content' => 'array', 'note_date' => 'date:Y-m-d', 'received_at' => 'date:Y-m-d', 'issued_at' => 'datetime', 'cancelled_at' => 'datetime'];
}
