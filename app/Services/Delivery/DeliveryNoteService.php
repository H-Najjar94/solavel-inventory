<?php

namespace App\Services\Delivery;

use App\Models\Tenant\{DeliveryNote, IntegrationOrganizationMapping, Shipment};
use App\Services\Access\InventoryPermissionService;
use App\Support\MoneyVisibility;
use App\Tenancy\OrganizationContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SolaInv's own delivery note (organizations without SolaCount). One note per posted shipment, own number,
 * content frozen at issue, never any price or cost. When SolaCount is connected it owns the document: refused here.
 */
final class DeliveryNoteService
{
    /** Money keys must never reach the frozen content; checked on the built array (fail closed). */
    private const FORBIDDEN = ['price', 'cost', 'amount', 'total', 'tax', 'discount', 'value', 'rate'];

    public static function enabled(): bool
    {
        return (bool) config('inventory.delivery_note_standalone', false);
    }

    public static function financeConnected(): bool
    {
        // One client can run several organizations; only this one's own SolaCount connection counts.
        return IntegrationOrganizationMapping::query()->where('solastock_organization_id', app(OrganizationContext::class)->idOrFail())
            ->whereIn('status', ['verified', 'verified_hold'])->exists();
    }

    /** Whether the shipment screen offers the SolaInv note: feature on, no SolaCount, real posted shipment. */
    public static function offer(Shipment $s): ?array
    {
        if (! self::enabled() || self::financeConnected() || $s->status !== 'posted' || $s->reversed_at || $s->delivery_note_uuid) {
            return null;
        }
        $order = $s->sales_order_id ? \App\Models\Tenant\SalesOrder::query()->find($s->sales_order_id) : null;
        if (DeliveryShipmentReader::isHistorical($s, $order)) {
            return null;
        }
        $note = DeliveryNote::query()->where('shipment_id', $s->id)->orderByDesc('id')->first(); // latest: active, or the cancelled one awaiting a replacement
        $self = new self;

        return ['note' => $note ? $self->present($note) : null, 'can_issue' => ! $note || $note->status === 'cancelled'];
    }

    private function allow(string $permission): void
    {
        $user = request()->user();
        abort_unless($user && app(InventoryPermissionService::class)->can($user, $permission), 403, 'delivery_note_permission_required');
    }

    private function gate(): void
    {
        abort_unless(self::enabled(), 404, 'delivery_note_unavailable');
        abort_if(self::financeConnected(), 409, 'delivery_note_owned_by_solacount');
    }

    /** DLN-00001 (five digits). Runs inside the issue transaction; the tail row lock serializes concurrent issues. */
    private function nextNumber(int $org): string
    {
        $latest = DeliveryNote::query()->where('organization_id', $org)->where('number', 'like', 'DLN-%')->orderByDesc('id')->lockForUpdate()->value('number');
        $seq = $latest && preg_match('/(\d+)$/', (string) $latest, $m) ? (int) $m[1] + 1 : 1;

        return sprintf('DLN-%05d', $seq);
    }

    public function issue(int $shipmentId): array
    {
        $this->gate();
        $this->allow('inventory.manage_shipments');
        $org = app(OrganizationContext::class)->idOrFail();
        $actor = (int) request()->user()->id;

        try {
            return DB::connection('tenant')->transaction(function () use ($shipmentId, $org, $actor) {
                $shipment = Shipment::query()->lockForUpdate()->findOrFail($shipmentId);
                if ($existing = DeliveryNote::query()->where('live_key', $shipment->id)->first()) {
                    return ['note' => $existing, 'replayed' => true];
                }
                abort_unless($shipment->status === 'posted' && ! $shipment->reversed_at, 422, 'delivery_note_shipment_not_deliverable');
                abort_if($shipment->delivery_note_uuid, 409, 'delivery_note_owned_by_solacount');
                $facts = app(DeliveryShipmentReader::class)->show(['shipment_id' => $shipment->id]);
                abort_if($facts['is_historical'], 422, 'delivery_note_shipment_not_deliverable');
                $content = $this->content($facts);
                $note = DeliveryNote::create([
                    'uuid' => (string) Str::uuid(), 'owning_app' => 'solainv',
                    'number' => $this->nextNumber($org),
                    'shipment_id' => $shipment->id, 'live_key' => $shipment->id, 'note_date' => $shipment->ship_date, 'status' => 'issued',
                    'content' => $content, 'issued_by' => $actor, 'issued_at' => now(),
                ]);
                DeliveryNote::query()->where('shipment_id', $shipment->id)->where('status', 'cancelled')->whereNull('replaced_by_id')->update(['replaced_by_id' => $note->id]);

                return ['note' => $note, 'replayed' => false];
            });
        } catch (QueryException $e) {
            // Unique-index backstop: a concurrent session issued the same shipment first.
            $existing = DeliveryNote::query()->where('live_key', $shipmentId)->first();
            if ($existing) {
                return ['note' => $existing, 'replayed' => true];
            }
            throw $e;
        }
    }

