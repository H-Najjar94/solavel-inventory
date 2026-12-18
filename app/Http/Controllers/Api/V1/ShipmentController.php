<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Http\Controllers\Api\Concerns\PresentsFulfilmentNames;
use App\Http\Requests\Api\StoreShipmentRequest;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\Shipment;
use App\Models\Tenant\Pack;
use App\Models\Tenant\PickList;
use App\Services\Access\WarehouseAccessService;
use App\Services\Documents\ShipmentService;
use App\Services\Shipping\CarrierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ShipmentController extends ApiController
{
    use PresentsFulfilmentNames;
    use \App\Http\Controllers\Api\Concerns\ResolvesTraceOverrides;

    public function __construct(private ShipmentService $service, private CarrierService $carriers, private WarehouseAccessService $warehouseAccess) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) $request->query('per_page', 25), 100);
        $query = Shipment::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('sales_order_id'), fn ($q) => $q->where('sales_order_id', (int) $request->query('sales_order_id')))
            ->orderByDesc('id');
        $this->warehouseAccess->scope($query);
        $allowed = $this->warehouseAccess->allowedIds();
        if ($allowed !== null) {
            $query->whereDoesntHave('lines', fn ($lines) => $lines->whereNotNull('warehouse_id')->whereNotIn('warehouse_id', $allowed));
            $query->where(function ($shipments) use ($allowed) {
                $shipments->whereNull('sales_order_id')->orWhereIn('sales_order_id', SalesOrder::query()->select('id')->whereIn('warehouse_id', $allowed));
            });
            $query->where(function ($shipments) use ($allowed) {
                $shipments->whereNull('pack_id')->orWhereIn('pack_id', Pack::query()->select('id')
                    ->whereIn('sales_order_id', SalesOrder::query()->select('id')->whereIn('warehouse_id', $allowed))
                    ->where(function ($packs) use ($allowed) {
                        $packs->whereNull('pick_list_id')->orWhereIn('pick_list_id', PickList::query()
                            ->select('id')->whereIn('warehouse_id', $allowed)
                            ->whereDoesntHave('lines', fn ($lines) => $lines->whereNotNull('warehouse_id')->whereNotIn('warehouse_id', $allowed)));
                    }));
            });
        }

        $this->applyListSort($query, $request, [
            'number' => 'shipment_number',
            'order' => $this->sortByRelated('sales_orders', 'order_number', 'sales_order_id'),
            'date' => 'ship_date',
            'carrier' => 'carrier',
            'status' => 'status',
        ]);

        $page = $query->paginate($perPage)->withQueryString();
        $this->nameDocuments($page);

        return $this->paginated($page);
    }

    public function show(Shipment $shipment): JsonResponse
    {
        $this->assertShipmentScope($shipment);
        $shipment->load('lines');
        $ledger = \App\Models\Tenant\StockLedger::query()
            ->where('source_type', Shipment::class)->where('source_id', $shipment->id)->get();
        $costs = $ledger->keyBy('source_line_id');
        $returned = \Illuminate\Support\Facades\DB::connection('tenant')->table('sales_return_lines as lines')
            ->join('sales_returns as returns', 'returns.id', '=', 'lines.sales_return_id')
            ->where('lines.organization_id', $shipment->organization_id)->where('returns.shipment_id', $shipment->id)
            ->whereNull('returns.deleted_at')->whereNotIn('returns.status', ['cancelled'])
            ->selectRaw('lines.source_shipment_line_id, SUM(lines.returned_qty) returned_qty')
            ->groupBy('lines.source_shipment_line_id')->pluck('returned_qty', 'source_shipment_line_id');
        $shipment->lines->each(function ($line) use ($costs, $returned): void {
            $used = (string) ($returned[$line->id] ?? '0');
            $remaining = \App\Services\Stock\Support\Decimal::qty(\App\Services\Stock\Support\Decimal::sub((string) $line->quantity, $used));
            $factor = (string) ($line->unit_conversion_factor ?? 1);
            $line->setAttribute('remaining_base_qty', $remaining);
            $line->setAttribute('remaining_entered_qty', \App\Services\Stock\Support\Decimal::qty(\App\Services\Stock\Support\Decimal::div($remaining, $factor)));
            $line->setAttribute('source_stock_ledger_id', $costs->get($line->id)?->id);
            $line->setAttribute('unit_cost', $costs->get($line->id)?->unit_cost);
        });

        if ($shipment->status === 'draft') {
            // The server cap, shown to the user: what is still open on each order line (entered unit).
            $sources = \App\Models\Tenant\SalesOrderLine::query()->whereIn('id', $shipment->lines->pluck('sales_order_line_id')->filter())->get()->keyBy('id');
            $shipment->lines->each(function ($line) use ($sources): void {
                $src = $sources->get($line->sales_order_line_id);
                if (! $src) {
                    return;
                }
                $open = \App\Services\Stock\Support\Decimal::sub(\App\Services\Stock\Support\Decimal::sub((string) $src->ordered_qty, (string) $src->shipped_qty), (string) ($src->cancelled_qty ?? '0'));
                $line->setAttribute('order_remaining_entered_qty', \App\Services\Stock\Support\Decimal::qty(\App\Services\Stock\Support\Decimal::div($open, (string) ($src->unit_conversion_factor ?: '1'))));
            });
        }

        $this->nameDocuments([$shipment]);
        $this->nameLines($shipment->lines);

        return $this->success(['shipment' => $shipment, 'ledger' => $ledger,
            'delivery_note' => \App\Services\Delivery\DeliveryShipmentReader::createNoteLink($shipment),
            'standalone_delivery_note' => \App\Services\Delivery\DeliveryNoteService::offer($shipment)]);
    }

    public function rates(Shipment $shipment): JsonResponse
    {
        $this->assertShipmentScope($shipment);
        return $this->success(['rates' => $this->carriers->rates($shipment)]);
    }

    public function label(Request $request, Shipment $shipment): JsonResponse
    {
        $this->assertShipmentScope($shipment);
        $data = $request->validate([
            'service_code' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->success(['label' => $this->carriers->generateLabel($shipment, $data['service_code'] ?? null)]);
    }

    public function tracking(Shipment $shipment): JsonResponse
    {
        $this->assertShipmentScope($shipment);
        return $this->success(['tracking' => $this->carriers->tracking($shipment)]);
    }

    /** Build a draft shipment payload from a sales order's outstanding lines. */
    public function fromSalesOrder(SalesOrder $sales_order): JsonResponse
    {
        $this->warehouseAccess->assertAllowed((int) $sales_order->warehouse_id);
        foreach ($sales_order->lines()->distinct()->pluck('warehouse_id') as $warehouseId) {
            $this->warehouseAccess->assertAllowed((int) ($warehouseId ?: $sales_order->warehouse_id));
        }
        return $this->success([
            'sales_order' => $sales_order->only(['id', 'order_number', 'warehouse_id', 'customer_name']),
            'lines' => $this->service->fromSalesOrder($sales_order),
        ]);
    }

    public function store(StoreShipmentRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->assertSubmittedScope($data);
        $shipment = $this->service->createDraft(collect($data)->except('lines')->toArray(), $data['lines']);

        return $this->success($shipment, 201);
    }

    public function update(StoreShipmentRequest $request, Shipment $shipment): JsonResponse
    {
        $this->assertShipmentScope($shipment);
        try {
            $data = $request->validated();
            $this->assertSubmittedScope($data);
            $updated = $this->service->updateDraft($shipment, collect($data)->except('lines')->toArray(), $data['lines']);
        } catch (RuntimeException $e) {
            return $this->error('shipment_update_failed', $e->getMessage(), 422);
        }

        return $this->success($updated);
    }

    public function post(Request $request, Shipment $shipment): JsonResponse
    {
        $this->assertShipmentScope($shipment);
        try { $posted = $this->service->post($shipment, $this->resolveTraceOverrides($request)); }
        catch (RuntimeException $e) { return $this->error('shipment_post_failed', $e->getMessage(), 422); }

        return $this->success($posted->fresh('lines'));
    }

    private function assertShipmentScope(Shipment $shipment): void
    {
        $this->warehouseAccess->assertAllowed((int) $shipment->warehouse_id);
        foreach ($shipment->lines()->distinct()->pluck('warehouse_id') as $warehouseId) {
            $this->warehouseAccess->assertAllowed((int) ($warehouseId ?: $shipment->warehouse_id));
        }
        $this->assertSourceScope($shipment->sales_order_id, $shipment->pack_id);
    }

    private function assertSubmittedScope(array $data): void
    {
        $warehouseId = (int) $data['warehouse_id'];
        $this->warehouseAccess->assertAllowed($warehouseId);
        foreach ($data['lines'] as $line) {
            $this->warehouseAccess->assertAllowed((int) ($line['warehouse_id'] ?? $warehouseId));
        }
        $this->assertSourceScope($data['sales_order_id'] ?? null, $data['pack_id'] ?? null);
    }

    private function assertSourceScope(?int $salesOrderId, ?int $packId): void
    {
        if ($salesOrderId) {
            $order = SalesOrder::query()->findOrFail($salesOrderId);
            $this->warehouseAccess->assertAllowed((int) $order->warehouse_id);
            foreach ($order->lines()->distinct()->pluck('warehouse_id') as $warehouseId) {
                $this->warehouseAccess->assertAllowed((int) ($warehouseId ?: $order->warehouse_id));
            }
        }
        if ($packId) {
            $pack = Pack::query()->findOrFail($packId);
            $order = SalesOrder::query()->findOrFail($pack->sales_order_id);
            $this->warehouseAccess->assertAllowed((int) $order->warehouse_id);
            foreach ($order->lines()->distinct()->pluck('warehouse_id') as $warehouseId) {
                $this->warehouseAccess->assertAllowed((int) ($warehouseId ?: $order->warehouse_id));
            }
            if ($pack->pick_list_id) {
                $pickList = PickList::query()->findOrFail($pack->pick_list_id);
                $this->warehouseAccess->assertAllowed((int) $pickList->warehouse_id);
                foreach ($pickList->lines()->distinct()->pluck('warehouse_id') as $warehouseId) {
                    $this->warehouseAccess->assertAllowed((int) ($warehouseId ?: $pickList->warehouse_id));
                }
            }
        }
    }
}
