<?php

namespace App\Services\Delivery;

use App\Models\Tenant\{DeliveryDispatchOperation, FulfillmentRequest, IntegrationSetting, Item, Reservation, SalesDocumentOutbox, SalesOrder, SalesReturn, Shipment, Unit, Warehouse};
use App\Services\Access\{InventoryPermissionService, WarehouseAccessService};
use App\Services\Documents\{SalesOrderService, SalesReturnService, ShipmentService};
use App\Services\Integration\SolaInvJournalContract;
use App\Services\Sales\FulfillmentRequestService;
use App\Services\Stock\{InsufficientStockException, StockReservationService};
use App\Services\Stock\Support\Decimal;
use App\Tenancy\OrganizationContext;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signed delivery.* actions for SolaCount delivery notes. One shipment per operation_uuid;
 * no money crosses this boundary; SolaCount's advertised support is stored and re-checked at execution.
 */
final class DeliveryDispatchService
{
    public function __construct(private DeliveryFinanceSupport $support) {}

    private function actor()
    {
        return request()->user();
    }

    private function allow(string $permission): void
    {
        $user = $this->actor();
        abort_unless($user && app(InventoryPermissionService::class)->can($user, $permission), 403, 'workspace_permission_required');
        abort_unless(app(\App\Services\Entitlements\InventoryCommercialEntitlementService::class)->checkPermission($permission)['allowed'] ?? false, 403, 'workspace_permission_required');
    }

    /** A capabilities call may carry SolaCount's own advertisement; it is stored (never required here). */
    public function capabilities(array $data = [], ?IntegrationSetting $setting = null): array
    {
        if (isset($data['finance_capabilities']) && DeliveryFinanceSupport::normalise($data['finance_capabilities']) !== null) {
            $this->support->assertAndStore($setting, $data['finance_capabilities']);
        }
        $user = $this->actor();
        $can = fn (string $p) => $user && app(InventoryPermissionService::class)->can($user, $p)
            && (app(\App\Services\Entitlements\InventoryCommercialEntitlementService::class)->checkPermission($p)['allowed'] ?? false);

        return ['delivery_notes' => 1, 'contract' => DeliveryFinanceSupport::CONTRACT, 'features' => DeliveryFinanceSupport::SERVER_FEATURES,
            'can_dispatch' => (bool) $can('inventory.manage_shipments'), 'can_reverse' => (bool) $can('inventory.manage_shipments'),
            'finance_supported' => $this->support->stored($setting) !== null,
            'can_view_financials' => $user ? app(InventoryPermissionService::class)->can($user, 'inventory.view_financials') : false];
    }

    private function validateDispatch(array $data): void
    {
        Validator::make($data, [
            'operation_uuid' => 'required|uuid', 'delivery_note_uuid' => 'required|uuid', 'delivery_note_number' => 'required|string|max:64',
            'note_revision' => 'nullable', 'warehouse_id' => 'required|integer|min:1', 'effective_date' => 'required|date_format:Y-m-d',
            'customer_id' => 'required|integer|min:1', 'source_request_uuid' => 'nullable|uuid',
            'ship_to' => 'nullable|array', 'carrier' => 'nullable|array', 'notes' => 'nullable|string|max:1000',
            'lines' => 'required|array|min:1', 'lines.*.delivery_note_line_uuid' => 'required|uuid|distinct',
            'lines.*.item_id' => 'required|integer|min:1', 'lines.*.request_line_id' => 'nullable|integer|min:1',
            'lines.*.entered_quantity' => 'required|numeric|gt:0', 'lines.*.entered_unit_id' => 'required|integer|min:1',
            'lines.*.base_quantity' => 'required|numeric|gt:0', 'lines.*.conversion_version' => 'nullable', 'lines.*.conversion_hash' => 'nullable|string',
            'lines.*.bin_id' => 'nullable|integer|min:1', 'lines.*.lot_id' => 'nullable|integer|min:1', 'lines.*.variant_id' => 'nullable|integer|min:1',
            'lines.*.lot_code' => 'nullable|string|max:191', 'lines.*.serial_codes' => 'nullable|array', 'lines.*.serial_codes.*' => 'string|max:191|distinct',
            'lines.*.serial_ids' => 'nullable|array', 'lines.*.serial_ids.*' => 'integer|min:1|distinct',
        ])->validate();
        // Money has no place in this contract: refuse it rather than ignore it.
        foreach (['price', 'unit_price', 'total', 'tax', 'discount', 'cost', 'amount'] as $key) {
            foreach ($data['lines'] as $i => $line) {
                if (array_key_exists($key, $line)) {
                    throw ValidationException::withMessages(["lines.$i.$key" => 'Money is not part of the delivery contract.']);
                }
            }
        }
    }

