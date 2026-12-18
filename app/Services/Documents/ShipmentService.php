<?php

namespace App\Services\Documents;

use App\Models\Tenant\Reservation;
use App\Models\Tenant\Item;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\SalesOrderLine;
use App\Models\Tenant\SerialNumber;
use App\Models\Tenant\Shipment;
use App\Services\Catalog\UnitConversionResolver;
use App\Services\Integration\IntegrationOutboxService;
use App\Services\Integration\WorkflowValidationService;
use App\Services\Stock\StockLedgerService;
use App\Services\Stock\StockMovement;
use App\Services\Stock\StockReservationService;
use App\Services\Stock\Support\Decimal;
use App\Tenancy\OrganizationContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Shipment — the physical stock-OUT event of fulfillment. Posting:
 *   1. emits OUT ledger movements via StockLedgerService (COGS computed by engine)
 *   2. consumes the sales-order reservation (releases the hold; on_hand drops)
 *   3. rolls up sales-order shipped_qty/status
 *   4. records a shipment.posted outbox event (COGS hints; no journal entry)
 * Never writes stock tables directly; never creates invoices/accounting.
 */
class ShipmentService
{
    public function __construct(
        private OrganizationContext $context,
        private StockLedgerService $ledger,
        private StockReservationService $reservations,
        private IntegrationOutboxService $outbox,
        private WorkflowValidationService $workflowValidation,
        private UnitConversionResolver $conversions,
    ) {}

    private function conn(): string
    {
        return config('tenancy.tenant_connection', 'tenant');
    }

    private function postNamespace(Shipment $s): string
    {
        return 'shipment:'.$s->id.':post';
    }

    public function createDraft(array $attributes, array $lines): Shipment
    {
        $orgId = $this->context->idOrFail();

        return DB::connection($this->conn())->transaction(function () use ($attributes, $lines, $orgId) {
            $s = new Shipment(array_merge([
                'status' => 'draft', 'ship_date' => $attributes['ship_date'] ?? now()->toDateString(),
            ], $attributes));
            $s->organization_id = $orgId;
            $s->shipment_number = \App\Services\Documents\Support\DocumentNumber::unique($s->shipment_number, Shipment::class, 'shipment_number', $orgId, $this->conn());
            $s->save();
            $this->syncLines($s, $lines, $orgId);

            return $s->fresh('lines');
        });
    }

    /** Build a draft shipment from a sales order's outstanding (ordered − shipped). */
    public function fromSalesOrder(SalesOrder $so): array
    {
        $so->loadMissing(['lines.item', 'reservations']);

        return $so->lines->flatMap(function ($l) use ($so) {
            $remaining = Decimal::qty(Decimal::sub(Decimal::sub((string) $l->ordered_qty, (string) $l->shipped_qty), (string) ($l->cancelled_qty ?? '0')));
            $factor = (string) ($l->unit_conversion_factor ?: '1');
            $enteredRemaining = Decimal::qty(Decimal::div($remaining, $factor));
            $base = [
                'sales_order_line_id' => $l->id,
                'item_id' => $l->item_id,
                'warehouse_id' => $l->warehouse_id ?? $so->warehouse_id,
                'bin_id' => $l->bin_id,
                'entered_qty' => $enteredRemaining,
                'entered_unit_id' => $l->entered_unit_id,
                'base_unit_id' => $l->base_unit_id,
                'unit_conversion_id' => $l->unit_conversion_id,
                'unit_conversion_factor' => $factor,
                'unit_conversion_version' => $l->unit_conversion_version,
                'unit_conversion_hash' => $l->unit_conversion_hash,
                'unit_conversion_precision' => $l->unit_conversion_precision,
                'unit_conversion_rounding_mode' => $l->unit_conversion_rounding_mode,
            ];
            if ($l->item?->tracksSerials()) {
                return $so->reservations
                    ->where('item_id', $l->item_id)
                    ->where('warehouse_id', $l->warehouse_id ?? $so->warehouse_id)
                    ->where('status', 'active')
                    ->whereNotNull('serial_id')
                    ->take((int) $remaining)
                    ->map(fn ($reservation) => $base + [
                        'quantity' => '1.0000',
                        'lot_id' => $reservation->lot_id,
                        'serial_id' => $reservation->serial_id,
                    ]);
            }

            return [$base + ['quantity' => Decimal::lt($remaining, '0') ? '0.0000' : $enteredRemaining]];
        })->filter(fn ($l) => Decimal::gt((string) $l['quantity'], '0'))->values()->all();
    }

