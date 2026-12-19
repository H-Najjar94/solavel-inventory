<?php

namespace App\Services\Integration;

use App\Models\Tenant\IntegrationMasterDataMapping;
use App\Models\Tenant\IntegrationOrganizationMapping;
use App\Models\Tenant\Item;
use App\Services\Catalog\FinanceReferenceDefaultsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Automatic connection of a company that already worked in SolaCount. Only for companies whose running commercial agreement says so
 * (Central decides, see integration_capabilities.existing_company_connection), and only when nothing has to be decided by a person:
 * SolaInv has no records of its own and SolaCount holds no stock, in quantity or value. Invoices, bills, journals and movements stay
 * as they are: nothing is copied, replayed or re-valued. SolaCount's items get an empty SolaInv counterpart so they can be used at once.
 */
final class ExistingCompanyConnection
{
    public const POLICY = 'finance_history_kept_no_replay';

    private const MAX_ITEMS = 1000;

    public function allowed(int $orgId, ?int $clientId = null): bool
    {
        $row = DB::connection((string) config('tenancy.central_connection', 'mysql'))->table('entitlement_state_snapshots')->where('organization_id', $orgId)->first();
        $state = $row ? json_decode((string) $row->state_payload, true) : null;

        return is_array($state) && ($clientId === null || (int) ($state['client_id'] ?? 0) === $clientId) && (int) ($state['organization_id'] ?? 0) === $orgId
            && data_get($state, 'integration_capabilities.existing_company_connection') === true;
    }

    /** Why this company cannot be connected as it is, or nothing. */
    public function assertSafe(int $financeId, int $orgId): void
    {
        PristineStockHistory::assertStockEmpty($orgId);
        $db = DB::connection('tenant');
        foreach (['stock_movements', 'inventory_stock_movements'] as $legacy) {
            if (Schema::connection('tenant')->hasTable($legacy) && Schema::connection('tenant')->hasColumn($legacy, 'organization_id')
                && $db->table($legacy)->where('organization_id', $financeId)->exists()) {
                throw new RuntimeException('existing_activity_requires_review:'.$legacy);
            }
        }
        if (! Schema::connection('tenant')->hasTable('inventory_items')) {
            return;
        }
        if ($db->table('inventory_items')->where('organization_id', $financeId)->where('qty_on_hand', '<>', 0)->exists()) {
            throw new RuntimeException('existing_activity_requires_review:stock_on_hand');
        }
        if (Schema::connection('tenant')->hasTable('inventory_movements')) {
            $signed = fn (string $column) => "SUM(CASE WHEN movement_type = 'IN' THEN {$column} WHEN movement_type = 'OUT' THEN -{$column} ELSE NULL END)";
            $open = $db->table('inventory_movements')->where('organization_id', $financeId)->groupBy('inventory_item_id')
                ->havingRaw($signed('quantity').' <> 0 OR '.$signed('total_cost')." <> 0 OR SUM(movement_type NOT IN ('IN','OUT')) > 0")
                ->select('inventory_item_id')->first();
            if ($open) {
                throw new RuntimeException('existing_activity_requires_review:stock_on_hand');
            }
        }
        if ($this->items($financeId)->count() > self::MAX_ITEMS) {
            throw new RuntimeException('existing_activity_requires_review:catalog_size');
        }
        if ($this->items($financeId)->whereNull('unit_id')->exists()) {
            throw new RuntimeException('existing_activity_requires_review:item_unit');
        }
    }

    /** Runs inside the connection transaction, after the standard units and categories were paired. */
    public function mapCatalog(IntegrationOrganizationMapping $mapping, int $actorId): int
    {
        $count = 0;
        foreach ($this->items((int) $mapping->finance_organization_id)->orderBy('id')->lockForUpdate()->get() as $books) {
            if ($this->mapped($mapping, 'item', $books->id) !== null) {
                continue;
            }
            $item = Item::query()->create([
                'organization_id' => $mapping->solastock_organization_id,
                'sku' => $this->sku($mapping, $books),
                'name' => $books->name,
                'item_type' => 'inventory',
                'tracking_type' => match (strtolower(trim((string) ($books->tracking_type ?? '')))) {
                    'lot', 'batch' => 'lot', 'serial' => 'serial', 'lot_serial', 'batch_serial' => 'lot_serial', default => 'none',
                },
                'costing_method' => match (strtolower(trim((string) ($books->valuation_method ?? '')))) {
                    'fifo' => 'fifo', 'standard' => 'standard', default => 'average',
                },
                'category_id' => $this->category($mapping, $books->category_id),
                'base_unit_id' => $this->unit($mapping, (int) $books->unit_id, $actorId),
                'purchase_price' => '0.0000', 'sales_price' => '0.0000', 'is_active' => true,
            ]);
            $this->pair($mapping, 'item', $item->id, $books->id, $actorId);
            $count++;
        }

        return $count;
    }