    private function hash(array $data): string
    {
        unset($data['finance_capabilities']);

        return SolaInvJournalContract::payloadHash($data);
    }

    public function dispatch(array $data, ?IntegrationSetting $setting): array
    {
        $this->allow('inventory.manage_shipments');
        $this->validateDispatch($data);
        $this->support->assertAndStore($setting, $data['finance_capabilities'] ?? null);
        $hash = $this->hash($data);
        $org = app(OrganizationContext::class)->idOrFail();
        $actor = (int) $this->actor()->getAuthIdentifier();
        $warehouse = Warehouse::query()->whereKey($data['warehouse_id'])->where('is_active', true)->firstOrFail();
        app(WarehouseAccessService::class)->assertAllowed((int) $warehouse->id);

        return $this->definitely($data, fn () => DB::connection('tenant')->transaction(function () use ($data, $hash, $org, $actor, $setting) {
            $existing = DeliveryDispatchOperation::query()->where('operation_uuid', $data['operation_uuid'])->lockForUpdate()->first();
            if ($existing) {
                abort_unless($existing->kind === 'dispatch' && hash_equals($existing->payload_hash, $hash), 409, 'delivery_idempotency_conflict');

                return $this->present($existing) + ['replayed' => true];
            }
            // Serialise per note: a second dispatch of the same note under another operation is refused.
            $active = DeliveryDispatchOperation::query()->where('delivery_note_uuid', $data['delivery_note_uuid'])->whereNotNull('active_note_key')->lockForUpdate()->first();
            abort_if($active, 409, 'delivery_already_dispatched');

            $data = $this->trackingIds($data);
            [$order, $orderLineIds, $reused] = $this->resolveOrder($data);
            $shipments = app(ShipmentService::class);
            $lines = $this->shipmentLines($data, $order, $orderLineIds);
            $draft = $shipments->createDraft([
                'shipment_number' => $data['delivery_note_number'], 'sales_order_id' => $order->id, 'warehouse_id' => $data['warehouse_id'],
                'ship_date' => $data['effective_date'], 'delivery_note_uuid' => $data['delivery_note_uuid'],
                'ship_to' => $data['ship_to'] ?? null, 'carrier' => $data['carrier']['carrier'] ?? null,
                'carrier_service' => $data['carrier']['service'] ?? null, 'tracking_number' => $data['carrier']['tracking_number'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $lines['rows']);
            $this->assertBaseQuantities($data, $draft);

            $lineMap = $this->lineMap($data, $draft, $lines['owners']);
            $op = DeliveryDispatchOperation::create([
                'organization_id' => $org, 'operation_uuid' => $data['operation_uuid'], 'kind' => 'dispatch',
                'delivery_note_uuid' => $data['delivery_note_uuid'], 'delivery_note_number' => $data['delivery_note_number'],
                'payload_hash' => $hash, 'actor_id' => $actor, 'status' => 'posted', 'sales_order_id' => $order->id,
                'shipment_id' => $draft->id, 'active_note_key' => $data['delivery_note_uuid'],
                'finance_contract' => $this->support->stored($setting) ?? DeliveryFinanceSupport::normalise($data['finance_capabilities']),
                'result' => ['line_map' => $lineMap, 'order_reused' => $reused],
            ]);
            $posted = $shipments->post($draft);          // stock OUT, caps, reservation rule, handoff event
            $result = $op->result;
            $result['uncovered_invoice_remainder'] = $this->uncovered($data);
            $op->update(['shipment_id' => $posted->id, 'result' => $result]);

            return $this->present($op->fresh());
        }, 3));
    }

    /**
     * A business refusal raised inside the transaction has rolled everything back, so it is answered as a refusal.
     * Only real server faults stay server errors: for those SolaCount must ask whether something was posted.
     */
    private function definitely(array $data, \Closure $work): array
    {
        try {
            return $work();
        } catch (InsufficientStockException $e) {
            $line = collect($data['lines'] ?? [])->search(fn ($l) => (int) ($l['item_id'] ?? 0) === $e->itemId);
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'delivery_insufficient_stock',
                'message' => $e->getMessage(), 'line' => $line === false ? null : $line + 1], 409));
        } catch (\RuntimeException $e) {
            if ($e::class !== \RuntimeException::class) {
                throw $e; // database faults and HTTP answers are subclasses with their own meaning
            }
            report($e);
            throw new HttpResponseException(response()->json(['success' => false, 'code' => 'delivery_refused', 'message' => $e->getMessage()], 409));
        }
    }

    /** SolaCount sends the codes a person typed. They are looked up for exactly this item; an unknown code refuses the line. */
    private function trackingIds(array $data): array
    {
        foreach ($data['lines'] as $i => $line) {
            if (empty($line['lot_id']) && ! empty($line['lot_code'])) {
                $data['lines'][$i]['lot_id'] = \App\Models\Tenant\Lot::query()->where('item_id', $line['item_id'])->where('lot_code', $line['lot_code'])->value('id')
                    ?? throw ValidationException::withMessages(["lines.$i.lot_id" => __('inventory.sales_handoff.tracking_required')]);
            }
            if (empty($line['serial_ids']) && ! empty($line['serial_codes'])) {
                $ids = \App\Models\Tenant\SerialNumber::query()->where('item_id', $line['item_id'])->whereIn('serial', $line['serial_codes'])->pluck('id')->map(fn ($id) => (int) $id)->all();
                if (count($ids) !== count($line['serial_codes'])) {
                    throw ValidationException::withMessages(["lines.$i.serial_ids" => __('inventory.sales_handoff.tracking_required')]);
                }
                $data['lines'][$i]['serial_ids'] = $ids;
            }
        }

        return $data;
    }

    /** @return array{0:SalesOrder,1:int[],2:bool} order, sales-order line id per note line index, reused? */
    private function resolveOrder(array $data): array
    {
        if (! empty($data['source_request_uuid'])) {
            $r = FulfillmentRequest::query()->with('lines')->where('request_uuid', $data['source_request_uuid'])->firstOrFail();
            abort_unless($r->sales_order_id && $r->approved_at && $r->approved_revision === $r->source_revision
                && in_array($r->status, ['pending', 'partial'], true) && (int) $r->warehouse_id === (int) $data['warehouse_id'], 409, __('inventory.sales_handoff.order_not_dispatchable'));
            $r = app(FulfillmentRequestService::class)->lockShipmentSource(new Shipment(['organization_id' => $r->organization_id, 'sales_order_id' => $r->sales_order_id, 'warehouse_id' => $r->warehouse_id]));
            $order = SalesOrder::query()->whereKey($r->sales_order_id)->lockForUpdate()->firstOrFail();
            $ids = [];
            foreach ($data['lines'] as $i => $line) {
                $source = $r->lines->first(fn ($l) => (int) $l->id === (int) ($line['request_line_id'] ?? 0));
                if (! $source || (int) $source->item_id !== (int) $line['item_id'] || (int) $source->entered_unit_id !== (int) $line['entered_unit_id']) {
                    throw ValidationException::withMessages(["lines.$i.request_line_id" => __('inventory.sales_handoff.source_line_invalid')]);
                }
                $ids[$i] = (int) $source->sales_order_line_id;
            }

            return [$order, $ids, true];
        }
        $sales = app(SalesOrderService::class);
        $order = $sales->createDraft([
            'warehouse_id' => $data['warehouse_id'], 'customer_id' => $data['customer_id'], 'order_date' => $data['effective_date'],
            // The order carries no money; the organization's base currency only satisfies the document-currency rule.
            'currency_code' => \App\Models\Tenant\IntegrationOrganizationMapping::query()->whereIn('status', ['verified', 'verified_hold'])->value('base_currency_code'),
            'source_app' => 'delivery_note', 'source_document_id' => $data['delivery_note_uuid'], 'source_document_number' => $data['delivery_note_number'],
            'notes' => 'Delivery note '.$data['delivery_note_number'],
        ], array_map(fn ($l) => [
            'item_id' => $l['item_id'], 'ordered_qty' => $l['entered_quantity'], 'entered_qty' => $l['entered_quantity'], 'entered_unit_id' => $l['entered_unit_id'],
            'variant_id' => $l['variant_id'] ?? null, 'unit_price' => '0', 'discount_rate' => '0', 'tax_rate' => '0',
        ], $data['lines']));
        $order = $sales->confirm($order);
        $order = SalesOrder::query()->with('lines')->whereKey($order->id)->lockForUpdate()->firstOrFail();

        return [$order, $order->lines->sortBy('id')->pluck('id')->map(fn ($i) => (int) $i)->values()->all(), false];
    }

    /** @return array{rows:array,owners:int[]} owners[i] = note line index for each shipment row */
    private function shipmentLines(array $data, SalesOrder $order, array $orderLineIds): array
    {
        $rows = [];
        $owners = [];
        $reserved = [];
        foreach ($data['lines'] as $i => $line) {
            $item = Item::query()->where('is_active', true)->findOrFail($line['item_id']);
            $base = ['sales_order_line_id' => $orderLineIds[$i], 'item_id' => $item->id, 'entered_unit_id' => $line['entered_unit_id'],
                'bin_id' => $line['bin_id'] ?? null, 'lot_id' => $line['lot_id'] ?? null, 'variant_id' => $line['variant_id'] ?? null];
            if ($item->tracksSerials()) {
                $serials = array_values(array_unique(array_map('intval', $line['serial_ids'] ?? [])));
                if ($serials === [] || Decimal::cmp(Decimal::qty((string) $line['base_quantity']), (string) count($serials)) !== 0) {
                    throw ValidationException::withMessages(["lines.$i.serial_ids" => __('inventory.sales_handoff.tracking_required')]);
                }
                foreach ($serials as $serialId) {
                    $own = Reservation::query()->where('source_type', 'sales_order')->where('source_id', $order->id)->where('serial_id', $serialId)->where('status', 'active')->exists();
                    if (! $own) {
                        app(StockReservationService::class)->reserveSerial((int) $item->id, (int) $data['warehouse_id'], $serialId, 'sales_order', (int) $order->id);
                    }
                    $serial = \App\Models\Tenant\SerialNumber::query()->findOrFail($serialId);
                    $rows[] = array_replace($base, ['quantity' => '1.000000', 'entered_qty' => '1.000000', 'serial_id' => $serialId, 'lot_id' => $serial->lot_id, 'bin_id' => $serial->bin_id, 'variant_id' => $serial->variant_id]);
                    $owners[] = $i;
                }
            } else {
                if ($item->tracksLots() && empty($line['lot_id'])) {
                    throw ValidationException::withMessages(["lines.$i.lot_id" => __('inventory.sales_handoff.tracking_required')]);
                }
                $rows[] = $base + ['quantity' => (string) $line['entered_quantity'], 'entered_qty' => (string) $line['entered_quantity']];
                $owners[] = $i;
            }
        }

        return ['rows' => $rows, 'owners' => $owners];
    }

    /** The note's base quantity must equal what SolaInv's own conversion produced (snapshot drift is refused). */
    private function assertBaseQuantities(array $data, Shipment $draft): void
    {
        $sum = [];
        foreach ($draft->lines as $l) {
            $sum[(int) $l->sales_order_line_id] = Decimal::add($sum[(int) $l->sales_order_line_id] ?? '0', (string) $l->quantity);
        }
        $expected = [];
        foreach ($data['lines'] as $line) {
            $expected[] = Decimal::qty((string) $line['base_quantity']);
        }
        // Compare in note order against shipment totals grouped per order line.
        $got = array_values($sum);
        foreach ($expected as $k => $q) {
            if (! isset($got[$k]) || Decimal::cmp(Decimal::qty($got[$k]), $q) !== 0) {
                throw ValidationException::withMessages(["lines.$k.base_quantity" => __('inventory.unit_conv.quantity_positive')]);
            }
        }
    }

    private function lineMap(array $data, Shipment $draft, array $owners): array
    {
        $map = [];
        foreach ($draft->lines->sortBy('id')->values() as $k => $line) {
            $note = $data['lines'][$owners[$k]];
            $map[] = ['delivery_note_line_uuid' => $note['delivery_note_line_uuid'], 'shipment_line_id' => (int) $line->id, 'item_id' => (int) $line->item_id,
                'base_quantity' => (string) $line->quantity, 'entered_quantity' => (string) $line->entered_qty];
        }

        return $map;
    }

    private function uncovered(array $data): array
    {
        if (empty($data['source_request_uuid'])) {
            return [];
        }
        $r = FulfillmentRequest::query()->with('lines')->where('request_uuid', $data['source_request_uuid'])->first();

        return $r ? $r->lines->map(fn ($l) => ['request_line_id' => (int) $l->id, 'remaining' => Decimal::sub(Decimal::sub((string) $l->requested_qty, (string) $l->fulfilled_qty), (string) ($l->cancelled_qty ?? '0'))])
            ->filter(fn ($x) => Decimal::gt($x['remaining'], '0'))->values()->all() : [];
    }

    public function status(array $data): array
    {
        $this->allow('inventory.view_sales');
        Validator::make($data, ['operation_uuid' => 'required|uuid'])->validate();
        $op = DeliveryDispatchOperation::query()->where('operation_uuid', $data['operation_uuid'])->first();
        abort_unless($op, 404, 'delivery_operation_unknown');

        return $this->present($op);
    }

    public function reverse(array $data, ?IntegrationSetting $setting): array
    {
        $this->allow('inventory.manage_shipments');
        Validator::make($data, [
            'operation_uuid' => 'required|uuid', 'reverses_operation_uuid' => 'nullable|uuid', 'delivery_note_uuid' => 'nullable|uuid',
            'reason' => 'required|string|min:3|max:500', 'effective_date' => 'nullable|date_format:Y-m-d',
        ])->validate();
        abort_if(empty($data['reverses_operation_uuid']) && empty($data['delivery_note_uuid']), 422, 'delivery_reversal_target_required');
        $this->support->assertAndStore($setting, $data['finance_capabilities'] ?? null);
        $hash = $this->hash($data);
        $actor = (int) $this->actor()->getAuthIdentifier();

        return $this->definitely($data, fn () => DB::connection('tenant')->transaction(function () use ($data, $hash, $actor) {
            $existing = DeliveryDispatchOperation::query()->where('operation_uuid', $data['operation_uuid'])->lockForUpdate()->first();
            if ($existing) {
                abort_unless($existing->kind === 'reverse' && hash_equals($existing->payload_hash, $hash), 409, 'delivery_idempotency_conflict');

                return $this->present($existing) + ['replayed' => true];
            }
            $target = DeliveryDispatchOperation::query()->where('kind', 'dispatch')
                ->when(! empty($data['reverses_operation_uuid']), fn ($q) => $q->where('operation_uuid', $data['reverses_operation_uuid']),
                    fn ($q) => $q->where('delivery_note_uuid', $data['delivery_note_uuid']))
                ->orderByDesc('id')->lockForUpdate()->first();
            abort_unless($target && $target->shipment_id, 404, 'delivery_operation_unknown');
            abort_unless($target->status === 'posted' && $target->active_note_key !== null, 409, 'delivery_already_reversed');
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($target->shipment_id);
            abort_if($shipment->reversed_at || $shipment->reversal_sales_return_id, 409, 'delivery_already_reversed');

            $returns = app(SalesReturnService::class);
            $reversal = $returns->createDraft([
                'return_number' => 'REV-'.$shipment->shipment_number, 'shipment_id' => $shipment->id, 'return_date' => $data['effective_date'] ?? now()->toDateString(),
                'reason' => $data['reason'],
            ], []);
            abort_unless($reversal->is_source_reversal, 409, 'delivery_already_reversed');
            $op = DeliveryDispatchOperation::create([
                'organization_id' => $target->organization_id, 'operation_uuid' => $data['operation_uuid'], 'kind' => 'reverse',
                'delivery_note_uuid' => $target->delivery_note_uuid, 'delivery_note_number' => $target->delivery_note_number, 'payload_hash' => $hash,
                'actor_id' => $actor, 'status' => 'reversed', 'sales_order_id' => $target->sales_order_id, 'shipment_id' => $shipment->id,
                'reversal_sales_return_id' => $reversal->id, 'reverses_operation_uuid' => $target->operation_uuid,
                'result' => ['reversal_uuid' => (string) Str::uuid()],
            ]);
            $returns->post($reversal);      // handoff sends sales.shipment.reversed, never the return event
            $target->update(['status' => 'reversed', 'active_note_key' => null]);

            return $this->present($op->fresh());
        }, 3));
    }

    public static function operationForShipment(int $shipmentId): ?DeliveryDispatchOperation
    {
        return DeliveryDispatchOperation::query()->where('kind', 'dispatch')->where('shipment_id', $shipmentId)->first();
    }

    public static function reversalForReturn(int $returnId): ?DeliveryDispatchOperation
    {
        return DeliveryDispatchOperation::query()->where('kind', 'reverse')->where('reversal_sales_return_id', $returnId)->first();
    }

    private function present(DeliveryDispatchOperation $op): array
    {
        $shipment = $op->shipment_id ? Shipment::query()->find($op->shipment_id) : null;
        $result = (array) $op->result;
        $out = ['operation_uuid' => $op->operation_uuid, 'status' => $op->status, 'kind' => $op->kind, 'delivery_note_uuid' => $op->delivery_note_uuid,
            'shipment_id' => $shipment?->id, 'shipment_uuid' => $shipment ? DeliveryShipmentReader::shipmentUuid($shipment) : null,
            'shipment_number' => $shipment?->shipment_number, 'shipment_date' => $shipment?->ship_date?->format('Y-m-d'), 'sales_order_id' => $op->sales_order_id];
        if ($op->kind === 'dispatch') {
            $out += ['order_reused' => (bool) ($result['order_reused'] ?? false), 'uncovered_invoice_remainder' => $result['uncovered_invoice_remainder'] ?? [], 'line_map' => $result['line_map'] ?? []];
        } else {
            $out += ['reversal_sales_return_id' => $op->reversal_sales_return_id, 'reversal_uuid' => $result['reversal_uuid'] ?? null, 'reverses_operation_uuid' => $op->reverses_operation_uuid];
        }
        $event = $shipment ? SalesDocumentOutbox::query()->where('event_type', $op->kind === 'dispatch' ? 'sales.shipment.confirmed' : 'sales.shipment.reversed')->where('payload->shipment->id', $shipment->id)->first() : null;
        $out['shipment_event'] = ['state' => $event?->status ?? 'none', 'delivery_linked' => $event && data_get($event->response, 'state') === 'delivery_linked'];

        return $out;
    }
}
