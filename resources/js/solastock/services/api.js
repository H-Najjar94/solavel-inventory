import { t } from '../i18n/index.js';
import { normalizeLocale } from '../i18n/locales.js';
import {statusRoute} from './statusRoute';
import { feedback } from '../../shared/feedback/store';
import { text as feedbackText } from '../../shared/feedback/messages';

const BASE = `${window.SOLASTOCK_BASE_PATH ?? '/inventory'}/api/v1`;
const uncertain = new Set();
let organizationScope = "unresolved";
function bodyFingerprint(body) {
    const raw = body instanceof FormData ? JSON.stringify([...body.entries()].map(([key,value])=>[key,value instanceof File?[value.name,value.size,value.type,value.lastModified]:value])) : String(body || "");
    let hash=2166136261;for(let i=0;i<raw.length;i++)hash=Math.imul(hash^raw.charCodeAt(i),16777619);return (hash>>>0).toString(36);
}
function csrfToken() { return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? ''; }
function locale() { return normalizeLocale(window.SOLASTOCK_LOCALE?.locale); }
function validationMessage(value) {
    if (value === 'finance_party_source_missing_or_inactive') return feedbackText('financePartyUnavailable');
    const arabic = locale() === 'ar';
    if (value === 'draft_optimistic_lock_conflict') return arabic ? 'تغيّر الإعداد أثناء الحفظ. راجع الحساب ثم أعد المحاولة.' : 'The setup changed while saving. Review this account and try again.';
    if (value === 'wizard_selected_record_required') return arabic ? 'اختر حساباً من القائمة قبل الحفظ.' : 'Choose an account from the list before saving.';
    if (value === 'approved_account_role_invalid') return arabic ? 'هذا الحساب غير نشط أو غير صالح لهذا الاستخدام. اختر حساباً آخر.' : 'This account is inactive or is not valid for this use. Choose another account.';
    if (value === 'wizard_run_not_editable') return arabic
        ? 'تقدّم إعداد الاتصال إلى خطوة أخرى. تم تحديث الصفحة؛ راجع الحالة الحالية.'
        : 'The connection setup has moved to another step. The page has been updated; review its current status.';
    if (value === 'finance_source_sku_required_for_creation') return arabic
        ? 'سيتم إنشاء رمز الصنف تلقائياً. أعد المحاولة.'
        : 'An item code will be created automatically. Please try again.';
    return value;
}
function readableValidationPayload(payload) {
    if (!payload?.errors) return payload;
    return {...payload, errors:Object.fromEntries(Object.entries(payload.errors).map(([key,value]) => [key,
        Array.isArray(value) ? value.map(validationMessage) : validationMessage(value)]))};
}

// Presentation-only request boundary. Existing envelopes, permissions, headers and payloads remain intact.
function transport(url, options) {
    const mutation = !['GET', 'HEAD'].includes(options.method);
    const key = `${organizationScope}:${options.method}:${url}`;
    const path = new URL(url).pathname;
    const recoverableWizardDecision = (options.method === 'PUT' && path.endsWith('/decisions'))
        || (options.method === 'POST' && (path.endsWith('/refresh') || path.endsWith('/activate')));
    const execute = async () => {
        const unknown = (metadata = {}) => {
            uncertain.add(key);
            if (!recoverableWizardDecision) void feedback.failure(undefined, true, statusRoute(url,window.SOLASTOCK_BASE_PATH??'/inventory'));
            return Object.assign(new Error(feedbackText('unknown')), {...metadata, feedbackHandled:!recoverableWizardDecision,outcomeUnknown:true});
        };
        if (mutation && uncertain.has(key)) throw unknown();
        const controller = new AbortController();
        // A wizard decision returns a refreshed comparison. Large organizations
        // can legitimately take longer than an ordinary mutation, so do not
        // turn a successful save into an uncertain result after 45 seconds.
        const timer = mutation ? setTimeout(() => controller.abort(), recoverableWizardDecision ? 120000 : 45000) : undefined;
        let res, json;
        try {
            res = await fetch(url, {...options, signal: controller.signal});
            json = await res.json();
        } catch (error) {
            if (mutation) throw unknown();
            throw Object.assign(new Error(feedbackText('failed')), {status:res?.status,cause:error,mutation:false});
        } finally { clearTimeout(timer); }
        const metadata = {mutation,status:res.status,code:json?.error?.code || json?.code,
            payload:readableValidationPayload(json?.error || (json?.errors ? {errors:json.errors} : undefined))};
        // Preserve the existing access event independently of presentation and outcome certainty.
        if ((!res.ok || json?.success === false) && json?.app === 'inventory' && json?.code && !['action_forbidden','temporarily_unavailable'].includes(json.code)) {
            window.dispatchEvent(new CustomEvent('solastock-access-denied', {detail:feedbackText(res.status === 403 ? 'forbidden' : 'failed')}));
        }
        if (mutation && (res.status >= 500 || !json || typeof json !== 'object' || (res.ok && json.success !== true && json.success !== false))) throw unknown(metadata);
        if (!res.ok || json?.success === false) {
            if([402,403].includes(res.status)&&!new URL(url).pathname.endsWith('/meta'))window.dispatchEvent(new CustomEvent('solastock-access-refresh'));
            const rawValidationMessage = json?.error?.message || json?.message;
            const message = res.status === 402 ? t(['subscription_expired','paid_expired_no_fallback','expired'].includes(json?.error?.reason_code)?'access.expired':['subscription_revoked','subscription_suspended','subscription_cancelled','subscription_not_access_eligible'].includes(json?.error?.reason_code)?'access.blocked':json?.error?.reason_code==='entitlement_service_unavailable'?'access.checkUnavailable':'access.unavailable') : res.status === 422 ? validationMessage(rawValidationMessage) || feedbackText('invalid')
                : feedbackText(res.status === 403 ? 'forbidden' : [401,419].includes(res.status) ? 'expired' : 'failed');
            const err = Object.assign(new Error(message), metadata);
            if (mutation && res.status === 402) { void feedback.error({title:t('access.title'),message});err.feedbackHandled=true; }
            else if (mutation && res.status !== 422) { void feedback.failure(res.status, false); err.feedbackHandled = true; }
            throw err;
        }
        if (new URL(url).pathname.endsWith("/tenant/status") && json?.data?.organization_id) organizationScope=String(json.data.organization_id);
        return json;
    };
    return mutation ? feedback.run(`stock:${key}:${bodyFingerprint(options.body)}`, execute) : execute();
}
function request(path, {method='GET',body,params}={}) {
    const url=new URL(BASE+path,window.location.origin);
    if(params)Object.entries(params).forEach(([k,v])=>{if(v!==undefined&&v!==null&&v!=='')url.searchParams.set(k,v);});
    return transport(url.toString(), {method,headers:{Accept:'application/json','Content-Type':'application/json',
        'X-CSRF-TOKEN':csrfToken(),'X-Requested-With':'XMLHttpRequest','Accept-Language':locale(),'X-Locale':locale()},
        credentials:'same-origin',body:body?JSON.stringify(body):undefined});
}
function requestForm(path,formData) {
    return transport(new URL(BASE+path,window.location.origin).href,{method:'POST',headers:{Accept:'application/json',
        'X-CSRF-TOKEN':csrfToken(),'X-Requested-With':'XMLHttpRequest','Accept-Language':locale(),'X-Locale':locale()},
        credentials:'same-origin',body:formData});
}

