import {routeAccess} from '../services/uiAccess.mjs';
// Permission-aware navigation config. `perm` gates visibility against the
// current user's inventory permissions (from /meta). `icon` uses Font Awesome
// (fa-solid), matching the SolaCount (Finance) sidebar style. Order = sidebar order.

export const NAV = [
    { key: 'dashboard', label: 'Dashboard', path: '/dashboard', icon: 'fa-solid fa-gauge-high', perm: 'inventory.view_dashboard', group: 'Overview' },
    { key: 'items', label: 'Items', path: '/items', icon: 'fa-solid fa-boxes-stacked', perm: 'inventory.view_items', group: 'Catalog' },
    { key: 'warehouses', label: 'Warehouses', path: '/warehouses', icon: 'fa-solid fa-warehouse', perm: 'inventory.view_warehouses', group: 'Catalog' },
    { key: 'balances', label: 'Current Stock', path: '/balances', icon: 'fa-solid fa-layer-group', perm: 'inventory.view_stock', group: 'Stock' },
    { key: 'ledger', label: 'Stock Ledger', path: '/ledger', icon: 'fa-solid fa-book', perm: 'inventory.view_ledger', group: 'Stock' },
    { key: 'opening', label: 'Opening Stock', path: '/opening-stock', icon: 'fa-solid fa-box-open', perm: 'inventory.view_stock', group: 'Operations' },
    { key: 'adjustments', label: 'Adjustments', path: '/adjustments', icon: 'fa-solid fa-sliders', perm: 'inventory.view_stock', group: 'Operations' },
    { key: 'transfers', label: 'Transfers', path: '/transfers', icon: 'fa-solid fa-right-left', perm: 'inventory.view_stock', group: 'Operations' },
    { key: 'counts', label: 'Stock Counts', path: '/counts', icon: 'fa-solid fa-list-check', perm: 'inventory.view_stock', group: 'Operations' },
    { key: 'scanner', label: 'Scanner', path: '/scanner', icon: 'fa-solid fa-barcode', perm: 'inventory.view_stock', group: 'Operations' },
    { key: 'internal-consumptions', label: 'Internal Consumption', path: '/internal-consumptions', icon: 'fa-solid fa-people-carry-box', perm: 'inventory.consumption.view', group: 'Operations' },
    { key: 'suppliers', label: 'Suppliers', path: '/suppliers', icon: 'fa-solid fa-handshake', perm: 'inventory.view_items', group: 'Purchasing' },
    { key: 'purchase-orders', label: 'Purchase Orders', path: '/purchase-orders', icon: 'fa-solid fa-file-invoice', perm: 'inventory.view_stock', group: 'Purchasing' },
    { key: 'reorder-suggestions', label: 'Reorder Suggestions', path: '/purchase-orders/reorder-suggestions', icon: 'fa-solid fa-cart-arrow-down', perm: 'inventory.manage_purchase_orders', group: 'Purchasing' },
    { key: 'receiving-requests', label: 'Receiving Requests', path: '/receiving-requests', icon: 'fa-solid fa-clipboard-list', perm: 'inventory.receive_goods', group: 'Purchasing' },
    { key: 'goods-receipts', label: 'Goods Receipts', path: '/goods-receipts', icon: 'fa-solid fa-dolly', perm: 'inventory.view_stock', group: 'Purchasing' },
    { key: 'landed-costs', label: 'Landed Costs', path: '/landed-costs', icon: 'fa-solid fa-ship', perm: 'inventory.view_stock', group: 'Purchasing', availability: 'landed_costs' },
    { key: 'customers', label: 'Customers', path: '/customers', icon: 'fa-solid fa-address-book', perm: 'inventory.view_sales', group: 'Sales / Fulfillment' },
    { key: 'cash-fulfillment-requests', label: 'Cash sale dispatch', path: '/cash-fulfillment-requests', icon: 'fa-solid fa-cash-register', perm: 'inventory.view_sales', group: 'Sales / Fulfillment', feature: 'cashHandoff' },
    { key: 'fulfillment-requests', label: 'Fulfillment Requests', path: '/fulfillment-requests', icon: 'fa-solid fa-truck-ramp-box', perm: 'inventory.view_sales', group: 'Sales / Fulfillment' },
    { key: 'sales-orders', label: 'Sales Orders', path: '/sales-orders', icon: 'fa-solid fa-cart-shopping', perm: 'inventory.view_sales', group: 'Sales / Fulfillment' },
    { key: 'pick-lists', label: 'Picking', path: '/pick-lists', icon: 'fa-solid fa-hand', perm: 'inventory.view_sales', group: 'Sales / Fulfillment' },
    { key: 'packs', label: 'Packing', path: '/packs', icon: 'fa-solid fa-box-archive', perm: 'inventory.view_sales', group: 'Sales / Fulfillment' },
    { key: 'shipments', label: 'Shipments', path: '/shipments', icon: 'fa-solid fa-truck-fast', perm: 'inventory.view_sales', group: 'Sales / Fulfillment' },
    // Connected to SolaCount: opens SolaCount's list, which owns the notes. Not connected: SolaInv's own list.
    { key: 'delivery-notes', label: 'Delivery Notes', path: '/delivery-notes', icon: 'fa-solid fa-truck', perm: 'inventory.view_sales', group: 'Sales / Fulfillment', availability: 'delivery_notes' },
    { key: 'sales-returns', label: 'Sales Returns', path: '/sales-returns', icon: 'fa-solid fa-rotate-left', perm: 'inventory.view_sales', group: 'Sales / Fulfillment' },
    { key: 'traceability', label: 'Traceability', path: '/traceability', icon: 'fa-solid fa-magnifying-glass-location', perm: 'inventory.view_traceability', group: 'Traceability' },
    { key: 'lots', label: 'Lots / Batches', path: '/traceability/lots', icon: 'fa-solid fa-tags', perm: 'inventory.view_traceability', group: 'Traceability' },
    { key: 'serials', label: 'Serial Numbers', path: '/traceability/serials', icon: 'fa-solid fa-hashtag', perm: 'inventory.view_traceability', group: 'Traceability' },
    { key: 'recalls', label: 'Recalls', path: '/recalls', icon: 'fa-solid fa-triangle-exclamation', perm: 'inventory.view_traceability', group: 'Traceability' },
    { key: 'reports', label: 'Reports', path: '/reports', icon: 'fa-solid fa-chart-line', perm: 'inventory.view_reports', group: 'Insights' },
    { key: 'integration', label: 'SolaCount', path: '/integrations/solacount', icon: 'fa-solid fa-plug', perm: 'inventory.integration.view', group: 'Admin' },
    { key: 'team-access', label: 'Team access', path: '/team-access', icon: 'fa-solid fa-users-gear', perm: 'inventory.manage_settings', group: 'Admin' },
    { key: 'settings', label: 'Settings', path: '/settings', icon: 'fa-solid fa-gear', perm: 'inventory.manage_settings', group: 'Admin' },
];

