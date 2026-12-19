<?php

namespace App\Support;

use App\Services\Access\InventoryPermissionService;

/**
 * inventory.view_financials: without it prices, costs and values are removed from
 * sales order, shipment, return, item and report payloads and exports. Whoever sees money today keeps
 * it by default (additive role migration), so removing the permission is what hides money.
 */
final class MoneyVisibility
{
    public const PERMISSION = 'inventory.view_financials';

    /** Keys that always carry a price, cost, value or tax amount. */
    private const KEYS = [
        'unit_price', 'sales_price', 'purchase_price', 'unit_cost', 'unit_cost_snapshot', 'average_cost', 'standard_cost', 'total_cost',
        'total_value', 'converted_total_value', 'value_currency', 'balance_value_after', 'total_increase_value', 'total_decrease_value',
        'receipt_value', 'remaining_base_value', 'line_total', 'subtotal', 'base_subtotal', 'discount_rate', 'discount_amount', 'discount_total',
        'discount_percent', 'tax_amount', 'tax_total', 'tax_rate', 'base_tax', 'base_total', 'transaction_subtotal', 'transaction_tax',
        'transaction_total', 'total_amount', 'total_base_amount', 'rate_amount', 'actual_return_cost_base', 'inventory_base_amount',
        'price_difference', 'source_unit_price', 'destination_unit_price', 'line_discount_allocated', 'document_discount_allocated',
    ];

    public static function canSee(?object $user = null): bool
    {
        $user ??= request()->user();
        if (! $user) {
            return false;
        }

        return app(InventoryPermissionService::class)->can($user, self::PERMISSION);
    }

    /** Remove money keys recursively. An order's own `total` goes with its `subtotal`. */
    public static function strip(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }
        $dropTotal = array_key_exists('subtotal', $data) || array_key_exists('tax_total', $data);
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && (in_array($key, self::KEYS, true) || ($dropTotal && $key === 'total'))) {
                continue;
            }
            $out[$key] = is_array($value) ? self::strip($value) : $value;
        }

        return $out;
    }

    /** Report columns that are money, including bare `total` and `value`. */
    public static function reportMoneyKey(string $key): bool
    {
        return in_array($key, array_merge(self::KEYS, ['total', 'value']), true);
    }

    /** Remove money columns, row cells and summary entries from a report result (JSON and exports). */
    public static function stripReport(array $report): array
    {
        if (self::canSee()) {
            return $report;
        }
        $report['columns'] = array_values(array_filter($report['columns'] ?? [], fn ($c) => ! self::reportMoneyKey((string) $c)));
        foreach (['column_labels', 'summary_labels', 'summary'] as $bag) {
            if (isset($report[$bag]) && is_array($report[$bag])) {
                $report[$bag] = array_filter($report[$bag], fn ($v, $k) => ! self::reportMoneyKey((string) $k), ARRAY_FILTER_USE_BOTH);
            }
        }
        $rows = [];
        foreach ($report['rows'] ?? [] as $row) {
            $arr = is_array($row) ? $row : (array) $row;
            $rows[] = array_filter($arr, fn ($v, $k) => ! self::reportMoneyKey((string) $k), ARRAY_FILTER_USE_BOTH);
        }
        $report['rows'] = $rows;

        return $report;
    }
}