    /** Frozen, price-free content built from the posted shipment's facts. */
    public function content(array $facts): array
    {
        $content = [
            'shipment_number' => $facts['number'], 'ship_date' => $facts['ship_date'], 'warehouse' => $facts['warehouse']['name'] ?? null,
            'customer' => $facts['customer']['name'] ?? null, 'ship_to' => $facts['ship_to'],
            'order_number' => $facts['order_refs']['order_number'] ?? null,
            'carrier' => $facts['carrier'], 'tracking_number' => $facts['tracking_number'],
            'lines' => array_map(fn ($l) => ['code' => $l['code'], 'name' => $l['name'], 'unit' => $l['unit']['code'] ?? null, 'unit_name' => $l['unit']['name'] ?? null,
                'quantity' => $l['quantity'], 'lots' => array_column($l['lots'], 'code'), 'serials' => array_column($l['serials'], 'serial')], $facts['lines']),
        ];
        $this->assertPriceFree($content);

        return $content;
    }

    private function assertPriceFree(array $data): void
    {
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                foreach (self::FORBIDDEN as $needle) {
                    abort_if(str_contains(strtolower($key), $needle), 500, 'delivery_note_money_refused');
                }
            }
            if (is_array($value)) {
                $this->assertPriceFree($value);
            }
        }
    }

    public function find(int $id): DeliveryNote
    {
        $this->allow('inventory.view_sales');

        return DeliveryNote::query()->findOrFail($id);
    }

    /** SolaInv's own notes, newest first, limited to the warehouses this person works in. */
    public function list(int $perPage): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $this->gate();
        $this->allow('inventory.view_sales');
        $warehouses = app(\App\Services\Access\WarehouseAccessService::class);
        $shipments = $warehouses->scope(Shipment::query()->select('id'));
        if (($allowed = $warehouses->allowedIds()) !== null) {
            $shipments->whereDoesntHave('lines', fn ($lines) => $lines->whereNotNull('warehouse_id')->whereNotIn('warehouse_id', $allowed));
        }

        return DeliveryNote::query()->whereIn('shipment_id', $shipments)->orderByDesc('id')->paginate($perPage)->withQueryString()
            ->through(fn (DeliveryNote $n) => ['id' => $n->id, 'number' => $n->number, 'note_date' => $n->note_date?->format('Y-m-d'), 'shipment_id' => $n->shipment_id,
                'shipment_number' => $n->content['shipment_number'] ?? null, 'customer' => $n->content['customer'] ?? null,
                'status' => $n->status === 'issued' && $n->received_at ? 'received' : $n->status]);
    }

    /**
     * Where the Delivery Notes menu entry leads. With an active SolaCount connection SolaCount owns the notes, so the entry
     * opens its list for this organization; without a connection it opens SolaInv's own list. Never both.
     *
     * @return array{available: bool, url: ?string}
     */
    public static function menu(int $organizationId, int $centralUserId): array
    {
        if (! self::financeConnected()) {
            return ['available' => self::enabled(), 'url' => null];
        }
        $active = IntegrationOrganizationMapping::query()->where('solastock_organization_id', $organizationId)
            ->where('status', 'verified')->where('activation_state', 'active')->exists();
        $url = $active ? app(\App\Services\Access\OtherAppsMenu::class)->openUrl('finance', $centralUserId, $organizationId, '/ar/delivery-notes?nav=inventory') : null;

        return ['available' => $url !== null, 'url' => $url];
    }

    public function receipt(int $id, array $data): DeliveryNote
    {
        $this->allow('inventory.manage_shipments');

        return DB::connection('tenant')->transaction(function () use ($id, $data) {
            $note = DeliveryNote::query()->lockForUpdate()->findOrFail($id);
            abort_unless($note->status === 'issued', 409, 'delivery_note_cancelled');
            $note->forceFill(['receiver_name' => $data['receiver_name'], 'receiver_mobile' => $data['receiver_mobile'] ?? null,
                'received_at' => $data['received_at'], 'exceptions' => $data['exceptions'] ?? null])->save();

            return $note;
        });
    }

    public function cancel(int $id, string $reason): DeliveryNote
    {
        $this->allow('inventory.manage_shipments');

        return DB::connection('tenant')->transaction(function () use ($id, $reason) {
            $note = DeliveryNote::query()->lockForUpdate()->findOrFail($id);
            abort_unless($note->status === 'issued', 409, 'delivery_note_cancelled');
            abort_if($note->received_at, 409, 'delivery_note_already_received');
            $note->forceFill(['status' => 'cancelled', 'cancel_reason' => $reason, 'live_key' => null, 'cancelled_by' => (int) request()->user()->id, 'cancelled_at' => now()])->save();

            return $note;
        });
    }

    /** What a person without inventory.view_financials may see: the note never holds money, so this is the identity. */
    public function present(DeliveryNote $n): array
    {
        return MoneyVisibility::strip(['id' => $n->id, 'uuid' => $n->uuid, 'number' => $n->number, 'status' => $n->status, 'shipment_id' => $n->shipment_id,
            'note_date' => $n->note_date?->format('Y-m-d'), 'content' => $n->content, 'receiver_name' => $n->receiver_name, 'receiver_mobile' => $n->receiver_mobile,
            'received_at' => $n->received_at?->format('Y-m-d'), 'exceptions' => $n->exceptions, 'cancel_reason' => $n->cancel_reason, 'replaced_by_id' => $n->replaced_by_id,
            'replaced_by_number' => $n->replaced_by_id ? DeliveryNote::query()->whereKey($n->replaced_by_id)->value('number') : null,
            'can_receive' => $n->status === 'issued' && ! $n->received_at, 'can_cancel' => $n->status === 'issued' && ! $n->received_at,
            'print_url' => url('/delivery-notes/'.$n->id.'/print')]);
    }
}
