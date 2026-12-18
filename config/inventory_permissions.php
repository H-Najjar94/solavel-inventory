<?php

/*
|--------------------------------------------------------------------------
| SolaInv Inventory Permissions
|--------------------------------------------------------------------------
| Follows the Solavel permission naming convention (module.action). Applied to
| routes (middleware), policies, and UI navigation gating. Seeded into the
| permission store per organization by InventoryRolePermissionSeeder.
*/

return [
    'permissions' => [
        'inventory.consumption.view' => 'View internal consumption',
        'inventory.consumption.create' => 'Create internal consumption',
        'inventory.consumption.approve' => 'Approve internal consumption',
        'inventory.consumption.post' => 'Post internal consumption',
        'inventory.consumption.return' => 'Return internal consumption',
        'inventory.consumption.override_account' => 'Override account internal consumption',

        'inventory.receive_goods' => 'Receive approved purchase orders without changing valuation',
        'inventory.manage_purchase_orders' => 'Create and edit purchase orders in assigned warehouses',
        'inventory.approve_purchase_orders' => 'Approve and cancel purchase orders in assigned warehouses',
        'inventory.transfer_stock' => 'Transfer stock between assigned warehouses',
        'inventory.manage_warehouse_structure' => 'Manage zones and bins in assigned warehouses',
        'inventory.view_dashboard' => 'View the inventory dashboard',
        'inventory.view_items' => 'View items',
        'inventory.manage_items' => 'Create / edit / deactivate items',
        'inventory.view_warehouses' => 'View warehouses, zones, bins',
        'inventory.manage_warehouses' => 'Create / edit warehouses, zones, bins',
        'inventory.view_stock' => 'View stock balances',
        'inventory.manage_opening_stock' => 'Create / post / reverse opening stock',
        'inventory.manage_adjustments' => 'Create / post / reverse stock adjustments',
        // Q12.6: not in any default role bundle -> owner / SolaInv Administrator only unless granted in a custom role.
        'inventory.adjustments.write_off_inactive' => 'Approve and post write-offs of remaining stock of inactive items',
        'inventory.view_ledger' => 'View the stock ledger',
        'inventory.view_reports' => 'View inventory reports',
        'inventory.export_reports' => 'Export inventory reports',
        'inventory.view_settings' => 'View inventory settings',
        'inventory.manage_settings' => 'Manage inventory settings',
        'inventory.integration.view' => 'View SolaCount integration status & events',
        'inventory.integration.setup' => 'Prepare reviewed SolaCount connection decisions',
        'inventory.integration.connection_manage' => 'Manage and approve an organization connection',
        'inventory.integration.manage' => 'Manage integration mappings & settings',
        'inventory.integration.accounting_review' => 'Review connection accounting-role draft decisions',
        'inventory.integration.retry' => 'Retry / ignore integration events',
        'inventory.integration.export_events' => 'Export integration events',

        // ── Sales fulfillment ──
        'inventory.view_sales' => 'View sales orders & fulfillment',
        // Prices, costs and values. Granted by default to every role that sees money today;
        // removing it masks money in orders, shipments, returns, items and reports.
        'inventory.view_financials' => 'View prices, costs and values',
        'inventory.manage_sales_orders' => 'Create / edit / confirm / cancel sales orders',
        'inventory.manage_reservations' => 'Reserve / release stock for sales orders',
        'inventory.manage_picking' => 'Create pick lists & record picks',
        'inventory.manage_packing' => 'Create packs & record packing',
        'inventory.manage_shipments' => 'Create & post shipments (stock OUT)',
        'inventory.manage_returns' => 'Create & post sales returns (stock IN)',

        // ── Traceability & recall ──
        'inventory.view_traceability' => 'View lots, serials, expiry & traceability',
        'inventory.manage_lots' => 'Create / edit lots & lot status',
        'inventory.manage_serials' => 'Create / edit serials & serial status',
        'inventory.manage_recalls' => 'Create / activate / close recall cases',
        'inventory.override_quarantine' => 'Ship quarantined / recalled lots (override)',
        'inventory.override_expired_lot' => 'Ship expired lots (override)',
        'inventory.override_supplier_terms' => 'Order from a supplier blocked for an item (override)',
    ],

    // Default role → permission bundles (seeded per org).
    'roles' => [
        'inventory_admin' => '*', // all permissions
        'inventory_manager' => [
            'inventory.view_dashboard', 'inventory.view_items', 'inventory.manage_items',
            'inventory.view_warehouses', 'inventory.manage_warehouses', 'inventory.view_stock',
            'inventory.manage_opening_stock', 'inventory.manage_adjustments',
            'inventory.consumption.view','inventory.consumption.create','inventory.consumption.approve','inventory.consumption.post','inventory.consumption.return',
            'inventory.manage_purchase_orders', 'inventory.approve_purchase_orders',
            'inventory.view_ledger', 'inventory.view_reports', 'inventory.export_reports',
            'inventory.view_settings',
            'inventory.integration.view',
            'inventory.view_sales', 'inventory.manage_sales_orders', 'inventory.manage_reservations',
            'inventory.manage_picking', 'inventory.manage_packing',
            'inventory.manage_shipments', 'inventory.manage_returns',
            'inventory.view_traceability', 'inventory.manage_lots', 'inventory.manage_serials',
            'inventory.manage_recalls', 'inventory.override_quarantine', 'inventory.override_expired_lot',
            'inventory.override_supplier_terms', 'inventory.view_financials',
        ],
        'inventory_viewer' => [
            'inventory.view_dashboard', 'inventory.view_items', 'inventory.view_warehouses',
            'inventory.view_stock', 'inventory.view_ledger', 'inventory.view_reports',
            'inventory.view_settings', 'inventory.view_sales', 'inventory.view_traceability','inventory.consumption.view', 'inventory.view_financials',
        ],
        'inventory_accountant' => [
            'inventory.consumption.view',
            'inventory.view_dashboard', 'inventory.view_items', 'inventory.view_stock',
            'inventory.view_ledger', 'inventory.view_reports', 'inventory.view_settings',
            'inventory.integration.view', 'inventory.integration.accounting_review', 'inventory.view_financials',
        ],
    ],
];