export const api = {
    consumptionOptions: () => request('/internal-consumptions/options'),
    consumptions: (params) => request('/internal-consumptions', {params}),
    consumption: (id) => request(`/internal-consumptions/${id}`),
    createConsumption: (body) => request('/internal-consumptions', {method:'POST',body}),
    updateConsumption: (id, body) => request(`/internal-consumptions/${id}`, {method:'PUT',body}),
    deleteConsumption: (id) => request(`/internal-consumptions/${id}`, {method:'DELETE'}),
    approveConsumption: (id) => request(`/internal-consumptions/${id}/approve`, {method:'POST'}),
    postConsumption: (id) => request(`/internal-consumptions/${id}/post`, {method:'POST'}),
    consumptionPreview: (params) => request('/internal-consumptions/preview', {params}),
    consumptionReport: (params) => request('/internal-consumptions/report', {params}),

    approveReceivingRequest: (id,body) => request(`/purchasing/requests/${id}/approve`,{method:'POST',body}),
    receivingRequests: (status = 'active') => request(`/purchasing/requests?status=${encodeURIComponent(status)}`),
    receivingRequest: (id) => request(`/purchasing/requests/${id}`),
    supplierReturnOptions: (id) => request(`/goods-receipts/${id}/supplier-return`),
    createSupplierReturn: (id, body) => request(`/goods-receipts/${id}/supplier-return`, { method: 'POST', body }),
    postSupplierReturn: (id) => request(`/supplier-returns/${id}/post`, { method: 'POST' }),
    meta: () => request('/meta'),

    // Tenant (live SSO status + demo selection; not tenant-gated)
    tenantStatus: () => request('/tenant/status'),
    tenantLauncher: () => request('/tenant/launcher'),
    selectDemoTenant: () => request('/tenant/select-demo', { method: 'POST' }),
    clearTenant: () => request('/tenant/clear', { method: 'POST' }),
    provisionTenant: () => request('/tenant/provision', { method: 'POST' }),

    // Org switcher
    listOrganizations: () => request('/tenant/organizations'),
    selectOrganization: (organizationId) =>
        request('/tenant/select-org', { method: 'POST', body: { organization_id: organizationId } }),

    dashboard: () => request('/dashboard'),
    getDashboardLayout: () => request('/dashboard/layout'),
    saveDashboardLayout: (layout) => request('/dashboard/layout', { method: 'PUT', body: { layout } }),
    dashboardAlerts: () => request('/dashboard/alerts'),
    acknowledgeDashboardAlert: (id) => request(`/dashboard/alerts/${id}/acknowledge`, { method: 'POST' }),

    items: (params) => request('/items', { params }),
    previewBaseUnitConversion: (id,body) => request(`/items/${id}/base-unit-conversion/preview`,{method:'POST',body}),
    applyBaseUnitConversion: (id,body) => request(`/items/${id}/base-unit-conversion/apply`,{method:'POST',body}),
    retryBaseUnitConversion: (id) => request(`/items/${id}/base-unit-conversion/retry`,{method:'POST'}),
    item: (id) => request(`/items/${id}`),
    createItem: (body, image) => {
        if (!image) return request('/items', { method: 'POST', body });
        const fd = new FormData();
        Object.entries(body).forEach(([key,value]) => { if(value !== undefined) fd.append(key, value === null ? '' : typeof value === 'boolean' ? (value ? '1' : '0') : String(value)); });
        fd.append('image', image);
        return requestForm('/items', fd);
    },
    updateItem: (id, body) => request(`/items/${id}`, { method: 'PUT', body }),
    bulkUpdateItems: (body) => request('/items/bulk-update', { method: 'POST', body }),
    itemMovements: (id, params) => request(`/items/${id}/movements`, { params }),
    itemValuation: (id) => request(`/items/${id}/valuation`),
    movementConsumedLayers: (ledgerId) => request(`/movements/${ledgerId}/consumed-layers`),
    itemImages: (id) => request(`/items/${id}/images`),
    uploadItemImage: (id, file) => {
        const fd = new FormData();
        fd.append('image', file);
        return requestForm(`/items/${id}/images`, fd);
    },
    setItemImagePrimary: (imageId) => request(`/item-images/${imageId}/primary`, { method: 'POST' }),
    deleteItemImage: (imageId) => request(`/item-images/${imageId}`, { method: 'DELETE' }),
    itemAttachments: (id) => request(`/items/${id}/attachments`),
    uploadItemAttachment: (id, file, name = '') => {
        const fd = new FormData();
        fd.append('attachment', file);
        if (name) fd.append('name', name);
        return requestForm(`/items/${id}/attachments`, fd);
    },
    deleteItemAttachment: (attachmentId) => request(`/item-attachments/${attachmentId}`, { method: 'DELETE' }),
    createItemVariant: (itemId, body) => request(`/items/${itemId}/variants`, { method: 'POST', body }),
    updateItemVariant: (itemId, variantId, body) => request(`/items/${itemId}/variants/${variantId}`, { method: 'PUT', body }),
    deleteItemVariant: (itemId, variantId) => request(`/items/${itemId}/variants/${variantId}`, { method: 'DELETE' }),
    createSupplierPrice: (itemId, body) => request(`/items/${itemId}/supplier-prices`, { method: 'POST', body }),
    updateSupplierPrice: (itemId, priceId, body) => request(`/items/${itemId}/supplier-prices/${priceId}`, { method: 'PUT', body }),
    deleteSupplierPrice: (itemId, priceId) => request(`/items/${itemId}/supplier-prices/${priceId}`, { method: 'DELETE' }),
    itemLabelSheet: (itemId) => request(`/items/${itemId}/labels`),

    // Supplier-item terms (one relationship per item + supplier, with price tiers).
    itemParts: (itemId) => request('/item-parts', { params: { item_id: itemId } }),
    createItemPart: (parentId, partId) => request('/item-parts', { method: 'POST', body: { parent_item_id: parentId, part_item_id: partId } }),
    deleteItemPart: (parentId, partId) => request('/item-parts', { method: 'DELETE', body: { parent_item_id: parentId, part_item_id: partId } }),
    itemSuppliers: (itemId) => request(`/items/${itemId}/suppliers`),
    itemSupplier: (itemId, relationshipId) => request(`/items/${itemId}/suppliers/${relationshipId}`),
    createItemSupplier: (itemId, body) => request(`/items/${itemId}/suppliers`, { method: 'POST', body }),
    updateItemSupplier: (itemId, relationshipId, body) => request(`/items/${itemId}/suppliers/${relationshipId}`, { method: 'PUT', body }),
    deleteItemSupplier: (itemId, relationshipId) => request(`/items/${itemId}/suppliers/${relationshipId}`, { method: 'DELETE' }),
    itemPurchaseHistory: (itemId, params) => request(`/items/${itemId}/purchase-history`, { params }),
    itemVendorComparison: (itemId, params) => request(`/items/${itemId}/vendor-comparison`, { params }),
    supplierItems: (supplierId, params) => request(`/suppliers/${supplierId}/items`, { params }),
    supplierPurchaseHistory: (supplierId, params) => request(`/suppliers/${supplierId}/purchase-history`, { params }),
    supplierTermsSuggest: (params) => request('/supplier-terms/suggest', { params }),
    supplierTermsLookup: (params) => request('/supplier-terms/lookup', { params }),
    supplierTermsReorder: (params) => request('/supplier-terms/reorder', { params }),
    importSupplierTerms: (content, apply = false) => request('/supplier-terms/import', { method: 'POST', body: { content, apply: Boolean(apply) } }),
    // CSV export is not JSON: fetch with the session, then save the file in the browser.
    downloadSupplierTerms: async (params = {}) => {
        const url = new URL(`${BASE}/supplier-terms/export`, window.location.origin);
        Object.entries(params).forEach(([k, v]) => { if (v !== undefined && v !== null && v !== '') url.searchParams.set(k, v); });
        let res;
        try {
            res = await fetch(url.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json, text/csv;q=0.9',
                'X-Requested-With': 'XMLHttpRequest', 'Accept-Language': locale(), 'X-Locale': locale() } });
        } catch (error) {
            throw Object.assign(new Error(feedbackText('failed')), { cause: error, mutation: false });
        }
        if (!res.ok) {
            let json = null;
            try { json = await res.json(); } catch { json = null; }
            if ([402, 403].includes(res.status)) window.dispatchEvent(new CustomEvent('solastock-access-refresh'));
            throw Object.assign(new Error(feedbackText(res.status === 403 ? 'forbidden' : [401, 419].includes(res.status) ? 'expired' : 'failed')),
                { status: res.status, code: json?.error?.reason_code || json?.error?.code || json?.code, mutation: false });
        }
        const blob = await res.blob();
        const name = /filename="?([^";]+)"?/i.exec(res.headers.get('Content-Disposition') || '')?.[1] || 'vendor-pricelist.csv';
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob); a.download = name;
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
        return name;
    },

    warehouses: (params) => request('/warehouses', { params }),
    warehouse: (id) => request(`/warehouses/${id}`),
    createWarehouse: (body) => request('/warehouses', { method: 'POST', body }),
    updateWarehouse: (id, body) => request(`/warehouses/${id}`, { method: 'PUT', body }),
    warehouseImages: (id) => request(`/warehouses/${id}/images`),
    uploadWarehouseImage: (id, file) => {
        const fd = new FormData();
        fd.append('image', file);
        return requestForm(`/warehouses/${id}/images`, fd);
    },
    setWarehouseImagePrimary: (imageId) => request(`/warehouse-images/${imageId}/primary`, { method: 'POST' }),
    deleteWarehouseImage: (imageId) => request(`/warehouse-images/${imageId}`, { method: 'DELETE' }),
    warehouseLabels: (id) => request(`/warehouses/${id}/labels`),

    openingStock: (params) => request('/opening-stock', { params }),
    openingStockEntry: (id) => request(`/opening-stock/${id}`),
    createOpeningStock: (body) => request('/opening-stock', { method: 'POST', body }),
    updateOpeningStock: (id, body) => request(`/opening-stock/${id}`, { method: 'PUT', body }),
    postOpeningStock: (id) => request(`/opening-stock/${id}/post`, { method: 'POST' }),
    reverseOpeningStock: (id, reason) => request(`/opening-stock/${id}/reverse`, { method: 'POST', body: { reason } }),
    importOpeningStock: (file, body = {}) => {
        const fd = new FormData();
        fd.append('file', file);
        Object.entries(body).forEach(([k, v]) => {
            if (v !== undefined && v !== null && v !== '') fd.append(k, v);
        });
        return requestForm('/opening-stock/import', fd);
    },

    adjustments: (params) => request('/adjustments', { params }),
    adjustment: (id) => request(`/adjustments/${id}`),
    createAdjustment: (body) => request('/adjustments', { method: 'POST', body }),
    updateAdjustment: (id, body) => request(`/adjustments/${id}`, { method: 'PUT', body }),
    postAdjustment: (id) => request(`/adjustments/${id}/post`, { method: 'POST' }),
    approveInactiveWriteOff: (id) => request(`/adjustments/${id}/approve-inactive-write-off`, { method: 'POST' }),
    reverseAdjustment: (id, reason) => request(`/adjustments/${id}/reverse`, { method: 'POST', body: { reason } }),

    ledger: (params) => request('/ledger', { params }),
    auditLogs: (params) => request('/audit-logs', { params }),
    balances: (params) => request('/balances', { params }),

    // Suppliers
    suppliers: (params) => request('/suppliers', { params }),
    supplier: (id) => request(`/suppliers/${id}`),
    supplierLocations: (id) => request(`/suppliers/${id}/locations`),
    createSupplier: (body) => request('/suppliers', { method: 'POST', body }),
    createSupplierFull: (body) => request('/suppliers', { method: 'POST', body }),
    updateSupplier: (id, body) => request(`/suppliers/${id}`, { method: 'PUT', body }),
    customers: (params) => request('/customers', { params }),
    customer: (id) => request(`/customers/${id}`),
    createCustomer: (body) => request('/customers', { method: 'POST', body }),
    updateCustomer: (id, body) => request(`/customers/${id}`, { method: 'PUT', body }),

    // Purchase Orders
    purchaseOrders: (params) => request('/purchase-orders', { params }),
    purchaseOrder: (id) => request(`/purchase-orders/${id}`),
    createPurchaseOrder: (body) => request('/purchase-orders', { method: 'POST', body }),
    updatePurchaseOrder: (id, body) => request(`/purchase-orders/${id}`, { method: 'PUT', body }),
    approvePurchaseOrder: (id) => request(`/purchase-orders/${id}/approve`, { method: 'POST' }),
    cancelPurchaseOrder: (id) => request(`/purchase-orders/${id}/cancel`, { method: 'POST' }),
    grnDraftFromPo: (poId, params = {}) => request(`/purchase-orders/${poId}/grn-draft`, { params }),

    // Goods Receipts
    goodsReceipts: (params) => request('/goods-receipts', { params }),
    goodsReceipt: (id) => request(`/goods-receipts/${id}`),
    createGoodsReceipt: (body) => request('/goods-receipts', { method: 'POST', body }),
    updateGoodsReceipt: (id, body) => request(`/goods-receipts/${id}`, { method: 'PUT', body }),
    postGoodsReceipt: (id) => request(`/goods-receipts/${id}/post`, { method: 'POST' }),
    reverseGoodsReceipt: (id, reason) => request(`/goods-receipts/${id}/reverse`, { method: 'POST', body: { reason } }),

    // Transfers
    transfers: (params) => request('/transfers', { params }),
    transfer: (id) => request(`/transfers/${id}`),
    createTransfer: (body) => request('/transfers', { method: 'POST', body }),
    updateTransfer: (id, body) => request(`/transfers/${id}`, { method: 'PUT', body }),
    postTransfer: (id) => request(`/transfers/${id}/post`, { method: 'POST' }),
    shipTransfer: (id) => request(`/transfers/${id}/ship`, { method: 'POST' }),
    receiveTransfer: (id) => request(`/transfers/${id}/receive`, { method: 'POST' }),
    transferAvailable: (itemId, warehouseId) => request('/transfers-available', { params: { item_id: itemId, warehouse_id: warehouseId } }),

    // Landed costs
    landedCosts: (params) => request('/landed-costs', { params }),
    landedCost: (id) => request(`/landed-costs/${id}`),
    landedCostReceiptLines: (params) => request('/landed-costs/receipt-lines', { params }),
    landedCostConnection: () => request('/landed-costs/connection'),
    // "Set up landed costs: choose the clearing account" (accounting_review + connection_manage).
    enableLandedCostConnection: (financeAccountId) => request('/landed-costs/connection/enable', { method: 'POST', body: { finance_account_id: financeAccountId } }),
    setLandedCostPreference: (optedOut) => request('/landed-costs/preference', { method: 'PUT', body: { opted_out: Boolean(optedOut) } }),
    createLandedCost: (body) => request('/landed-costs', { method: 'POST', body }),
    updateLandedCost: (id, body) => request(`/landed-costs/${id}`, { method: 'PUT', body }),
    postLandedCost: (id) => request(`/landed-costs/${id}/post`, { method: 'POST' }),
    reverseLandedCost: (id, reason) => request(`/landed-costs/${id}/reverse`, { method: 'POST', body: { reason } }),

    // Counts
    counts: (params) => request('/counts', { params }),
    count: (id) => request(`/counts/${id}`),
    createCount: (body) => request('/counts', { method: 'POST', body }),
    updateCount: (id, body) => request(`/counts/${id}`, { method: 'PUT', body }),
    postCount: (id) => request(`/counts/${id}/post`, { method: 'POST' }),
    countPrefill: (warehouseId, binId) => request('/counts-prefill', { params: { warehouse_id: warehouseId, bin_id: binId } }),

    cashFulfillmentRequests: (status='active',id=null) => request('/cash-sales/requests',{params:{status,request:id}}),
    cashFulfillmentOptions: id => request(`/cash-sales/requests/${id}`),
    approveCashFulfillment: (id,body) => request(`/cash-sales/requests/${id}/approve`,{method:'POST',body}),
    dispatchCashFulfillment: (id,body) => request(`/cash-sales/requests/${id}/dispatch`,{method:'POST',body}),
    cashFulfillmentStatus: async (id,uuid) => {
        const result=await request(`/cash-sales/requests/${id}/operations/${uuid}`);
        if(['prepared','completed'].includes(result?.data?.status))uncertain.delete(`${organizationScope}:POST:${new URL(BASE+`/cash-sales/requests/${id}/dispatch`,window.location.origin)}`);
        return result;
    },
    // ── Sales Fulfillment ──
    fulfillmentRequests: (status='active') => request('/sales/requests', {params:{status}}),
    fulfillmentRequest: (id) => request(`/sales/requests/${id}`),
    approveFulfillmentRequest: (id, body) => request(`/sales/requests/${id}/approve`, {method:'POST',body}),
    salesOrders: (params) => request('/sales-orders', { params }),
    salesOrder: (id) => request(`/sales-orders/${id}`),
    createSalesOrder: (body) => request('/sales-orders', { method: 'POST', body }),
    updateSalesOrder: (id, body) => request(`/sales-orders/${id}`, { method: 'PUT', body }),
    confirmSalesOrder: (id) => request(`/sales-orders/${id}/confirm`, { method: 'POST' }),
    reserveSalesOrder: (id, body = {}) => request(`/sales-orders/${id}/reserve`, { method: 'POST', body }),
    releaseSalesOrderReservation: (id) => request(`/sales-orders/${id}/release-reservation`, { method: 'POST' }),
    cancelSalesOrder: (id) => request(`/sales-orders/${id}/cancel`, { method: 'POST' }),

    pickLists: (params) => request('/pick-lists', { params }),
    pickList: (id) => request(`/pick-lists/${id}`),
    createPickList: (body) => request('/pick-lists', { method: 'POST', body }),
    updatePickList: (id, body) => request(`/pick-lists/${id}`, { method: 'PUT', body }),
    markPickListPicked: (id) => request(`/pick-lists/${id}/picked`, { method: 'POST' }),

    packs: (params) => request('/packs', { params }),
    pack: (id) => request(`/packs/${id}`),
    createPack: (body) => request('/packs', { method: 'POST', body }),
    updatePack: (id, body) => request(`/packs/${id}`, { method: 'PUT', body }),
    markPackPacked: (id) => request(`/packs/${id}/packed`, { method: 'POST' }),

    shipments: (params) => request('/shipments', { params }),
    shipment: (id) => request(`/shipments/${id}`),
    shipmentDraftFromSo: (soId) => request(`/sales-orders/${soId}/shipment-draft`),
    createShipment: (body) => request('/shipments', { method: 'POST', body }),
    updateShipment: (id, body) => request(`/shipments/${id}`, { method: 'PUT', body }),
    postShipment: (id, body = {}) => request(`/shipments/${id}/post`, { method: 'POST', body }),
    issueDeliveryNote: (shipmentId) => request(`/shipments/${shipmentId}/delivery-note`, { method: 'POST', body: {} }),
    deliveryNotes: (params) => request('/delivery-notes', { params }),
    deliveryNoteReceipt: (id, body) => request(`/delivery-notes/${id}/receipt`, { method: 'POST', body }),
    deliveryNoteCancel: (id, body) => request(`/delivery-notes/${id}/cancel`, { method: 'POST', body }),
    shipmentRates: (id) => request(`/shipments/${id}/rates`),
    shipmentLabel: (id, body = {}) => request(`/shipments/${id}/label`, { method: 'POST', body }),
    shipmentTracking: (id) => request(`/shipments/${id}/tracking`),

    salesReturns: (params) => request('/sales-returns', { params }),
    salesReturn: (id) => request(`/sales-returns/${id}`),
    cancelSalesReturn: (id) => request(`/sales-returns/${id}/cancel`, { method: 'POST' }),
    reverseSalesReturn: (id, reason) => request(`/sales-returns/${id}/reverse`, { method: 'POST', body: { reason } }),
    createSalesReturn: (body) => request('/sales-returns', { method: 'POST', body }),
    updateSalesReturn: (id, body) => request(`/sales-returns/${id}`, { method: 'PUT', body }),
    postSalesReturn: (id) => request(`/sales-returns/${id}/post`, { method: 'POST' }),
    authorizeSalesReturn: (id) => request(`/sales-returns/${id}/authorize`, { method: 'POST' }),
    inspectSalesReturn: (id, body = {}) => request(`/sales-returns/${id}/inspect`, { method: 'POST', body }),

    // Traceability — lots
    lots: (params) => request('/lots', { params }),
    lot: (id) => request(`/lots/${id}`),
    lotMovements: (id) => request(`/lots/${id}/movements`),
    lotAvailability: (itemId, warehouseId) => request('/lots-availability', { params: { item_id: itemId, warehouse_id: warehouseId } }),
    setLotStatus: (id, body) => request(`/lots/${id}/status`, { method: 'PUT', body }),

    // Traceability — serials
    serials: (params) => request('/serials', { params }),
    serial: (id) => request(`/serials/${id}`),
    serialLifecycle: (id) => request(`/serials/${id}/lifecycle`),
    serialAvailability: (itemId, warehouseId) => request('/serials-availability', { params: { item_id: itemId, warehouse_id: warehouseId } }),
    setSerialStatus: (id, body) => request(`/serials/${id}/status`, { method: 'PUT', body }),

    // Traceability — helpers
    validateSerials: (serials, expectedQty) => request('/traceability/validate-serials', { method: 'POST', body: { serials, expected_qty: expectedQty } }),
    validateLot: (body) => request('/traceability/validate-lot', { method: 'POST', body }),
    validateCapture: (body) => request('/traceability/validate-capture', { method: 'POST', body }),
    suggestOutboundLots: (itemId, warehouseId, quantity) => request('/traceability/suggest-outbound-lots', { params: { item_id: itemId, warehouse_id: warehouseId, quantity } }),
    expiryRisk: (params) => request('/traceability/expiry-risk', { params }),

    // Recalls
    recalls: (params) => request('/recalls', { params }),
    recall: (id) => request(`/recalls/${id}`),
    recallImpact: (id) => request(`/recalls/${id}/impact`),
    createRecall: (body) => request('/recalls', { method: 'POST', body }),
    updateRecall: (id, body) => request(`/recalls/${id}`, { method: 'PUT', body }),
    activateRecall: (id) => request(`/recalls/${id}/activate`, { method: 'POST' }),
    closeRecall: (id, notes) => request(`/recalls/${id}/close`, { method: 'POST', body: { notes } }),

    // Reports
    reportsList: () => request('/reports'),
    report: (name, params) => request(`/reports/${name}`, { params }),
    reportSchedules: () => request('/reports/schedules'),
    createReportSchedule: (body) => request('/reports/schedules', { method: 'POST', body }),
    updateReportSchedule: (id, body) => request(`/reports/schedules/${id}`, { method: 'PUT', body }),
    runReportSchedule: (id) => request(`/reports/schedules/${id}/run`, { method: 'POST' }),
    // CSV export is a browser download (not JSON) — build the URL with filters.
    reportExportUrl: (name, params = {}, format = 'csv') => {
        const url = new URL(`${BASE}/reports/${name}/export`, window.location.origin);
        url.searchParams.set('format', format);
        Object.entries(params).forEach(([k, v]) => { if (v !== undefined && v !== null && v !== '') url.searchParams.set(k, v); });
        return url.toString();
    },

    // Settings + integration
    settings: () => request('/settings'),
    updateSettings: (body) => request('/settings', { method: 'PUT', body }),
    updateTaxes: (taxes, defaults = {}) => request('/settings/taxes', { method: 'PUT', body: { taxes, default_purchase_tax_code: defaults.purchase || null, default_sales_tax_code: defaults.sales || null } }),
    warehouseAssignments: (userId) => request(`/settings/warehouse-assignments/${userId}${managementContextQuery()}`),
    allWarehouseAssignments: () => request('/settings/warehouse-assignments'),
    // Team access page: the member is chosen on the page itself, so these calls
    // never inherit a Central deep-link member from the page URL.
    teamAccess: () => request('/team-access'),
    teamSyncWarehouses: (userId, warehouse_ids) => request(`/settings/warehouse-assignments/${userId}`, { method: 'PUT', body: { warehouse_ids } }),
    teamAssignCustomRole: (user_id, role_id) => request('/settings/custom-role-assignments', { method: 'POST', body: { user_id, role_id } }),
    teamUnassignCustomRole: (userId) => request(`/settings/custom-role-assignments/${userId}`, { method: 'DELETE' }),
    syncWarehouseAssignments: (userId, warehouse_ids) => request(`/settings/warehouse-assignments/${userId}${managementContextQuery()}`, { method: 'PUT', body: { warehouse_ids } }),
    // SolaCount integration (foundation)
    integrationStatus: () => request('/integration/solabooks/status'),
    integrationWizardDiscovery: () => request('/integration/solabooks/wizard/discovery'),
    connectIntegration: () => request('/integration/solabooks/connect', { method: 'POST' }),
    startIntegrationWizard: () => request('/integration/solabooks/wizard/runs', { method: 'POST' }),
    integrationWizardRun: (run) => request(`/integration/solabooks/wizard/runs/${run}`),
    integrationWizardPreview: (run) => request(`/integration/solabooks/wizard/runs/${run}/preview`),
    saveIntegrationWizardDecision: (run, body) => request(`/integration/solabooks/wizard/runs/${run}/decisions`, { method: 'PUT', body }),
    confirmIntegrationWizardDecisionOutcome: (run) => uncertain.delete(`${organizationScope}:PUT:${new URL(BASE+`/integration/solabooks/wizard/runs/${run}/decisions`,window.location.origin)}`),
    integrationConnectionManagementAccess: () => request('/integration/solabooks/wizard/connection-management-access'),
    bulkIntegrationWizardDecision: (run, body) => request(`/integration/solabooks/wizard/runs/${run}/bulk-decisions`, { method: 'POST', body }),
    reverseIntegrationWizardDecision: (run, decision) => request(`/integration/solabooks/wizard/runs/${run}/decisions/${decision}`, { method: 'DELETE' }),
    requestIntegrationWizardSnapshot: (run, body) => request(`/integration/solabooks/wizard/runs/${run}/snapshot/request`, { method: 'POST', body }),
    freezeIntegrationWizardSnapshot: (run, body) => request(`/integration/solabooks/wizard/runs/${run}/snapshot/freeze`, { method: 'POST', body }),
    reviewIntegrationWizardCutoff: (run, body) => request(`/integration/solabooks/wizard/runs/${run}/cutoff-review`, { method: 'POST', body }),
    resetIntegrationWizardDraft: (run) => request(`/integration/solabooks/wizard/runs/${run}/reset`, { method: 'POST' }),
    refreshIntegrationWizardDraft: (run) => request(`/integration/solabooks/wizard/runs/${run}/refresh`, { method: 'POST' }),
    discardIntegrationWizardDraft: (run) => request(`/integration/solabooks/wizard/runs/${run}`, { method: 'DELETE' }),
    approveIntegrationWizard: (run, body) => request(`/integration/solabooks/wizard/runs/${run}/approve`, { method: 'POST', body }),
    accountantApproveIntegrationWizard: (run, body) => request(`/integration/solabooks/wizard/runs/${run}/accountant-approve`, { method: 'POST', body }),
    activateIntegrationWizard: (run, body) => request(`/integration/solabooks/wizard/runs/${run}/activate`, { method: 'POST', body }),
    pauseIntegrationWizard: (run, body) => request(`/integration/solabooks/wizard/runs/${run}/pause`, { method: 'POST', body }),
    configureIntegration: (body) => request('/integration/solabooks/connection', { method: 'PUT', body }),
    rotateIntegrationSigningKey: () => request('/integration/solabooks/signing-keys/rotate', { method: 'POST' }),
    revokeIntegrationSigningKey: (key_id) => request('/integration/solabooks/signing-keys/revoke', { method: 'POST', body: { key_id } }),
    integrationAccountMappings: () => request('/integration/solabooks/mappings/accounts'),
    saveIntegrationAccountMappings: (mappings) => request('/integration/solabooks/mappings/accounts', { method: 'PUT', body: { mappings } }),
    integrationTaxMappings: () => request('/integration/solabooks/mappings/taxes'),
    saveIntegrationTaxMappings: (mappings) => request('/integration/solabooks/mappings/taxes', { method: 'PUT', body: { mappings } }),
    integrationItemMappings: (params) => request('/integration/solabooks/mappings/items', { params }),
    saveIntegrationItemMapping: (itemId, body) => request(`/integration/solabooks/mappings/items/${itemId}`, { method: 'PUT', body }),
    catalogSync: () => request('/integration/solabooks/catalog-sync'),
    retryCatalogSync: (source) => request(`/integration/solabooks/catalog-sync/${source}/retry`, { method: 'POST' }),
    integrationEvents: (params) => request('/integration/solabooks/events', { params }),
    integrationEvent: (id) => request(`/integration/solabooks/events/${id}`),
    retryIntegrationEvent: (id) => request(`/integration/solabooks/events/${id}/retry`, { method: 'POST' }),
    ignoreIntegrationEvent: (id) => request(`/integration/solabooks/events/${id}/ignore`, { method: 'POST' }),
    reviewIntegrationDeadLetter: (id, note, retry = false) => request(`/integration/solabooks/dead-letters/${id}/review`, { method: 'POST', body: { note, retry } }),

    // Quick-create master data
    createCategory: (name, parentId = null, internalAccount = null) => request('/settings/categories', { method: 'POST', body: { name, parent_id: parentId, internal_consumption_account_id: internalAccount } }),
    updateCategory: (id, body) => request(`/settings/categories/${id}`, { method: 'PUT', body }),
    createBrand: (name) => request('/settings/brands', { method: 'POST', body: { name } }),
    updateBrand: (id, body) => request(`/settings/brands/${id}`, { method: 'PUT', body }),
    createUnit: (name, code) => request('/settings/units', { method: 'POST', body: { name, code: (code || name.slice(0, 8)).toUpperCase() } }),
    createUnitConversion: (body) => request('/settings/unit-conversions', { method: 'POST', body }),
    createWarehouseReorderRule: (body) => request('/settings/warehouse-reorder-rules', { method: 'POST', body }),
    calculateWarehouseReorderRule: (body) => request('/settings/warehouse-reorder-rules/calculate', { method: 'POST', body }),
    createAdjustmentReasonCode: (body) => request('/settings/adjustment-reason-codes', { method: 'POST', body }),
    createCurrencyRate: (body) => request('/settings/currency-rates', { method: 'POST', body }),
    customRoles: () => request('/settings/custom-roles'),
    createCustomRole: (body) => request('/settings/custom-roles', { method: 'POST', body }),
    updateCustomRole: (id, body) => request(`/settings/custom-roles/${id}`, { method: 'PUT', body }),
    assignCustomRole: (body) => request('/settings/custom-role-assignments' + managementContextQuery(), { method: 'POST', body }),
    unassignCustomRole: (userId) => request(`/settings/custom-role-assignments/${userId}${managementContextQuery()}`, { method: 'DELETE' }),
    barcodeLookup: (barcode) => request('/items/barcode/lookup', { params: { barcode } }),
    scannerLookup: (code) => request('/scanner/lookup', { params: { code } }),
    createItemBarcode: (itemId, body) => request(`/items/${itemId}/barcodes`, { method: 'POST', body }),
    makeItemBarcodePrimary: (itemId, barcodeId) => request(`/items/${itemId}/barcodes/${barcodeId}/primary`, { method: 'POST' }),
    deleteItemBarcode: (itemId, barcodeId) => request(`/items/${itemId}/barcodes/${barcodeId}`, { method: 'DELETE' }),

    createSupplierQuick: (name) => request('/suppliers', { method: 'POST', body: { name, code: name.slice(0, 10).toUpperCase().replace(/\s+/g, '-') } }),

    // Warehouse structure
    createZone: (warehouseId, body) => request(`/warehouses/${warehouseId}/zones`, { method: 'POST', body }),
    updateZone: (zoneId, body) => request(`/zones/${zoneId}`, { method: 'PUT', body }),
    createBin: (warehouseId, body) => request(`/warehouses/${warehouseId}/bins`, { method: 'POST', body }),
    updateBin: (binId, body) => request(`/bins/${binId}`, { method: 'PUT', body }),
};

function managementContextQuery() {
    const params = new URLSearchParams(window.location.search);
    if (!params.has('central_member')) return '';
    return '?' + new URLSearchParams({central_org: params.get('central_org') || '', central_member: params.get('central_member') || ''});
}
