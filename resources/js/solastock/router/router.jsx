import React from 'react';
import { createBrowserRouter, Navigate } from 'react-router-dom';
import AppShell from '../layouts/AppShell.jsx';
import { reportPageView } from '../utils/reportPageView.js';
import { EmptyState, Skeleton } from '../components/ui.jsx';
import { useCan, useMeta } from '../stores/meta.jsx';
import DashboardPage from '../pages/DashboardPage.jsx';
import PlanAccessPage from '../pages/PlanAccessPage.jsx';
import ItemsPage from '../pages/ItemsPage.jsx';
import ItemDetailPage from '../pages/ItemDetailPage.jsx';
import ItemFormPage from '../pages/ItemFormPage.jsx';
import WarehousesPage from '../pages/WarehousesPage.jsx';
import WarehouseFormPage from '../pages/WarehouseFormPage.jsx';
import WarehouseDetailPage from '../pages/WarehouseDetailPage.jsx';
import SuppliersPage from '../pages/SuppliersPage.jsx';
import SupplierFormPage from '../pages/SupplierFormPage.jsx';
import SupplierDetailPage from '../pages/SupplierDetailPage.jsx';
import BalancesPage from '../pages/BalancesPage.jsx';
import OpeningStockPage from '../pages/OpeningStockPage.jsx';
import OpeningStockFormPage from '../pages/OpeningStockFormPage.jsx';
import OpeningStockDetailPage from '../pages/OpeningStockDetailPage.jsx';
import AdjustmentsPage from '../pages/AdjustmentsPage.jsx';
import AdjustmentFormPage from '../pages/AdjustmentFormPage.jsx';
import AdjustmentDetailPage from '../pages/AdjustmentDetailPage.jsx';
import LedgerPage from '../pages/LedgerPage.jsx';
import PurchaseOrdersPage from '../pages/PurchaseOrdersPage.jsx';
import PurchaseOrderFormPage from '../pages/PurchaseOrderFormPage.jsx';
import ReorderSuggestionsPage from '../pages/ReorderSuggestionsPage.jsx';
import PurchaseOrderDetailPage from '../pages/PurchaseOrderDetailPage.jsx';
import ReceivingRequestsPage from '../pages/ReceivingRequestsPage.jsx';
import GoodsReceiptsPage from '../pages/GoodsReceiptsPage.jsx';
import GoodsReceiptFormPage from '../pages/GoodsReceiptFormPage.jsx';
import GoodsReceiptDetailPage from '../pages/GoodsReceiptDetailPage.jsx';
import TransfersPage from '../pages/TransfersPage.jsx';
import TransferFormPage from '../pages/TransferFormPage.jsx';
import TransferDetailPage from '../pages/TransferDetailPage.jsx';
import CountsPage from '../pages/CountsPage.jsx';
import LandedCostsPage from '../pages/LandedCostsPage.jsx';
import LandedCostFormPage from '../pages/LandedCostFormPage.jsx';
import LandedCostDetailPage from '../pages/LandedCostDetailPage.jsx';
import CountFormPage from '../pages/CountFormPage.jsx';
import CountDetailPage from '../pages/CountDetailPage.jsx';
import ScannerPage from '../pages/ScannerPage.jsx';
import CashFulfillmentRequestsPage from '../pages/CashFulfillmentRequestsPage.jsx';
import FulfillmentRequestsPage from '../pages/FulfillmentRequestsPage.jsx';
import SalesOrdersPage from '../pages/SalesOrdersPage.jsx';
import SalesOrderFormPage from '../pages/SalesOrderFormPage.jsx';
import SalesOrderDetailPage from '../pages/SalesOrderDetailPage.jsx';
import CustomersPage from '../pages/CustomersPage.jsx';
import CustomerFormPage from '../pages/CustomerFormPage.jsx';
import CustomerDetailPage from '../pages/CustomerDetailPage.jsx';
import PickListsPage from '../pages/PickListsPage.jsx';
import PickListDetailPage from '../pages/PickListDetailPage.jsx';
import PacksPage from '../pages/PacksPage.jsx';
import PackDetailPage from '../pages/PackDetailPage.jsx';
import DeliveryNotesPage from '../pages/DeliveryNotesPage.jsx';
import ShipmentsPage from '../pages/ShipmentsPage.jsx';
import ShipmentDetailPage from '../pages/ShipmentDetailPage.jsx';
import SalesReturnsPage from '../pages/SalesReturnsPage.jsx';
import SalesReturnFormPage from '../pages/SalesReturnFormPage.jsx';
import SalesReturnDetailPage from '../pages/SalesReturnDetailPage.jsx';
import TraceabilityPage from '../pages/TraceabilityPage.jsx';
import LotsPage from '../pages/LotsPage.jsx';
import LotDetailPage from '../pages/LotDetailPage.jsx';
import SerialsPage from '../pages/SerialsPage.jsx';
import SerialDetailPage from '../pages/SerialDetailPage.jsx';
import RecallsPage from '../pages/RecallsPage.jsx';
import RecallFormPage from '../pages/RecallFormPage.jsx';
import RecallDetailPage from '../pages/RecallDetailPage.jsx';
import ReportsPage from '../pages/ReportsPage.jsx';
import SettingsPage from '../pages/SettingsPage.jsx';
import TeamAccessPage from '../pages/TeamAccessPage.jsx';
import IntegrationSettingsPage from '../pages/IntegrationSettingsPage.jsx';
import IntegrationEventsPage from '../pages/IntegrationEventsPage.jsx';
import CatalogSyncPage from '../pages/CatalogSyncPage.jsx';
import InternalConsumptionPage, {ConsumptionForm,ConsumptionDetail,ConsumptionReport} from '../pages/InternalConsumptionPage.jsx';
import NotFoundPage from '../pages/NotFoundPage.jsx';
import { t } from '../i18n/index.js';
// Onboarding/activation lives entirely in the CENTRAL app
// (https://solavel.com/inventory/onboarding). Apache routes that path away from
// this SPA, so the former in-app OnboardingPage is intentionally not wired up.

