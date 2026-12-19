<?php

namespace Tests\Feature\Reports;

use App\Models\Tenant\InventorySetting;
use App\Models\Tenant\Shipment;
use App\Services\Documents\OpeningStockService;
use App\Services\Documents\SalesOrderService;
use App\Services\Documents\ShipmentService;
use App\Services\Reports\InventoryReportService;
use App\Services\Reports\ReportExportService;
use App\Services\Reports\ReportFilters;
use App\Support\MoneyVisibility;
use Illuminate\Support\Str;
use Tests\Support\StockTestFactory as F;
use Tests\Support\TenantTestManager;
use Tests\TestCase;
use Tests\Traits\TenantAware;

final class ShipmentReturnReportingTest extends TestCase
{
    use TenantAware;

    private function shipped(): array
    {
        $this->useTenantA();
        InventorySetting::query()->updateOrCreate(['organization_id' => TenantTestManager::ORG_A], ['default_costing_method' => 'average', 'allow_negative_stock' => false]);
        $wh = F::warehouse();
        $item = F::averageItem();
        $os = app(OpeningStockService::class);
        $os->post($os->createDraft(['warehouse_id' => $wh->id], [['item_id' => $item->id, 'quantity' => '20', 'unit_cost' => '3']]));
        $so = app(SalesOrderService::class);
        $order = $so->confirm($so->createDraft(['warehouse_id' => $wh->id], [['item_id' => $item->id, 'ordered_qty' => '10', 'unit_price' => '7']]));
        $ship = app(ShipmentService::class);
        $draft = $ship->createDraft(['shipment_number' => 'REP-'.Str::uuid(), 'sales_order_id' => $order->id, 'warehouse_id' => $wh->id],
            [['sales_order_line_id' => $order->lines->first()->id, 'item_id' => $item->id, 'quantity' => '6']]);
        $ship->post($draft);

        return [$wh, $item, $order, $draft->fresh('lines')];
    }

    public function test_shipment_report_is_net_of_posted_returns_only(): void
    {
        [, $item, , $shipment] = $this->shipped();
        $report = fn () => app(InventoryReportService::class)->run('shipment', new ReportFilters);
        $row = $report()['rows']->firstWhere('id', $shipment->id);
        $this->assertSame('6.0000', $row->shipped_qty);
        $this->assertSame('0.000000', $row->returned_qty);
        $this->assertSame('6.000000', $row->net_shipped_qty);

        $return = app(\App\Services\Documents\SalesReturnService::class)->createDraft(['return_number' => 'REP-R1', 'shipment_id' => $shipment->id, 'reason' => 'Damaged on arrival'],
            [['source_line_id' => $shipment->lines->first()->id, 'item_id' => $item->id, 'returned_qty' => '2', 'entered_qty' => '2', 'condition' => 'resellable']]);
        $this->assertSame('0.000000', $report()['rows']->firstWhere('id', $shipment->id)->returned_qty, 'a draft return is not counted');
        \Illuminate\Support\Facades\DB::connection('tenant')->table('sales_returns')->where('id', $return->id)->update(['status' => 'posted']);
        $result = $report();
        $row = $result['rows']->firstWhere('id', $shipment->id);
        $this->assertSame('2.000000', $row->returned_qty);
        $this->assertSame('4.000000', $row->net_shipped_qty);
        $this->assertSame('4.000000', $result['summary']['net_shipped_qty']);
    }

    public function test_row_ceiling_is_stated_not_silent_and_exports_state_it(): void
    {
        [$wh, $item, $order] = $this->shipped();
        $ship = app(ShipmentService::class);
        for ($i = 0; $i < 2; $i++) {
            $ship->post($ship->createDraft(['shipment_number' => 'REP-'.Str::uuid(), 'sales_order_id' => $order->id, 'warehouse_id' => $wh->id],
                [['sales_order_line_id' => $order->lines->first()->id, 'item_id' => $item->id, 'quantity' => '1']]));
        }
        $reports = app(InventoryReportService::class);
        $short = $reports->run('shipment', (new ReportFilters)->withLimit(2));
        $this->assertTrue($short['truncated']);
        $this->assertSame(2, $short['row_count']);
        $this->assertSame(2, $short['row_limit']);
        $full = $reports->run('shipment', (new ReportFilters)->withLimit(5000));
        $this->assertFalse($full['truncated']);
        $this->assertSame(3, $full['row_count']);

        ob_start();
        app(ReportExportService::class)->csv($short)->sendContent();
        $csv = ob_get_clean();
        $this->assertStringContainsString(__('inventory.reports.truncated', ['limit' => 2]), $csv);
        ob_start();
        app(ReportExportService::class)->csv($full)->sendContent();
        $this->assertStringNotContainsString('Showing the first', ob_get_clean());
    }

    public function test_dashboard_counts_partially_shipped_orders_as_open_work(): void
    {
        $this->shipped(); // 6 of 10 shipped -> partially_shipped
        $m = app(\App\Services\Reports\DashboardMetricsService::class)->metrics();
        $json = json_encode($m);
        $this->assertStringContainsString('pending_sales_orders', $json);
        $this->assertSame(1, (int) ($m['pending_sales_orders'] ?? $m['sales']['pending_sales_orders'] ?? $m['kpis']['pending_sales_orders'] ?? 0));
        $this->assertSame(1, (int) ($m['awaiting_ship'] ?? $m['sales']['awaiting_ship'] ?? $m['kpis']['awaiting_ship'] ?? 0));
    }

    public function test_money_is_removed_from_report_columns_rows_and_summary_without_the_permission(): void
    {
        $this->useTenantA();
        $report = ['key' => 'x', 'columns' => ['sku', 'quantity', 'unit_cost', 'total_value'], 'column_labels' => ['unit_cost' => 'Unit cost', 'sku' => 'SKU'],
            'rows' => [(object) ['sku' => 'A', 'quantity' => '2', 'unit_cost' => '3', 'total_value' => '6']], 'summary' => ['items' => 1, 'total_value' => '6']];
        $perm = \Mockery::mock(\App\Services\Access\InventoryPermissionService::class);
        $perm->shouldReceive('can')->andReturn(false);
        $this->app->instance(\App\Services\Access\InventoryPermissionService::class, $perm);
        request()->setUserResolver(fn () => (object) ['id' => 5]);
        $out = MoneyVisibility::stripReport($report);
        $this->assertSame(['sku', 'quantity'], $out['columns']);
        $this->assertSame(['sku' => 'A', 'quantity' => '2'], $out['rows'][0]);
        $this->assertSame(['items' => 1], $out['summary']);
        $this->assertArrayNotHasKey('unit_cost', $out['column_labels']);
    }
}
