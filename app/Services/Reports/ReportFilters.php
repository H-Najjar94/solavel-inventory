<?php

namespace App\Services\Reports;

use App\Models\Tenant\InventorySetting;
use Illuminate\Http\Request;

/**
 * Normalized report filter bag. Built from the request query so both the screen
 * and the export endpoint apply identical filters.
 */
final class ReportFilters
{
    public function __construct(
        public readonly ?int $itemId = null,
        public readonly ?int $warehouseId = null,
        public readonly ?int $binId = null,
        public readonly ?int $categoryId = null,
        public readonly ?int $supplierId = null,
        public readonly ?string $status = null,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly ?string $asAt = null,
        public readonly ?string $currency = null,
        public readonly int $days = 90,
        public readonly int $limit = 1000,
    ) {}

    /** Same filters with another row ceiling (exports lift the preview ceiling). */
    public function withLimit(int $limit): self
    {
        return new self($this->itemId, $this->warehouseId, $this->binId, $this->categoryId, $this->supplierId, $this->status,
            $this->from, $this->to, $this->asAt, $this->currency, $this->days, max(1, $limit));
    }

    public static function fromRequest(Request $r): self
    {
        $r->validate([
            'item_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'bin_id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'days' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:5000'],
        ]);

        return new self(
            itemId: $r->filled('item_id') ? (int) $r->query('item_id') : null,
            warehouseId: $r->filled('warehouse_id') ? (int) $r->query('warehouse_id') : null,
            binId: $r->filled('bin_id') ? (int) $r->query('bin_id') : null,
            categoryId: $r->filled('category_id') ? (int) $r->query('category_id') : null,
            supplierId: $r->filled('supplier_id') ? (int) $r->query('supplier_id') : null,
            status: $r->query('status') ?: null,
            from: $r->query('from') ?: null,
            to: $r->query('to') ?: null,
            asAt: $r->query('as_at') ?: null,
            currency: $r->query('currency') ? strtoupper((string) $r->query('currency')) : null,
            days: (int) $r->query('days', self::defaultExpiryDays()),
            limit: min((int) $r->query('limit', 1000), 5000),
        );
    }

    public static function fromArray(array $filters): self
    {
        return new self(
            itemId: isset($filters['item_id']) && $filters['item_id'] !== '' ? (int) $filters['item_id'] : null,
            warehouseId: isset($filters['warehouse_id']) && $filters['warehouse_id'] !== '' ? (int) $filters['warehouse_id'] : null,
            binId: isset($filters['bin_id']) && $filters['bin_id'] !== '' ? (int) $filters['bin_id'] : null,
            categoryId: isset($filters['category_id']) && $filters['category_id'] !== '' ? (int) $filters['category_id'] : null,
            supplierId: isset($filters['supplier_id']) && $filters['supplier_id'] !== '' ? (int) $filters['supplier_id'] : null,
            status: $filters['status'] ?? null,
            from: $filters['from'] ?? null,
            to: $filters['to'] ?? null,
            asAt: $filters['as_at'] ?? null,
            currency: isset($filters['currency']) ? strtoupper((string) $filters['currency']) : null,
            days: (int) ($filters['days'] ?? self::defaultExpiryDays()),
            limit: min((int) ($filters['limit'] ?? 1000), 5000),
        );
    }

    private static function defaultExpiryDays(): int
    {
        return InventorySetting::expiryWarningDays();
    }

    public function toArray(): array
    {
        return array_filter([
            'item_id' => $this->itemId, 'warehouse_id' => $this->warehouseId, 'bin_id' => $this->binId,
            'category_id' => $this->categoryId, 'supplier_id' => $this->supplierId, 'status' => $this->status,
            'from' => $this->from, 'to' => $this->to, 'as_at' => $this->asAt, 'currency' => $this->currency, 'days' => $this->days,
        ], fn ($v) => $v !== null);
    }
}