    public function updateDraft(Shipment $s, array $attributes, array $lines): Shipment
    {
        $orgId = $this->context->idOrFail();

        return DB::connection($this->conn())->transaction(function () use ($s, $attributes, $lines, $orgId) {
            $s = Shipment::query()->lockForUpdate()->findOrFail($s->id);
            if ($s->status !== 'draft') {
                throw new RuntimeException(__('inventory.errors.edit_draft_only', ['doc' => \App\Support\Msg::doc('shipment'), 'ref' => (string) $s->shipment_number, 'status' => \App\Support\Msg::status($s->status)]));
            }

            $s->fill(collect($attributes)->only([
                'shipment_number', 'sales_order_id', 'pack_id', 'ship_date', 'warehouse_id',
                'carrier', 'carrier_service', 'tracking_number', 'ship_to',
                'package_weight', 'package_length', 'package_width', 'package_height',
                'warranty_months', 'notes',
            ])->toArray());
            $s->save();
            $s->lines()->delete();
            $this->syncLines($s, $lines, $orgId);

            return $s->fresh('lines');
        });
    }

    private function validateReservedSerials(Shipment $shipment): void
    {
        if (! $shipment->sales_order_id) {
            return;
        }
        foreach ($shipment->lines->whereNotNull('serial_id') as $line) {
            $reserved = Reservation::query()
                ->where('source_type', 'sales_order')
                ->where('source_id', $shipment->sales_order_id)
                ->where('serial_id', $line->serial_id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->exists();
            if (! $reserved) {
                throw new RuntimeException(__('inventory.errors.serial_not_reserved_for_order', ['serial' => (string) (\App\Models\Tenant\SerialNumber::query()->whereKey($line->serial_id)->value('serial') ?: '#'.$line->serial_id)]));
            }
        }
    }

    /**
     * Post a shipment. $overrides may carry permission-gated trace overrides
     * resolved by the controller: ['allow_expired_lot' => bool, 'allow_quarantined_lot' => bool].
     */
    public function post(Shipment $s, array $overrides = []): Shipment
    {
        app(\App\Services\Integration\OperationalPartyReadiness::class)->ensure($s);

        $allowExpired = (bool) ($overrides['allow_expired_lot'] ?? false);
        $allowQuarantined = (bool) ($overrides['allow_quarantined_lot'] ?? false);

        return DB::connection($this->conn())->transaction(function () use ($s, $allowExpired, $allowQuarantined) {
            app(\App\Services\FinancialOrigins\OriginPhysicalService::class)->lockAndValidateDocument($s);
            $s = Shipment::query()->lockForUpdate()->with('lines')->findOrFail($s->id);
            if ($s->status === 'posted') {
                return $s; // idempotent
            }
            if ($s->status !== 'draft') {
                throw new RuntimeException(__('inventory.errors.post_not_allowed', ['doc' => \App\Support\Msg::doc('shipment'), 'ref' => (string) $s->shipment_number, 'status' => \App\Support\Msg::status($s->status)]));
            }

            foreach ($s->lines as $line) {
                $this->assertSingleWarehouse($s, $line->warehouse_id);
            }
            app(\App\Services\Sales\FulfillmentRequestService::class)->validateShipment($s);
            $this->assertOrderCapacity($s);
            $this->workflowValidation->assertOperationalDocumentReady($s, 'shipment.posted');
            $this->validateReservedSerials($s);

            // Release the SO reservation first so the OUT does not trip the
            // negative-stock check against still-reserved quantity.
            if ($s->sales_order_id) {
                $this->reservations->consumeForShipment($s);
            }

            $movements = [];
            foreach ($s->lines as $line) {
                if (! Decimal::gt((string) $line->quantity, '0')) {
                    continue;
                }
                $movements[] = new StockMovement(
                    direction: 'out',
                    itemId: (int) $line->item_id,
                    warehouseId: (int) $s->warehouse_id,
                    quantity: (string) $line->quantity,
                    sourceType: Shipment::class,
                    sourceId: (int) $s->id,
                    sourceLineId: (int) $line->id,
                    variantId: $line->variant_id ? (int) $line->variant_id : null,
                    binId: $line->bin_id ? (int) $line->bin_id : null,
                    lotId: $line->lot_id ? (int) $line->lot_id : null,
                    serialId: $line->serial_id ? (int) $line->serial_id : null,
                    movedAt: $s->ship_date?->toDateTimeString() ?? now()->toDateTimeString(),
                    allowExpiredLot: $allowExpired,
                    allowQuarantinedLot: $allowQuarantined,
                );
            }
            if ($movements === []) {
                throw new RuntimeException(__('inventory.stock.shipment_no_quantity'));
            }

            $this->ledger->post($movements, $this->postNamespace($s), [
                'action' => 'shipment.post', 'entity_type' => 'shipment',
                'entity_id' => $s->id, 'document_ref' => $s->shipment_number,
            ]);

            $this->registerSerialOwnership($s);
            $this->rollUpSalesOrder($s);

            $s->status = 'posted';
            $s->posted_at = now();
            $s->posted_by = auth()->id();
            $s->posted_guard_key = $this->postNamespace($s);
            if ($s->tracking_number) {
                $events = $s->tracking_events ?: [];
                $events[] = [
                    'status' => 'in_transit',
                    'message' => 'Shipment handed to carrier',
                    'occurred_at' => now()->toDateTimeString(),
                ];
                $s->tracking_status = 'in_transit';
                $s->tracking_events = $events;
            }
            $s->markSystemTransition()->save();

            $this->outbox->record('shipment.posted', $s, 'shipment', $s->shipment_number, (string) $s->ship_date);
            app(\App\Services\Sales\FulfillmentRequestService::class)->posted($s);
            app(\App\Services\Sales\ShipmentHandoffService::class)->record($s);

            return $s->fresh('lines');
        });
    }

    private function registerSerialOwnership(Shipment $s): void
    {
        $s->loadMissing('lines');
        $order = $s->sales_order_id ? SalesOrder::query()->with('customer')->find($s->sales_order_id) : null;
        $owner = $order?->customer?->name ?? $order?->customer_name;
        $months = (int) ($s->getAttribute('warranty_months') ?? 12);
        $warrantyUntil = $months > 0
            ? ($s->ship_date ? $s->ship_date->copy()->addMonths($months)->toDateString() : now()->addMonths($months)->toDateString())
            : null;

        foreach ($s->lines as $line) {
            if (! $line->serial_id) {
                continue;
            }
            $serial = SerialNumber::query()->lockForUpdate()->find($line->serial_id);
            if (! $serial) {
                continue;
            }
            $serial->shipment_id = $s->id;
            $serial->owner_ref = $owner;
            $serial->warranty_until = $warrantyUntil;
            $serial->save();
        }
    }

    /** Lock the parent before its lines so concurrent partial shipments cannot over-dispatch. */
    private function assertOrderCapacity(Shipment $shipment): void
    {
        if (! $shipment->sales_order_id) {
            return;
        }
        $order = SalesOrder::query()->where('organization_id', $shipment->organization_id)
            ->lockForUpdate()->findOrFail($shipment->sales_order_id);
        if ($order->status === 'cancelled') {
            throw new RuntimeException(__('inventory.sales_handoff.order_not_dispatchable'));
        }
        $sources = SalesOrderLine::query()->where('organization_id', $shipment->organization_id)
            ->where('sales_order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $quantities = [];
        foreach ($shipment->lines as $line) {
            $source = $sources->get($line->sales_order_line_id);
            if (! $source || (int) $source->item_id !== (int) $line->item_id) {
                throw new RuntimeException(__('inventory.sales_handoff.source_line_invalid'));
            }
            $quantities[$source->id] = Decimal::add($quantities[$source->id] ?? '0', (string) $line->quantity);
        }
        foreach ($quantities as $id => $quantity) {
            $source = $sources->get($id);
            if (Decimal::gt($quantity, Decimal::sub(Decimal::sub((string) $source->ordered_qty, (string) $source->shipped_qty), (string) ($source->cancelled_qty ?? '0')))) {
                throw new RuntimeException(__('inventory.sales_handoff.exceeds_remaining'));
            }
        }
    }

    private function rollUpSalesOrder(Shipment $s): void
    {
        if (! $s->sales_order_id) {
            return;
        }
        $so = SalesOrder::query()->with('lines')->find($s->sales_order_id);
        if (! $so) {
            return;
        }
        foreach ($s->lines as $line) {
            if (! $line->sales_order_line_id) {
                continue;
            }
            $soLine = $so->lines->firstWhere('id', $line->sales_order_line_id);
            if ($soLine) {
                $soLine->shipped_qty = Decimal::qty(Decimal::add((string) $soLine->shipped_qty, (string) $line->quantity));
                $soLine->save();
            }
        }
        // A remainder credited (cancelled) on the order is no longer owed: shipped >= ordered - cancelled.
        $allShipped = $so->lines->every(fn ($l) => Decimal::gte((string) $l->shipped_qty, Decimal::sub((string) $l->ordered_qty, (string) ($l->cancelled_qty ?? '0'))))
            && $so->lines->contains(fn ($l) => Decimal::gt((string) $l->shipped_qty, '0'));
        $anyShipped = $so->lines->contains(fn ($l) => Decimal::gt((string) $l->shipped_qty, '0'));
        $so->status = $allShipped ? 'shipped' : ($anyShipped ? 'partially_shipped' : $so->status);
        $so->save();
    }

    /** The OUT always uses the header warehouse, so a line naming another warehouse must be refused, not silently moved. */
    private function assertSingleWarehouse(Shipment $s, $lineWarehouseId, string $field = 'lines'): void
    {
        if ($lineWarehouseId !== null && $lineWarehouseId !== '' && (int) $lineWarehouseId !== (int) $s->warehouse_id) {
            throw \Illuminate\Validation\ValidationException::withMessages([$field => __('inventory.documents.shipment_line_warehouse_mismatch')]);
        }
    }

    private function syncLines(Shipment $s, array $lines, int $orgId): void
    {
        foreach ($lines as $line) {
            $this->assertSingleWarehouse($s, $line['warehouse_id'] ?? null);
            $sourceLine = ! empty($line['sales_order_line_id'])
                ? SalesOrderLine::query()->where('organization_id', $orgId)->where('sales_order_id', $s->sales_order_id)->where('item_id', (int) ($line['item_id'] ?? 0))->find((int) $line['sales_order_line_id'])
                : null;
            // Legacy manual entry may omit the reference: recover only an exact unique native line.
            if (empty($line['sales_order_line_id']) && $s->sales_order_id) {
                $unitId = $line['entered_unit_id'] ?? $line['unit_id'] ?? Item::query()->findOrFail((int) ($line['item_id'] ?? 0))->base_unit_id;
                $matches = SalesOrderLine::query()->where('organization_id', $orgId)
                    ->where('sales_order_id', $s->sales_order_id)->where('item_id', (int) ($line['item_id'] ?? 0))
                    ->when($unitId !== null, fn ($q) => $q->where('entered_unit_id', (int) $unitId), fn ($q) => $q->whereNull('entered_unit_id'))
                    ->where('variant_id', $line['variant_id'] ?? null)->limit(2)->get();
                if ($matches->count() !== 1) {
                    throw new RuntimeException(__('inventory.sales_handoff.source_line_invalid'));
                }
                $sourceLine = $matches->first();
                $line['sales_order_line_id'] = $sourceLine->id;
            }
            if (! empty($line['sales_order_line_id']) && ! $sourceLine) {
                throw new RuntimeException(__('inventory.errors.so_source_line_unavailable'));
            }
            $line = $sourceLine && $sourceLine->unit_conversion_version
                ? $this->conversions->normalizeLineFromSnapshot($line, 'quantity', $sourceLine)
                : $this->conversions->normalizeLine($line, 'quantity');
            $s->lines()->create([
                'organization_id' => $orgId,
                'sales_order_line_id' => $line['sales_order_line_id'] ?? null,
                'item_id' => $line['item_id'],
                'variant_id' => $line['variant_id'] ?? null,
                'warehouse_id' => $line['warehouse_id'] ?? $s->warehouse_id,
                'bin_id' => $line['bin_id'] ?? null,
                'quantity' => Decimal::qty((string) $line['quantity']),
                'entered_qty' => $line['entered_qty'],
                'entered_unit_id' => $line['entered_unit_id'],
                'base_unit_id' => $line['base_unit_id'],
                'unit_conversion_id' => $line['unit_conversion_id'],
                'unit_conversion_factor' => $line['unit_conversion_factor'],
                'unit_conversion_version' => $line['unit_conversion_version'],
                'unit_conversion_hash' => $line['unit_conversion_hash'],
                'unit_conversion_precision' => $line['unit_conversion_precision'],
                'unit_conversion_rounding_mode' => $line['unit_conversion_rounding_mode'],
                'lot_id' => $line['lot_id'] ?? null,
                'serial_id' => $line['serial_id'] ?? null,
            ]);
        }
    }
}