function RequirePermission({ permission, children }) {
    const meta = useMeta();
    const can = useCan();

    if (meta.isPlaceholderData) {
        return <section className="page"><Skeleton rows={4} /></section>;
    }

    if (!can(permission)) {
        return (
            <section className="page">
                <EmptyState title={t('common.accessDenied')} hint={t('common.accessDeniedHint')} />
            </section>
        );
    }

    return children;
}

function protectedElement(element, permission) {
    return <RequirePermission permission={permission}>{element}</RequirePermission>;
}

// The SPA is mounted by Blade at /inventory/dashboard; client routes live under
// the /inventory basename so deep links resolve under the Apache mount.
export const router = createBrowserRouter(
    [
        {
            path: '/',
            element: <AppShell />,
            children: [
                { index: true, element: <Navigate to="/dashboard" replace /> },
                { path: 'dashboard', element: <DashboardPage /> },
                { path: 'plan-access', element: <PlanAccessPage /> },
                { path: 'items', element: <ItemsPage /> },
                { path: 'items/new', element: protectedElement(<ItemFormPage />, 'inventory.manage_items') },
                { path: 'items/:id', element: <ItemDetailPage /> },
                { path: 'items/:id/edit', element: protectedElement(<ItemFormPage />, 'inventory.manage_items') },
                { path: 'warehouses', element: <WarehousesPage /> },
                { path: 'warehouses/new', element: protectedElement(<WarehouseFormPage />, 'inventory.manage_warehouses') },
                { path: 'warehouses/:id', element: <WarehouseDetailPage /> },
                { path: 'warehouses/:id/edit', element: protectedElement(<WarehouseFormPage />, 'inventory.manage_warehouses') },
                { path: 'suppliers', element: <SuppliersPage /> },
                { path: 'suppliers/new', element: protectedElement(<SupplierFormPage />, 'inventory.manage_items') },
                { path: 'suppliers/:id', element: <SupplierDetailPage /> },
                { path: 'suppliers/:id/edit', element: protectedElement(<SupplierFormPage />, 'inventory.manage_items') },
                { path: 'balances', element: <BalancesPage /> },
                { path: 'opening-stock', element: <OpeningStockPage /> },
                { path: 'opening-stock/new', element: protectedElement(<OpeningStockFormPage />, 'inventory.manage_opening_stock') },
                { path: 'opening-stock/:id', element: <OpeningStockDetailPage /> },
                { path: 'opening-stock/:id/edit', element: protectedElement(<OpeningStockFormPage />, 'inventory.manage_opening_stock') },
                {path:'internal-consumptions',element:protectedElement(<InternalConsumptionPage/>,'inventory.consumption.view')},
                {path:'internal-consumptions/new',element:<ConsumptionForm/>},
                {path:'internal-consumptions/:id/edit',element:<ConsumptionForm/>},
                {path:'internal-consumptions/report',element:protectedElement(<ConsumptionReport/>,'inventory.consumption.view')},
                {path:'internal-consumptions/:id',element:protectedElement(<ConsumptionDetail/>,'inventory.consumption.view')},
                { path: 'adjustments', element: <AdjustmentsPage /> },
                { path: 'adjustments/new', element: protectedElement(<AdjustmentFormPage />, 'inventory.manage_adjustments') },
                { path: 'adjustments/:id', element: <AdjustmentDetailPage /> },
                { path: 'adjustments/:id/edit', element: protectedElement(<AdjustmentFormPage />, 'inventory.manage_adjustments') },
                { path: 'transfers', element: <TransfersPage /> },
                { path: 'transfers/new', element: protectedElement(<TransferFormPage />, 'inventory.transfer_stock') },
                { path: 'transfers/:id', element: <TransferDetailPage /> },
                { path: 'transfers/:id/edit', element: protectedElement(<TransferFormPage />, 'inventory.transfer_stock') },
                { path: 'counts', element: <CountsPage /> },
                { path: 'counts/new', element: protectedElement(<CountFormPage />, 'inventory.manage_adjustments') },
                { path: 'counts/:id', element: <CountDetailPage /> },
                { path: 'counts/:id/edit', element: protectedElement(<CountFormPage />, 'inventory.manage_adjustments') },
                { path: 'landed-costs', element: <LandedCostsPage /> },
                { path: 'landed-costs/new', element: protectedElement(<LandedCostFormPage />, 'inventory.manage_adjustments') },
                { path: 'landed-costs/:id', element: <LandedCostDetailPage /> },
                { path: 'landed-costs/:id/edit', element: protectedElement(<LandedCostFormPage />, 'inventory.manage_adjustments') },
                { path: 'scanner', element: <ScannerPage /> },
                { path: 'purchase-orders', element: <PurchaseOrdersPage /> },
                { path: 'purchase-orders/new', element: protectedElement(<PurchaseOrderFormPage />, 'inventory.manage_purchase_orders') },
                // Served under the existing /purchase-orders web route; the static segment wins over :id.
                { path: 'purchase-orders/reorder-suggestions', element: protectedElement(<ReorderSuggestionsPage />, 'inventory.manage_purchase_orders') },
                { path: 'purchase-orders/:id', element: <PurchaseOrderDetailPage /> },
                { path: 'purchase-orders/:id/edit', element: protectedElement(<PurchaseOrderFormPage />, 'inventory.manage_purchase_orders') },
                { path: 'receiving-requests', element: protectedElement(<ReceivingRequestsPage />, 'inventory.receive_goods') },
                { path: 'goods-receipts/from-request/:requestId', element: protectedElement(<GoodsReceiptFormPage />, 'inventory.receive_goods') },
                { path: 'goods-receipts', element: <GoodsReceiptsPage /> },
                { path: 'goods-receipts/new', element: protectedElement(<GoodsReceiptFormPage />, 'inventory.receive_goods') },
                { path: 'goods-receipts/from-po/:poId', element: protectedElement(<GoodsReceiptFormPage />, 'inventory.receive_goods') },
                { path: 'goods-receipts/:id', element: <GoodsReceiptDetailPage /> },
                { path: 'goods-receipts/:id/edit', element: protectedElement(<GoodsReceiptFormPage />, 'inventory.receive_goods') },
                { path: 'cash-fulfillment-requests', element: protectedElement(<CashFulfillmentRequestsPage />, 'inventory.view_sales') },
                { path: 'fulfillment-requests', element: protectedElement(<FulfillmentRequestsPage />, 'inventory.view_sales') },
                { path: 'sales-orders', element: <SalesOrdersPage /> },
                { path: 'sales-orders/new', element: protectedElement(<SalesOrderFormPage />, 'inventory.manage_sales_orders') },
                { path: 'sales-orders/:id', element: <SalesOrderDetailPage /> },
                { path: 'sales-orders/:id/edit', element: protectedElement(<SalesOrderFormPage />, 'inventory.manage_sales_orders') },
                { path: 'customers', element: <CustomersPage /> },
                { path: 'customers/new', element: protectedElement(<CustomerFormPage />, 'inventory.manage_sales_orders') },
                { path: 'customers/:id', element: <CustomerDetailPage /> },
                { path: 'customers/:id/edit', element: protectedElement(<CustomerFormPage />, 'inventory.manage_sales_orders') },
                { path: 'pick-lists', element: <PickListsPage /> },
                { path: 'pick-lists/:id', element: <PickListDetailPage /> },
                { path: 'packs', element: <PacksPage /> },
                { path: 'packs/:id', element: <PackDetailPage /> },
                { path: 'delivery-notes', element: <DeliveryNotesPage /> },
                { path: 'shipments', element: <ShipmentsPage /> },
                { path: 'shipments/:id', element: <ShipmentDetailPage /> },
                { path: 'sales-returns', element: <SalesReturnsPage /> },
                { path: 'sales-returns/new', element: protectedElement(<SalesReturnFormPage />, 'inventory.manage_returns') },
                { path: 'sales-returns/:id', element: <SalesReturnDetailPage /> },
                { path: 'sales-returns/:id/edit', element: protectedElement(<SalesReturnFormPage />, 'inventory.manage_returns') },
                { path: 'traceability', element: <TraceabilityPage /> },
                { path: 'traceability/lots', element: <LotsPage /> },
                { path: 'traceability/lots/:id', element: <LotDetailPage /> },
                { path: 'traceability/serials', element: <SerialsPage /> },
                { path: 'traceability/serials/:id', element: <SerialDetailPage /> },
                { path: 'recalls', element: <RecallsPage /> },
                { path: 'recalls/new', element: protectedElement(<RecallFormPage />, 'inventory.manage_recalls') },
                { path: 'recalls/:id', element: <RecallDetailPage /> },
                { path: 'reports', element: <ReportsPage /> },
                { path: 'settings', element: protectedElement(<SettingsPage />, 'inventory.manage_settings') },
                { path: 'team-access', element: protectedElement(<TeamAccessPage />, 'inventory.manage_settings') },
                { path: 'integrations/solacount', element: protectedElement(<IntegrationSettingsPage />, 'inventory.integration.view') },
                { path: 'integrations/solacount/catalog', element: protectedElement(<CatalogSyncPage />, 'inventory.integration.manage') },
                { path: 'integrations/solacount/events', element: protectedElement(<IntegrationEventsPage />, 'inventory.integration.view') },
                // Old SolaBooks-era addresses keep working for bookmarks and emails.
                { path: 'integrations/solabooks', element: <Navigate to="/integrations/solacount" replace /> },
                { path: 'settings/solabooks', element: <Navigate to="/integrations/solacount" replace /> },
                { path: 'integrations/solabooks/events', element: <Navigate to="/integrations/solacount/events" replace /> },
                { path: 'ledger', element: <LedgerPage /> },
                { path: '*', element: <NotFoundPage /> },
            ],
        },
    ],
    { basename: window.SOLASTOCK_BASE_PATH ?? '/inventory' }
);

// Navigation telemetry: report one page_view to Central per completed in-app
// navigation, so every SolaInv SPA move is visible in the admin event log.
// De-duplicated + fire-and-forget; never blocks routing.
router.subscribe((state) => {
    if (state.navigation.state === 'idle') {
        reportPageView(state.location.pathname);
    }
});