// Section order and the icon each section shows in the collapsed rail.
export const NAV_GROUPS = [
    { key: 'Catalog', icon: 'fa-solid fa-book-open' },
    { key: 'Stock', icon: 'fa-solid fa-cubes' },
    { key: 'Operations', icon: 'fa-solid fa-arrows-rotate' },
    { key: 'Purchasing', icon: 'fa-solid fa-cart-flatbed' },
    { key: 'Sales / Fulfillment', icon: 'fa-solid fa-store' },
    { key: 'Traceability', icon: 'fa-solid fa-route' },
    { key: 'Insights', icon: 'fa-solid fa-chart-pie' },
    { key: 'Admin', icon: 'fa-solid fa-screwdriver-wrench' },
];

/** The most specific nav path that matches the location (detail pages light up their module). */
export function activeNavKey(items, pathname) {
    let best = null;
    for (const n of items) {
        const hit = pathname === n.path || (n.path !== '/dashboard' && pathname.startsWith(`${n.path}/`));
        if (hit && (!best || n.path.length > best.path.length)) best = n;
    }
    return best?.key ?? null;
}

export function visibleNav(permissions = [], meta = {}) {
    const set = new Set(permissions);
    // Capability-gated entries (cash sale dispatch) stay hidden until the server enables them.
    const features = (typeof window !== 'undefined' && window.SOLASTOCK_FEATURES) || {};
    // Plan/opt-out availability (landed costs): hidden only when /meta says it is unavailable,
    // except that an opted-out organization with existing documents keeps the entry (read-only history).
    const reachable = (a) => a?.available !== false || a?.read_only_history === true;
    return NAV.flatMap((n) => {
        if(n.feature && features[n.feature]!==true)return [];
        const read=routeAccess(n.path,meta),create=routeAccess(n.path,meta,'POST');
        // A plan denial is discoverable only after the API has verified the role.
        const locked=read.reason==='feature_not_in_plan'&&!read.allowed
            || read.allowed&&!create.allowed&&create.reason==='feature_not_in_plan';
        if(!locked&&(!read.allowed||(n.perm&&!set.has(n.perm))))return [];
        if(n.availability&&!reachable(meta?.[n.availability])&&!locked)return [];
        const href=meta?.[n.availability]?.url||null;
        return [{...n,href,planLocked:locked,canViewHistory:read.allowed}];
    });
}
