<?php

namespace Tests\Feature\Access;

use App\Http\Middleware\MaskFinancials;
use App\Services\Access\InventoryPermissionService;
use App\Support\MoneyVisibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\TenantAware;

final class MoneyVisibilityTest extends TestCase
{
    use TenantAware;

    private function through(array $payload, bool $allowed): array
    {
        $perm = \Mockery::mock(InventoryPermissionService::class);
        $perm->shouldReceive('can')->andReturnUsing(fn ($u, $p) => $p === MoneyVisibility::PERMISSION ? $allowed : true);
        $this->app->instance(InventoryPermissionService::class, $perm);
        $request = Request::create('/api/v1/x');
        $request->setUserResolver(fn () => (object) ['id' => 9]);
        $response = (new MaskFinancials)->handle($request, fn () => new JsonResponse($payload));

        return json_decode($response->getContent(), true);
    }

    public function test_default_roles_that_see_money_today_keep_the_permission(): void
    {
        $roles = config('inventory_permissions.roles');
        foreach (['inventory_manager', 'inventory_viewer', 'inventory_accountant'] as $role) {
            $this->assertContains('inventory.view_financials', $roles[$role], $role);
        }
        $this->assertSame('*', $roles['inventory_admin']);
        foreach (config('inventory_operational_roles') as $key => $role) {
            $this->assertContains('inventory.view_financials', $role['permissions'], $key);
        }
        $this->assertArrayHasKey('inventory.view_financials', config('inventory_permissions.permissions'));
    }

    public function test_money_is_masked_in_order_shipment_return_and_item_payloads_without_the_permission(): void
    {
        $order = ['success' => true, 'data' => ['id' => 4, 'order_number' => 'SO-1', 'subtotal' => '10.00', 'discount_total' => '0.00', 'tax_total' => '1.00', 'total' => '11.00',
            'lines' => [['id' => 1, 'item_id' => 3, 'ordered_qty' => '2.0000', 'unit_price' => '5.0000', 'discount_rate' => '0', 'tax_rate' => '10', 'tax_amount' => '1.00', 'line_total' => '11.00']]]];
        $out = $this->through($order, false)['data'];
        $this->assertSame(['id' => 4, 'order_number' => 'SO-1', 'lines' => [['id' => 1, 'item_id' => 3, 'ordered_qty' => '2.0000']]], $out);

        $shipment = ['data' => ['shipment' => ['id' => 2, 'shipment_number' => 'S1', 'rate_amount' => '12.00', 'lines' => [['id' => 5, 'quantity' => '2', 'unit_cost' => '3.00']]], 'ledger' => [['id' => 8, 'quantity' => '2', 'unit_cost' => '3.0', 'total_cost' => '6.0']]]];
        $out = $this->through($shipment, false)['data'];
        $this->assertSame(['id' => 5, 'quantity' => '2'], $out['shipment']['lines'][0]);
        $this->assertSame(['id' => 8, 'quantity' => '2'], $out['ledger'][0]);
        $this->assertArrayNotHasKey('rate_amount', $out['shipment']);

        $return = ['data' => ['id' => 1, 'lines' => [['returned_qty' => '1', 'unit_cost' => '3', 'line_total' => '3']]]];
        $this->assertSame([['returned_qty' => '1']], $this->through($return, false)['data']['lines']);

        $item = ['data' => ['id' => 3, 'sku' => 'A', 'sales_price' => '9', 'purchase_price' => '4', 'average_cost' => '4', 'on_hand' => '8', 'total_value' => '32']];
        $this->assertSame(['id' => 3, 'sku' => 'A', 'on_hand' => '8'], $this->through($item, false)['data']);
    }

    public function test_pagination_totals_and_quantities_are_not_mistaken_for_money(): void
    {
        $page = ['data' => [['id' => 1, 'quantity' => '4']], 'meta' => ['total' => 120, 'per_page' => 25, 'current_page' => 1]];
        $this->assertSame($page, $this->through($page, false));
    }

    public function test_permission_holders_see_everything_unchanged(): void
    {
        $payload = ['data' => ['id' => 1, 'subtotal' => '10.00', 'total' => '11.00', 'lines' => [['unit_price' => '5', 'unit_cost' => '2']]]];
        $this->assertSame($payload, $this->through($payload, true));
    }

    public function test_additive_role_migration_grants_stored_roles_that_see_money_and_leaves_others(): void
    {
        $this->useTenantA();
        $db = DB::connection('tenant');
        $db->table('inventory_custom_roles')->insert([
            ['organization_id' => 990010, 'key' => 'sees_money', 'name' => 'A', 'permissions' => json_encode(['inventory.view_items', 'inventory.view_sales']), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['organization_id' => 990010, 'key' => 'no_money', 'name' => 'B', 'permissions' => json_encode(['inventory.manage_picking']), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['organization_id' => 990010, 'key' => 'already', 'name' => 'C', 'permissions' => json_encode(['inventory.view_items', 'inventory.view_financials']), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $migration = require base_path('database/migrations/tenant/2026_12_18_100000_add_delivery_note_dispatch_and_money_visibility.php');
        $migration->up();
        $migration->up(); // re-runnable
        $perms = fn ($k) => json_decode($db->table('inventory_custom_roles')->where('key', $k)->value('permissions'), true);
        $this->assertContains('inventory.view_financials', $perms('sees_money'));
        $this->assertNotContains('inventory.view_financials', $perms('no_money'));
        $this->assertSame(1, count(array_keys($perms('already'), 'inventory.view_financials')));
        $this->assertSame(1, count(array_keys($perms('sees_money'), 'inventory.view_financials')));
    }
}
