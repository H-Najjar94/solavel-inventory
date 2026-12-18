<?php

namespace App\Models\Tenant;

use App\Tenancy\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

/** One signed delivery.* operation (dispatch or full reversal) requested by a SolaCount delivery note. */
final class DeliveryDispatchOperation extends Model
{
    use BelongsToOrganization;

    protected $table = 'delivery_dispatch_operations';

    protected $guarded = ['id'];

    protected $casts = ['finance_contract' => 'array', 'result' => 'array'];
}
