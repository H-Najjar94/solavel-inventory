<?php

namespace App\Services\Delivery;

use App\Models\Tenant\{Customer, FulfillmentRequest, IntegrationDocumentLifecycleMapping, IntegrationMasterDataMapping, IntegrationOrganizationMapping, Item, Lot, SalesOrder, SerialNumber, Shipment, Unit, Warehouse};
use App\Services\Access\{InventoryPermissionService, WarehouseAccessService};
use App\Services\Stock\Support\Decimal;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Support\Str;

/**
 * Read-only delivery facts of POSTED shipments, for SolaCount delivery notes. Never any money.
 * A shipment is "historical" when it (or its order) was written by the historical replay helper
 * ("Historical source ..." notes): SolaCount must never treat those as confirmed deliveries.
 */
final class DeliveryShipmentReader
{
    public static function shipmentUuid(Shipment $s): string
    {
        $life = IntegrationDocumentLifecycleMapping::query()->where('source_document_type', 'shipment')->where('source_document_id', (string) $s->id)->value('mapping_uuid');

        return $life ?: self::stableUuid($s->organization_id.':shipment:'.$s->id);
    }

    private static function stableUuid(string $name): string
    {
        $h = md5('delivery.v1:'.$name);

        return sprintf('%s-%s-5%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), dechex(8 | (hexdec($h[16]) & 3)).substr($h, 17, 3), substr($h, 20, 12));
    }

    private function guard(): void
    {
        $user = request()->user();
        abort_unless($user && app(InventoryPermissionService::class)->can($user, 'inventory.view_sales'), 403, 'workspace_permission_required');
    }

    public static function isHistorical(Shipment $s, ?SalesOrder $order = null): bool
    {
        $marker = fn ($text) => is_string($text) && str_starts_with(ltrim($text), 'Historical source');

        return $marker($s->notes) || $marker($order?->notes);
    }

    private function origin(Shipment $s, bool $historical): string
    {
        return $historical ? 'historical_source' : ($s->delivery_note_uuid ? 'delivery_note' : 'posted_shipment');
    }

    private function customerExternal(?int $customerId): ?string
    {
        if (! $customerId) {
            return null;
        }
        $m = IntegrationOrganizationMapping::query()->whereIn('status', ['verified', 'verified_hold'])->first();
        if (! $m) {
            return null;
        }
        $v = IntegrationMasterDataMapping::query()->where('organization_mapping_uuid', $m->mapping_uuid)->where('entity_type', 'customer')
            ->where('solastock_record_id', (string) $customerId)->where('status', 'verified')->whereNull('conflict_code')->value('solabooks_record_id');

        return $v === null ? null : (string) $v;
    }

    public function search(array $data): array
    {
        $this->guard();
        Validator::make($data, ['q' => 'nullable|string|max:100', 'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d',
            'customer_id' => 'nullable|integer', 'warehouse_id' => 'nullable|integer', 'include_historical' => 'nullable|boolean',
            'unlinked_only' => 'nullable|boolean', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100'])->validate();
        $per = (int) ($data['per_page'] ?? 25);
        $page = (int) ($data['page'] ?? 1);
        $allowed = app(WarehouseAccessService::class)->allowedIds();
        $q = Shipment::query()->where('status', 'posted')->whereNull('reversed_at')
            ->when($allowed !== null, fn ($x) => $x->whereIn('warehouse_id', $allowed))
            ->when($data['warehouse_id'] ?? null, fn ($x, $v) => $x->where('warehouse_id', $v))
            ->when($data['date_from'] ?? null, fn ($x, $v) => $x->whereDate('ship_date', '>=', $v))
            ->when($data['date_to'] ?? null, fn ($x, $v) => $x->whereDate('ship_date', '<=', $v))
            ->when(! empty($data['unlinked_only']), fn ($x) => $x->whereNull('delivery_note_uuid'))
            ->when($data['customer_id'] ?? null, fn ($x, $v) => $x->whereIn('sales_order_id', SalesOrder::query()->where('customer_id', $v)->select('id')))
            ->when($data['q'] ?? null, fn ($x, $v) => $x->where(fn ($y) => $y->where('shipment_number', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $v).'%')
                ->orWhereIn('sales_order_id', SalesOrder::query()->where('order_number', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $v).'%')->select('id'))));
        if (empty($data['include_historical'])) {
            $q->where(fn ($x) => $x->whereNull('notes')->orWhere('notes', 'not like', 'Historical source%'))
                ->where(fn ($x) => $x->whereNull('sales_order_id')->orWhereNotIn('sales_order_id', SalesOrder::query()->where('notes', 'like', 'Historical source%')->select('id')));
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('ship_date')->orderByDesc('id')->forPage($page, $per)->get();
        $orders = SalesOrder::query()->whereIn('id', $rows->pluck('sales_order_id')->filter())->get()->keyBy('id');
        $items = $rows->map(function (Shipment $s) use ($orders) {
            $order = $orders->get($s->sales_order_id);
            $hist = self::isHistorical($s, $order);

            return ['shipment_id' => $s->id, 'shipment_uuid' => self::shipmentUuid($s), 'number' => $s->shipment_number, 'ship_date' => $s->ship_date?->format('Y-m-d'),
                'warehouse_id' => (int) $s->warehouse_id, 'customer_id' => $order?->customer_id, 'customer_external_id' => $this->customerExternal($order?->customer_id),
                'origin' => $this->origin($s, $hist), 'is_historical' => $hist, 'delivery_note_uuid' => $s->delivery_note_uuid];
        })->all();

        return ['items' => $items, 'page' => $page, 'per_page' => $per, 'total' => $total];
    }

    public function show(array $data): array
    {
        $this->guard();
        Validator::make($data, ['shipment_id' => 'required|integer|min:1'])->validate();
        $s = Shipment::query()->with('lines')->where('status', 'posted')->findOrFail((int) $data['shipment_id']);
        app(WarehouseAccessService::class)->assertAllowed((int) $s->warehouse_id);
        $order = $s->sales_order_id ? SalesOrder::query()->find($s->sales_order_id) : null;
        $request = $order ? FulfillmentRequest::query()->where('sales_order_id', $order->id)->first() : null;
        $hist = self::isHistorical($s, $order);
        $returned = DB::connection('tenant')->table('sales_return_lines as l')->join('sales_returns as r', 'r.id', '=', 'l.sales_return_id')
            ->where('r.shipment_id', $s->id)->whereNull('r.deleted_at')->where('r.status', 'posted')
            ->selectRaw('l.source_shipment_line_id, SUM(l.returned_qty) q')->groupBy('l.source_shipment_line_id')->pluck('q', 'source_shipment_line_id');
        $customer = $order?->customer_id ? Customer::query()->find($order->customer_id) : null;
        $lines = $s->lines->map(function ($l) use ($returned) {
            $item = Item::query()->withTrashed()->find($l->item_id);
            $unit = $l->entered_unit_id ? Unit::query()->withTrashed()->find($l->entered_unit_id) : null;
            $factor = (string) ($l->unit_conversion_factor ?: '1');
            $ret = Decimal::qty((string) ($returned[$l->id] ?? '0'));

            return ['line_id' => $l->id, 'line_uuid' => self::stableUuid($l->organization_id.':shipment_line:'.$l->id), 'item_id' => $l->item_id, 'item_external_id' => $this->itemExternal((int) $l->item_id),
                'code' => $item?->sku, 'name' => $item?->name, 'unit' => $unit ? ['id' => $unit->id, 'code' => $unit->code, 'name' => $unit->name] : null,
                'quantity' => Decimal::qty((string) ($l->entered_qty ?? $l->quantity)), 'base_quantity' => Decimal::qty((string) $l->quantity),
                'returned_quantity' => Decimal::qty(Decimal::div($ret, $factor)), 'returned_base_quantity' => $ret,
                'lots' => $l->lot_id ? [['id' => $l->lot_id, 'code' => Lot::query()->whereKey($l->lot_id)->value('lot_code')]] : [],
                'serials' => $l->serial_id ? [['id' => $l->serial_id, 'serial' => SerialNumber::query()->whereKey($l->serial_id)->value('serial')]] : []];
        })->all();

        return ['shipment_id' => $s->id, 'shipment_uuid' => self::shipmentUuid($s), 'number' => $s->shipment_number, 'ship_date' => $s->ship_date?->format('Y-m-d'), 'status' => $s->status,
            'warehouse' => ['id' => $s->warehouse_id, 'name' => Warehouse::query()->whereKey($s->warehouse_id)->value('name')],
            'customer' => $customer ? ['id' => $customer->id, 'name' => $customer->name, 'external_id' => $this->customerExternal($customer->id)] : null,
            'ship_to' => $s->ship_to, 'carrier' => $s->carrier, 'carrier_service' => $s->carrier_service, 'tracking_number' => $s->tracking_number,
            'order_refs' => ['sales_order_id' => $order?->id, 'order_number' => $order?->order_number, 'source_invoice_id' => $request?->source_invoice_id,
                'source_invoice_number' => $request?->source_invoice_number ?? $order?->source_document_number, 'request_uuid' => $request?->request_uuid],
            'delivery_note_uuid' => $s->delivery_note_uuid, 'origin' => $this->origin($s, $hist), 'is_historical' => $hist, 'reversed' => (bool) $s->reversed_at, 'lines' => $lines];
    }

    private function itemExternal(int $itemId): ?string
    {
        $m = IntegrationOrganizationMapping::query()->whereIn('status', ['verified', 'verified_hold'])->first();
        $v = $m ? IntegrationMasterDataMapping::query()->where('organization_mapping_uuid', $m->mapping_uuid)->where('entity_type', 'item')
            ->where('solastock_record_id', (string) $itemId)->where('status', 'verified')->whereNull('conflict_code')->value('solabooks_record_id') : null;

        return $v === null ? null : (string) $v;
    }

    /**
     * "Delivery note" action of a posted shipment: a link to SolaCount's create-from-shipment page, offered only when the
     * organization is connected AND SolaCount has advertised delivery.v1 support. Real shipments only.
     */
    public static function createNoteLink(Shipment $s): ?array
    {
        if ($s->status !== 'posted' || $s->reversed_at || $s->delivery_note_uuid) {
            return null;
        }
        try {
            $mapping = IntegrationOrganizationMapping::query()->where('solastock_organization_id', $s->organization_id)
                ->whereIn('status', ['verified'])->where('activation_state', 'active')->first();
            $setting = \App\Models\Tenant\IntegrationSetting::query()->where('organization_id', $s->organization_id)->where('integration', 'solabooks')->first();
            if (! $mapping || $setting?->mode !== 'active' || (new DeliveryFinanceSupport)->stored($setting) === null) {
                return null;
            }
            $order = $s->sales_order_id ? SalesOrder::query()->find($s->sales_order_id) : null;
            if (self::isHistorical($s, $order)) {
                return null;
            }
            $base = rtrim((string) config('supplier_terms.finance_url'), '/');
            if ($base === '') {
                return null;
            }

            return ['url' => $base.'/'.ltrim((string) config('inventory.delivery_note_create_path', 'ar/delivery-notes/create-from-shipment'), '/')
                .'?'.http_build_query(['shipment_uuid' => self::shipmentUuid($s), 'shipment_id' => $s->id])];
        } catch (\Throwable) {
            return null;
        }
    }
}
