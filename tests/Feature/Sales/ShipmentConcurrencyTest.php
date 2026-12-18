<?php

namespace Tests\Feature\Sales;

use App\Models\Tenant\{DeliveryDispatchOperation, InventorySetting, StockBalance, StockLedger};
use App\Services\Documents\{OpeningStockService, SalesOrderService, ShipmentService};
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\{CommittedTenantFixture, StockTestFactory as F, TenantTestManager};
use Tests\TestCase;
use Tests\Traits\TenantAware;

/**
 * Real two-session contention (forked process A holds the balance row lock, parent B contends), as in
 * DraftDeactivationRaceTest. Needs the sealed committed-fixture launcher; elsewhere it skips rather than fakes.
 */
#[\PHPUnit\Framework\Attributes\Group('committed-native-transport')]
final class ShipmentConcurrencyTest extends TestCase
{
    use TenantAware;

    private const HOLD_US = 2_000_000;

    public function test_unique_index_is_the_backstop_against_a_second_live_dispatch_of_one_note(): void
    {
        $this->useTenantA();
        $row = ['organization_id' => TenantTestManager::ORG_A, 'delivery_note_uuid' => (string) Str::uuid(), 'kind' => 'dispatch', 'payload_hash' => str_repeat('a', 64),
            'actor_id' => 1, 'status' => 'posted', 'created_at' => now(), 'updated_at' => now()];
        $row['active_note_key'] = $row['delivery_note_uuid'];
        DB::connection('tenant')->table('delivery_dispatch_operations')->insert($row + ['operation_uuid' => (string) Str::uuid()]);
        $this->expectException(QueryException::class);
        DB::connection('tenant')->table('delivery_dispatch_operations')->insert($row + ['operation_uuid' => (string) Str::uuid()]);
    }

    public function test_second_session_cannot_take_stock_reserved_while_first_holds_the_balance_lock(): void
    {
        if (! function_exists('pcntl_fork') || ! is_file('/qualification/host-net-namespace')) {
            $this->markTestSkipped('Requires pcntl and the sealed committed-fixture launcher (not available in this lane).');
        }
        $this->useTenantA();
        $fixture = new CommittedTenantFixture($this->tenantTestManager);
        InventorySetting::updateOrCreate(['organization_id' => TenantTestManager::ORG_A], ['allow_negative_stock' => false, 'protect_reserved_stock' => true]);
        $wh = F::warehouse();
        $item = F::averageItem();
        $os = app(OpeningStockService::class);
        $os->post($os->createDraft(['warehouse_id' => $wh->id], [['item_id' => $item->id, 'quantity' => '10', 'unit_cost' => '3']]));
        $so = app(SalesOrderService::class);
        $mk = fn ($q, $reserve) => ($reserve ? fn ($o) => $so->reserve($o) : fn ($o) => $o)($so->confirm($so->createDraft(['warehouse_id' => $wh->id], [['item_id' => $item->id, 'ordered_qty' => $q, 'unit_price' => '1']])));
        $reservedOrder = $mk('6', true);
        $a = $mk('4', false);
        $b = $mk('4', false);
        $fixture->commit();
        $ship = fn ($order) => app(ShipmentService::class)->post(app(ShipmentService::class)->createDraft(
            ['shipment_number' => 'CONC-'.Str::uuid(), 'sales_order_id' => $order->id, 'warehouse_id' => $wh->id],
            [['sales_order_line_id' => $order->lines->first()->id, 'item_id' => $item->id, 'quantity' => '4']]));

        $root = sys_get_temp_dir().'/ship-race-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        DB::disconnect('tenant');
        $pid = pcntl_fork();
        if ($pid === 0) {
            DB::purge('tenant');
            try {
                DB::connection('tenant')->transaction(function () use ($ship, $a, $root) {
                    $ship($a);
                    file_put_contents($root.'/locked', '1');
                    usleep(self::HOLD_US);
                });
                file_put_contents($root.'/a', '1');
            } catch (\Throwable $e) {
                file_put_contents($root.'/a', $e->getMessage());
            }
            exit(0);
        }
        for ($i = 0; $i < 3000 && ! is_file($root.'/locked') && ! is_file($root.'/a'); $i++) {
            usleep(5000);
        }
        DB::purge('tenant');
        $started = microtime(true);
        $refused = false;
        try {
            $ship($b);
        } catch (\RuntimeException) {
            $refused = true;
        }
        $waited = microtime(true) - $started;
        pcntl_waitpid($pid, $status);
        $this->assertSame('1', file_get_contents($root.'/a'));
        $this->assertTrue($refused, 'B must not consume the 6 units reserved for the other order');
        $this->assertGreaterThan(1.0, $waited, 'B waited for A on the balance row lock');
        $this->assertSame('6.000000', (string) StockBalance::query()->where('item_id', $item->id)->value('on_hand_qty'));
        $fixture->restore();
    }
}
