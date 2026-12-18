<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery Notes (SolaCount) support. Additive and re-runnable:
 *  - inventory_settings.protect_reserved_stock (default off: today's behaviour);
 *  - delivery_dispatch_operations: one row per signed delivery operation;
 *  - shipments.delivery_note_uuid;
 *  - inventory.view_financials granted to every stored role that sees money today.
 */
return new class extends Migration {
    private const MONEY_PERMISSIONS = [
        'inventory.view_items', 'inventory.manage_items', 'inventory.view_stock', 'inventory.view_ledger',
        'inventory.view_reports', 'inventory.view_sales', 'inventory.manage_sales_orders',
        'inventory.manage_purchase_orders', 'inventory.manage_returns', 'inventory.manage_shipments',
    ];

    public function up(): void
    {
        $c = $this->getConnection() ?: 'tenant';
        $schema = Schema::connection($c);

        if ($schema->hasTable('inventory_settings') && ! $schema->hasColumn('inventory_settings', 'protect_reserved_stock')) {
            $schema->table('inventory_settings', fn (Blueprint $t) => $t->boolean('protect_reserved_stock')->default(false));
        }
        if ($schema->hasTable('shipments') && ! $schema->hasColumn('shipments', 'delivery_note_uuid')) {
            $schema->table('shipments', function (Blueprint $t) {
                $t->uuid('delivery_note_uuid')->nullable()->index();
            });
        }
        if (! $schema->hasTable('delivery_dispatch_operations')) {
            $schema->create('delivery_dispatch_operations', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('organization_id')->index();
                $t->uuid('operation_uuid');
                $t->string('kind', 16); // dispatch | reverse
                $t->uuid('delivery_note_uuid')->index();
                $t->string('delivery_note_number', 64)->nullable();
                $t->char('payload_hash', 64);
                $t->unsignedBigInteger('actor_id');
                $t->string('status', 24); // posted | reversed | refused
                $t->unsignedBigInteger('sales_order_id')->nullable();
                $t->unsignedBigInteger('shipment_id')->nullable()->index();
                $t->unsignedBigInteger('reversal_sales_return_id')->nullable();
                $t->uuid('reverses_operation_uuid')->nullable();
                // Set only while this operation is the live dispatch of its note; unique blocks a second dispatch.
                $t->uuid('active_note_key')->nullable();
                $t->json('finance_contract')->nullable();
                $t->json('result')->nullable();
                $t->timestamps();
                $t->unique(['organization_id', 'operation_uuid'], 'delivery_ops_org_op_uniq');
                $t->unique(['organization_id', 'active_note_key'], 'delivery_ops_active_note_uniq');
            });
        }

        // Additive role migration: whoever sees money today keeps seeing it.
        if ($schema->hasTable('inventory_custom_roles')) {
            foreach (DB::connection($c)->table('inventory_custom_roles')->get(['id', 'permissions']) as $role) {
                $this->grant($c, 'inventory_custom_roles', 'id', $role->id, $role->permissions);
            }
        }
        if ($schema->hasTable('inventory_operational_role_sets')) {
            foreach (DB::connection($c)->table('inventory_operational_role_sets')->get(['role_key', 'permissions']) as $role) {
                $this->grant($c, 'inventory_operational_role_sets', 'role_key', $role->role_key, $role->permissions);
            }
        }
    }

    private function grant(string $c, string $table, string $key, $id, $json): void
    {
        $permissions = json_decode((string) $json, true);
        if (! is_array($permissions) || in_array('inventory.view_financials', $permissions, true)) {
            return;
        }
        if (array_intersect($permissions, self::MONEY_PERMISSIONS) === []) {
            return;
        }
        $permissions[] = 'inventory.view_financials';
        DB::connection($c)->table($table)->where($key, $id)->update(['permissions' => json_encode(array_values($permissions))]);
    }

    public function down(): void
    {
        // Additive; keep data and grants on code rollback.
    }
};