    private function items(int $financeId): \Illuminate\Database\Query\Builder
    {
        return DB::connection('tenant')->table('inventory_items')->where('organization_id', $financeId)->whereNull('deleted_at')->where('is_active', true)
            ->where(fn ($q) => $q->where('item_type', 'inventory')->orWhere(fn ($w) => $w->whereNull('item_type')->where('type', 'inventory')));
    }

    private function sku(IntegrationOrganizationMapping $mapping, object $books): string
    {
        $sku = trim((string) $books->sku);
        $own = 'FIN-'.$mapping->finance_organization_id.'-'.$books->id;

        return $sku === '' || Item::query()->where('organization_id', $mapping->solastock_organization_id)->where('sku', $sku)->exists() ? $own : $sku;
    }

    /** A category only groups items, so one without a clear counterpart is left empty. */
    private function category(IntegrationOrganizationMapping $mapping, mixed $booksId): ?int
    {
        return $booksId ? $this->mapped($mapping, 'category', $booksId) : null;
    }

    /** A unit carries meaning: it is paired exactly, or created under the same name and symbol. */
    private function unit(IntegrationOrganizationMapping $mapping, int $booksId, int $actorId): int
    {
        if ($known = $this->mapped($mapping, 'unit', $booksId)) {
            return $known;
        }
        $db = DB::connection('tenant');
        $source = $db->table('inventory_units')->where('id', $booksId)
            ->where(fn ($q) => $q->where('organization_id', $mapping->finance_organization_id)->orWhereNull('organization_id'))->whereNull('deleted_at')->first();
        $symbol = trim((string) ($source->symbol ?? ''));
        $code = mb_strtoupper($symbol !== '' ? $symbol : 'FIN-U-'.$booksId);
        if (! $source || trim((string) $source->name) === '' || $db->table('units')->where('organization_id', $mapping->solastock_organization_id)->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('code', $code)->orWhere('name', $source->name))->exists()) {
            throw new RuntimeException('existing_activity_requires_review:item_unit');
        }
        $kind = collect(FinanceReferenceDefaultsService::UNITS)->first(fn ($unit) => $unit[1] === $symbol)[2] ?? 'count';
        $id = (int) $db->table('units')->insertGetId(['organization_id' => $mapping->solastock_organization_id, 'code' => $code, 'name' => $source->name,
            'symbol' => $symbol !== '' ? $symbol : null, 'kind' => $kind, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->pair($mapping, 'unit', $id, $booksId, $actorId);

        return $id;
    }

    private function mapped(IntegrationOrganizationMapping $mapping, string $type, mixed $booksId): ?int
    {
        $id = IntegrationMasterDataMapping::query()->where('organization_mapping_uuid', $mapping->mapping_uuid)->where('entity_type', $type)
            ->where('solabooks_record_id', (string) $booksId)->where('status', 'verified')->value('solastock_record_id');

        return $id ? (int) $id : null;
    }

    private function pair(IntegrationOrganizationMapping $mapping, string $type, mixed $stockId, mixed $booksId, int $actorId): void
    {
        IntegrationMasterDataMapping::query()->create([
            'mapping_uuid' => (string) Str::uuid(), 'organization_mapping_uuid' => $mapping->mapping_uuid,
            'central_client_id' => $mapping->central_client_id, 'central_organization_id' => $mapping->central_organization_id,
            'finance_organization_id' => $mapping->finance_organization_id, 'solastock_organization_id' => $mapping->solastock_organization_id,
            'entity_type' => $type, 'solastock_record_id' => (string) $stockId, 'solabooks_record_id' => (string) $booksId,
            'status' => 'verified', 'contract_source_version' => DefaultStockConnection::VERSION, 'discovery_method' => 'existing_company_connection',
            'last_verified_at' => now(), 'created_by_user_id' => $actorId ?: null, 'updated_by_user_id' => $actorId ?: null,
        ]);
    }
}
