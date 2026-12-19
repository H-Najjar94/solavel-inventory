<?php

namespace Tests\Feature\Sales;

use App\Models\Tenant\InventorySetting;
use App\Models\Tenant\StockBalance;
use App\Models\Tenant\StockLedger;
use App\Services\Documents\OpeningStockService;
use App\Services\Documents\SalesOrderService;
use App\Services\Documents\ShipmentService;
use Illuminate\Support\Str;
use Tests\Support\StockTestFactory as F;
use Tests\Support\TenantTestManager;
use Tests\TestCase;
use Tests\Traits\TenantAware;

/** Delivery Notes phase 4 prerequisites: reservation protection, credited remainder, warehouse guard, duplicates. */
final class ShipmentHardeningTest extends TestCase
{
    use TenantAware;

    private function stock(array $settings = []): array
    {
        $this->useTenantA();
        InventorySetting::query()->updateOrCreate(['organization_id' => TenantTestManager::ORG_A], $settings + ['default_costing_method' => 'average', 'allow_negative_stock' => false]);
        $warehouse = F::warehouse();
        $item = F::averageItem();
        $opening = app(OpeningStockService::class);
        $opening->post($opening->createDraft(['warehouse_id' => $warehouse->id], [['item_id' => $item->id, 'quantity' => '10', 'unit_cost' => '3']]));

        return [$warehouse, $item];
    }

    private function order($warehouse, $item, string $qty, bool $reserve = false)
    {
        $sales = app(SalesOrderService::class);
        $order = $sales->confirm($sales->createDraft(['warehouse_id' => $warehouse->id], [['item_id' => $item->id, 'ordered_qty' => $qty, 'unit_price' => '7']]));

        return $reserve ? $sales->reserve($order) : $order;
    }

    private function ship($order, $warehouse, $item, string $qty)
    {
        $svc = app(ShipmentService::class);
        $draft = $svc->createDraft(['shipment_number' => 'HARD-'.Str::uuid(), 'sales_order_id' => $order->id, 'warehouse_id' => $warehouse->id],
            [['sales_order_line_id' => $order->lines->first()->id, 'item_id' => $item->id, 'quantity' => $qty]]);

        return $svc->post($draft);
    }

    public function test_default_keeps_todays_behaviour_other_orders_reservation_can_be_consumed(): void
    {
        [$wh, $item] = $this->stock();
        $this->order($wh, $item, '8', true);          // B reserves 8 of 10
        $a = $this->order($wh, $item, '5');           // A (unreserved) ships 5 -> 5 left < 8 reserved
        $this->ship($a, $wh, $item, '5');
        $this->assertSame('5.000000', (string) StockBalance::query()->where('item_id', $item->id)->value('on_hand_qty'));
    }

    public function test_protection_blocks_consuming_stock_reserved_by_other_orders(): void
    {
        [$wh, $item] = $this->stock(['protect_reserved_stock' => true]);
        $this->order($wh, $item, '8', true);
        $a = $this->order($wh, $item, '5');
        $before = StockLedger::query()->count();
        try {
            $this->ship($a, $wh, $item, '5');
            $this->fail('Reserved stock of another order was consumed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('reserved for other orders', $e->getMessage());
        }
        $this->assertSame($before, StockLedger::query()->count());
        $this->ship($a, $wh, $item, '2'); // 10 - 8 reserved = 2 free
        $this->assertSame('8.000000', (string) StockBalance::query()->where('item_id', $item->id)->value('on_hand_qty'));
    }

    public function test_protection_excludes_the_shipments_own_order_reservation(): void
    {
        [$wh, $item] = $this->stock(['protect_reserved_stock' => true]);
        $mine = $this->order($wh, $item, '8', true);
        $this->ship($mine, $wh, $item, '8');
        $balance = StockBalance::query()->where('item_id', $item->id)->first();
        $this->assertSame('2.000000', (string) $balance->on_hand_qty);
        $this->assertSame('0.000000', (string) $balance->reserved_qty);
    }

    public function test_config_rollout_flag_turns_protection_on_without_the_org_setting(): void
    {
        [$wh, $item] = $this->stock();
        config(['inventory.protect_reserved_stock' => true]);
        $this->order($wh, $item, '8', true);
        $a = $this->order($wh, $item, '5');
        $this->expectException(\RuntimeException::class);
        $this->ship($a, $wh, $item, '5');
    }

    public function test_two_postings_are_serialised_on_the_balance_row_and_cannot_both_take_reserved_stock(): void
    {
        [$wh, $item] = $this->stock(['protect_reserved_stock' => true]);
        $this->order($wh, $item, '6', true);       // 4 free
        $a = $this->order($wh, $item, '4');
        $b = $this->order($wh, $item, '4');
        $this->ship($a, $wh, $item, '4');           // takes all free stock
        try {
            $this->ship($b, $wh, $item, '4');       // the second sees reserved = 6, on_hand = 6
            $this->fail('Second dispatch consumed reserved stock');
        } catch (\RuntimeException) {
        }
        $this->assertSame('6.000000', (string) StockBalance::query()->where('item_id', $item->id)->value('on_hand_qty'));
        $this->assertSame('6.000000', (string) StockBalance::query()->where('item_id', $item->id)->value('reserved_qty'));
    }

    public function test_order_with_credited_remainder_becomes_shipped(): void
    {
        [$wh, $item] = $this->stock();
        $order = $this->order($wh, $item, '10');
        $order->lines->first()->update(['cancelled_qty' => '4']);
        $this->ship($order, $wh, $item, '6');
        $this->assertSame('shipped', $order->fresh()->status);
    }

    public function test_order_stays_partially_shipped_while_quantity_is_still_owed(): void
    {
        [$wh, $item] = $this->stock();
        $order = $this->order($wh, $item, '10');
        $order->lines->first()->update(['cancelled_qty' => '2']);
        $this->ship($order, $wh, $item, '5');
        $this->assertSame('partially_shipped', $order->fresh()->status);
    }

    public function test_line_warehouse_different_from_header_is_rejected_clearly(): void
    {
        [$wh, $item] = $this->stock();
        $other = F::warehouse();
        $order = $this->order($wh, $item, '5');
        try {
            app(ShipmentService::class)->createDraft(['shipment_number' => 'HARD-'.Str::uuid(), 'sales_order_id' => $order->id, 'warehouse_id' => $wh->id],
                [['sales_order_line_id' => $order->lines->first()->id, 'item_id' => $item->id, 'quantity' => '1', 'warehouse_id' => $other->id]]);
            $this->fail('Mismatched line warehouse accepted');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertSame(__('inventory.documents.shipment_line_warehouse_mismatch'), $e->errors()['lines'][0]);
        }
    }

    public function test_reposting_a_posted_shipment_never_dispatches_twice(): void
    {
        [$wh, $item] = $this->stock();
        $order = $this->order($wh, $item, '5');
        $posted = $this->ship($order, $wh, $item, '5');
        $ledger = StockLedger::query()->count();
        app(ShipmentService::class)->post($posted);
        $this->assertSame($ledger, StockLedger::query()->count());
        $this->assertSame('5.0000', (string) $order->lines->first()->fresh()->shipped_qty);
    }
}
