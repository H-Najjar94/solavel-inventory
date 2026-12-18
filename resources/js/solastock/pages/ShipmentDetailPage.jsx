import React, { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { useQueryClient } from '@tanstack/react-query';
import { useApiQuery } from '../hooks/useApiQuery.js';
import { api } from '../services/api.js';
import { useCanCreate } from '../hooks/useCanCreate.js';
import { useToast } from '../stores/toast.jsx';
import { Breadcrumbs, Skeleton, Tabs, EmptyState } from '../components/ui.jsx';
import { DocumentStatusBadge, LedgerPreview, ConfirmPostModal } from '../components/document.jsx';
import { LotSelector, SerialSelector, FefoHint, TraceabilityRequiredBadge } from '../components/traceability.jsx';
import { useItemTracking } from '../hooks/useItemTracking.js';
import { useI18n } from '../i18n/context.jsx';

export default function ShipmentDetailPage() {
    const { t } = useI18n();
    const { id } = useParams();
    const toast = useToast(); const qc = useQueryClient();
    const gate = useCanCreate('inventory.manage_shipments');
    const canReturn = useCanCreate('inventory.manage_returns');
    const canOverrideExpired = useCanCreate('inventory.override_expired_lot');
    const canOverrideQuarantine = useCanCreate('inventory.override_quarantine');
    const nav = useNavigate();
    const [tab, setTab] = useState('lines');
    const [confirmPost, setConfirmPost] = useState(false);
    const [picks, setPicks] = useState({}); // lineId -> {lot_id, serial_ids}
    const [qtys, setQtys] = useState({}); // lineId -> entered quantity being edited (partial shipment)
    const [overrides, setOverrides] = useState({ allow_expired_lot: false, allow_quarantined_lot: false });
    const [savingPicks, setSavingPicks] = useState(false);
    const [shipMeta, setShipMeta] = useState({});
    const [label, setLabel] = useState(null);

    const { data, isLoading, isMock } = useApiQuery(['shipment', id], () => api.shipment(id), { fallback: null });
    const s = data?.shipment;
    const [rc, setRc] = useState({ receiver_name: '', receiver_mobile: '', received_at: new Date().toISOString().slice(0, 10), exceptions: '' });
    const [cancelReason, setCancelReason] = useState('');
    const ledger = data?.ledger ?? [];
    const tracking = useItemTracking();
    const { data: ratesData } = useApiQuery(['shipment-rates', id], () => api.shipmentRates(id), { fallback: null, enabled: !!id });
    const { data: trackingData } = useApiQuery(['shipment-tracking', id], () => api.shipmentTracking(id), { fallback: null, enabled: !!id });
    const rates = ratesData?.rates ?? [];
    const carrierTracking = trackingData?.tracking ?? null;

    useEffect(() => {
        if (s?.lines) {
            setPicks(Object.fromEntries(s.lines.map((l) => [l.id, { lot_id: l.lot_id ?? null, serial_ids: l.serial_id ? [l.serial_id] : [] }])));
            setQtys(Object.fromEntries(s.lines.map((l) => [l.id, String(l.entered_qty ?? l.quantity ?? '')])));
            setShipMeta({
                carrier: s.carrier ?? 'SolaShip',
                carrier_service: s.carrier_service ?? 'standard',
                tracking_number: s.tracking_number ?? '',
                package_weight: s.package_weight ?? '',
                package_length: s.package_length ?? '',
                package_width: s.package_width ?? '',
                package_height: s.package_height ?? '',
                warranty_months: s.warranty_months ?? 12,
                ship_to: s.ship_to ?? { name: '', address: '', city: '', country: '' },
            });
            setLabel(s.label_payload ? { label: s.label_payload } : null);
        }
    }, [s]);

    if (isLoading) return <section className="page"><Skeleton /></section>;
    if (!s) return <section className="page"><Breadcrumbs items={[{ label: t('fulfillment.shipments.title', 'Shipments'), to: '/shipments' }, { label: t('fulfillment.common.notFound', 'Not found') }]} /><EmptyState title={t('fulfillment.common.unavailable', 'Unavailable')} hint={t('fulfillment.common.selectOrganization', 'Select an organization to load data.')} /></section>;

    const isDraft = s.status === 'draft';
    const offer = data?.standalone_delivery_note ?? null;
    const refreshNote = () => qc.invalidateQueries({ queryKey: ['shipment', id] });
    async function issueNote() {
        try {
            const r = await api.issueDeliveryNote(s.id);
            refreshNote();
            window.open(r?.data?.print_url ?? r?.print_url, '_blank', 'noopener');
        } catch (e) { toast.push(e.message, 'error'); }
    }
    async function saveReceipt(e) {
        e.preventDefault();
        try { await api.deliveryNoteReceipt(offer.note.id, rc); refreshNote(); } catch (err) { toast.push(err.message, 'error'); }
    }
    async function cancelNote(e) {
        e.preventDefault();
        try { await api.deliveryNoteCancel(offer.note.id, { reason: cancelReason.trim() }); setCancelReason(''); refreshNote(); } catch (err) { toast.push(err.message, 'error'); }
    }

    const lines = s.lines ?? [];

    // Partial shipment: quantity is editable per line; the server keeps the order cap (ordered - shipped - cancelled).
    const lineQty = (l) => (qtys[l.id] ?? String(l.entered_qty ?? l.quantity ?? ''));
    const lineMax = (l) => (l.order_remaining_entered_qty != null ? Number(l.order_remaining_entered_qty) : null);
    const qtyProblem = (l) => {
        if (tracking.tracksSerial(l.item_id)) return null; // one row per unit: change the selection instead
        const raw = lineQty(l);
        const n = Number(raw);
        if (raw === '' || Number.isNaN(n) || n < 0) return t('fulfillment.shipmentDetail.qtyInvalid', 'Enter a quantity of zero or more.');
        const max = lineMax(l);
        if (max !== null && n > max + 1e-9) return t('fulfillment.shipmentDetail.qtyOverRemaining', 'Only :max can still be shipped on this order line.', { max: String(max) });
        return null;
    };
    const shippedLines = lines.filter((l) => tracking.tracksSerial(l.item_id) || Number(lineQty(l)) > 0);
    const anyQtyProblem = lines.some((l) => qtyProblem(l));
    const nothingToShip = shippedLines.length === 0;
    const buildLines = () => shippedLines.map((l) => {
        const p = picks[l.id] ?? {};
        const serial = tracking.tracksSerial(l.item_id) && (p.serial_ids ?? []).length > 0;
        return {
            sales_order_line_id: l.sales_order_line_id, item_id: l.item_id, warehouse_id: l.warehouse_id, bin_id: l.bin_id,
            quantity: serial ? '1' : lineQty(l),
            lot_id: (p.lot_id ?? l.lot_id) || undefined,
            serial_id: serial ? p.serial_ids[0] : (l.serial_id || undefined),
        };
    });

    // Capture completeness gate: every tracked line must have its lot/serial chosen.
    const captureComplete = lines.every((l) => {
        const p = picks[l.id] ?? {};
        if (tracking.tracksSerial(l.item_id)) return (p.serial_ids ?? []).length === Number(l.quantity);
        if (tracking.tracksLot(l.item_id)) return !!p.lot_id;
        return true;
    });

    async function savePicks() {
        if (anyQtyProblem || nothingToShip) { toast.push(nothingToShip ? t('fulfillment.shipmentDetail.qtyNothing', 'Ship at least one line.') : t('fulfillment.shipmentDetail.qtyFix', 'Fix the highlighted quantities first.'), 'error'); return; }
        setSavingPicks(true);
        try {
            const payload = {
                shipment_number: s.shipment_number, sales_order_id: s.sales_order_id, warehouse_id: s.warehouse_id,
                ship_date: s.ship_date,
                carrier: shipMeta.carrier, carrier_service: shipMeta.carrier_service,
                tracking_number: shipMeta.tracking_number,
                ship_to: shipMeta.ship_to,
                package_weight: shipMeta.package_weight || undefined,
                package_length: shipMeta.package_length || undefined,
                package_width: shipMeta.package_width || undefined,
                package_height: shipMeta.package_height || undefined,
                warranty_months: shipMeta.warranty_months || undefined,
                lines: buildLines(),
            };
            await api.updateShipment(id, payload);
            toast.push(t('fulfillment.shipmentDetail.traceabilitySaved', 'Lot/serial selection saved.'), 'success');
            qc.invalidateQueries({ queryKey: ['shipment', id] });
        } catch (e) { toast.failure(e, e.message || t('fulfillment.shipmentDetail.traceabilitySaveFailed', 'The lot/serial selection could not be saved.')); }
        finally { setSavingPicks(false); }
    }

    async function saveShipping() {
        if (anyQtyProblem || nothingToShip) { toast.push(nothingToShip ? t('fulfillment.shipmentDetail.qtyNothing', 'Ship at least one line.') : t('fulfillment.shipmentDetail.qtyFix', 'Fix the highlighted quantities first.'), 'error'); return; }
        try {
            await api.updateShipment(id, {
                shipment_number: s.shipment_number, sales_order_id: s.sales_order_id, warehouse_id: s.warehouse_id,
                ship_date: s.ship_date,
                ...shipMeta,
                lines: buildLines(),
            });
            toast.push(t('fulfillment.shipmentDetail.shippingSaved', 'Shipping details saved.'), 'success');
            qc.invalidateQueries({ queryKey: ['shipment', id] });
            qc.invalidateQueries({ queryKey: ['shipment-rates', id] });
        } catch (e) { toast.failure(e, e.message || t('fulfillment.shipmentDetail.shippingSaveFailed', 'The shipping details could not be saved.')); }
    }

    async function generateLabel(serviceCode = null) {
        try {
            const res = await api.shipmentLabel(id, { service_code: serviceCode || shipMeta.carrier_service });
            setLabel(res.data);
            toast.push(t('fulfillment.shipmentDetail.labelGenerated', 'Shipping label generated.'), 'success');
            qc.invalidateQueries({ queryKey: ['shipment', id] });
            qc.invalidateQueries({ queryKey: ['shipment-tracking', id] });
        } catch (e) { toast.failure(e, e.message || t('fulfillment.shipmentDetail.labelFailed', 'The shipping label could not be generated.')); }
    }

    async function post() {
        try { await api.postShipment(id, overrides); toast.push(t('fulfillment.shipmentDetail.posted', 'Shipment posted — stock shipped OUT.'), 'success'); qc.invalidateQueries({ queryKey: ['shipment', id] });  return true; }
        catch (e) { toast.failure(e, e.message || t('fulfillment.shipmentDetail.postFailed', 'The shipment could not be posted.'));  return false; }
    }

    const setPick = (lineId, patch) => setPicks((p) => ({ ...p, [lineId]: { ...(p[lineId] ?? {}), ...patch } }));
    const trackingEventLabel = (event) => {
        if (event.status === 'label_created') return t('fulfillment.trackingEvent.labelCreated', 'Label :tracking created', { tracking: carrierTracking?.tracking_number ?? '' });
        if (event.status === 'in_transit') return t('fulfillment.trackingEvent.handedToCarrier', 'Shipment handed to carrier');
        return event.message;
    };

    return (
        <section className="page">
            <Breadcrumbs items={[{ label: t('fulfillment.shipments.title', 'Shipments'), to: '/shipments' }, { label: s.shipment_number }]} />
            <header className="page-head"><h1>{s.shipment_number}</h1><DocumentStatusBadge status={s.status} />{isMock && <span className="badge badge--warn">{t('fulfillment.common.sampleData', 'Sample data')}</span>}</header>

            <div className="panel"><dl className="kv">
                <dt>{t('fulfillment.common.salesOrder', 'Sales order')}</dt><dd><Link to={`/sales-orders/${s.sales_order_id}`}>{s.sales_order_number ?? <bdi>#{s.sales_order_id}</bdi>}</Link></dd>
                <dt>{t('fulfillment.shipmentDetail.shipDate', 'Ship date')}</dt><dd>{s.ship_date}</dd>
                <dt>{t('fulfillment.common.warehouse', 'Warehouse')}</dt><dd>{s.warehouse_name ?? <bdi>#{s.warehouse_id}</bdi>}</dd>
                <dt>{t('fulfillment.common.carrier', 'Carrier')}</dt><dd>{s.carrier ?? '—'} {s.carrier_service && <span className="muted">· {t(`fulfillment.service.${s.carrier_service}`, s.carrier_service)}</span>}</dd>
                <dt>{t('fulfillment.common.trackingNumber', 'Tracking #')}</dt><dd>{s.tracking_number ?? '—'}</dd>
                <dt>{t('fulfillment.shipmentDetail.label', 'Label')}</dt><dd>{s.label_number ?? '—'} {s.label_status && <span className="badge badge--demo">{t(`fulfillment.labelStatus.${s.label_status}`, s.label_status)}</span>}</dd>
            </dl></div>

            <Tabs tabs={[{ key: 'lines', label: t('fulfillment.common.lines', 'Lines') }, { key: 'shipping', label: t('fulfillment.common.carrier', 'Carrier') }, { key: 'tracking', label: t('fulfillment.shipmentDetail.tracking', 'Tracking') }, { key: 'ledger', label: t('fulfillment.shipmentDetail.ledgerResult', 'Ledger result') }]} active={tab} onChange={setTab} />
            {tab === 'lines' && <div className="panel"><table className="data-table">
                <thead><tr><th>{t('fulfillment.common.item', 'Item')}</th><th>{t('fulfillment.shipmentDetail.shipQuantity', 'Ship qty')}</th><th>{t('fulfillment.common.traceability', 'Lot / Serial')}</th><th>{t('fulfillment.shipmentDetail.selected', 'Selected')}</th></tr></thead>
                <tbody>{lines.map((l) => {
                    const p = picks[l.id] ?? {};
                    const tr = tracking.trackingOf(l.item_id);
                    const selCount = tracking.tracksSerial(l.item_id) ? (p.serial_ids ?? []).length : (p.lot_id ? 1 : 0);
                    return (
                        <tr key={l.id}>
                            <td>{l.item_name ?? <bdi>#{l.item_id}</bdi>}{l.item_sku && <span className="muted"> · <bdi>{l.item_sku}</bdi></span>} <TraceabilityRequiredBadge trackingType={tr.tracking_type} tracksExpiry={tr.tracks_expiry} /></td>
                            <td className="qty-cell">
                                {isDraft && !tracking.tracksSerial(l.item_id) ? (
                                    <>
                                        <input className="input qty-input" type="number" inputMode="decimal" min="0" step="any" max={lineMax(l) ?? undefined}
                                            value={lineQty(l)} aria-label={t('fulfillment.shipmentDetail.qtyFor', 'Quantity to ship for :item', { item: l.item_name ?? l.item_sku ?? l.item_id })}
                                            aria-invalid={!!qtyProblem(l)} aria-describedby={`qty-hint-${l.id}`} disabled={!gate.allowed}
                                            onChange={(e) => setQtys((q) => ({ ...q, [l.id]: e.target.value }))}
                                            onKeyDown={(e) => { if (e.key === 'Enter' && gate.allowed) { e.preventDefault(); savePicks(); } }} />
                                        <div id={`qty-hint-${l.id}`} className={qtyProblem(l) ? 'field-error' : 'muted'} role={qtyProblem(l) ? 'alert' : undefined}>
                                            {qtyProblem(l) ?? (lineMax(l) !== null ? t('fulfillment.shipmentDetail.qtyOpen', 'Open on order: :max', { max: String(lineMax(l)) }) : '')}
                                        </div>
                                    </>
                                ) : (isDraft ? l.quantity : (l.entered_qty ?? l.quantity))}
                            </td>
                            <td>
                                {(!tr.tracking_type || tr.tracking_type === 'none') && <span className="muted">—</span>}
                                {isDraft ? (
                                    <div className="trace-cell">
                                        {tracking.tracksLot(l.item_id) && <>
                                            <LotSelector itemId={l.item_id} warehouseId={s.warehouse_id} value={p.lot_id} onChange={(v) => setPick(l.id, { lot_id: v })} />
                                            {tracking.tracksExpiry(l.item_id) && <FefoHint itemId={l.item_id} warehouseId={s.warehouse_id} quantity={l.quantity} selectedLotId={p.lot_id} onApply={(sg) => setPick(l.id, { lot_id: sg.lot_id })} />}
                                        </>}
                                        {tracking.tracksSerial(l.item_id) && <SerialSelector itemId={l.item_id} warehouseId={s.warehouse_id} value={p.serial_ids ?? []} expectedQty={Number(l.quantity)} onChange={(ids) => setPick(l.id, { serial_ids: ids })} />}
                                    </div>
                                ) : (
                                    <span>{l.lot_id ? t('fulfillment.common.lotReference', 'Lot #:reference', { reference: l.lot_id }) : ''}{l.lot_id && l.serial_id ? ' · ' : ''}{l.serial_id ? t('fulfillment.common.serialReference', 'Serial #:reference', { reference: l.serial_id }) : ''}{!l.lot_id && !l.serial_id ? '—' : ''}</span>
                                )}
                            </td>
                            <td>{selCount}</td>
                        </tr>
                    );
                })}</tbody>
            </table></div>}
            {tab === 'ledger' && <div className="panel"><LedgerPreview rows={ledger} /></div>}
            {tab === 'shipping' && <div className="panel">
                <div className="fg4">
                    <label className="field"><span className="field-label">{t('fulfillment.common.carrier', 'Carrier')}</span><input className="input" value={shipMeta.carrier ?? ''} onChange={(e) => setShipMeta({ ...shipMeta, carrier: e.target.value })} disabled={!isDraft} /></label>
                    <label className="field"><span className="field-label">{t('fulfillment.shipmentDetail.service', 'Service')}</span><select className="input" value={shipMeta.carrier_service ?? 'standard'} onChange={(e) => setShipMeta({ ...shipMeta, carrier_service: e.target.value })} disabled={!isDraft}>
                        <option value="standard">{t('fulfillment.service.standard', 'Standard ground')}</option><option value="express">{t('fulfillment.service.express', 'Express')}</option><option value="freight">{t('fulfillment.service.freight', 'Freight')}</option>
                    </select></label>
                    <label className="field"><span className="field-label">{t('fulfillment.common.trackingNumber', 'Tracking #')}</span><input className="input" value={shipMeta.tracking_number ?? ''} onChange={(e) => setShipMeta({ ...shipMeta, tracking_number: e.target.value })} disabled={!isDraft} /></label>
                    <label className="field"><span className="field-label">{t('fulfillment.shipmentDetail.warrantyMonths', 'Warranty months')}</span><input className="input" type="number" min="0" max="120" value={shipMeta.warranty_months ?? 12} onChange={(e) => setShipMeta({ ...shipMeta, warranty_months: e.target.value })} disabled={!isDraft} /></label>
                    <label className="field"><span className="field-label">{t('fulfillment.shipmentDetail.weight', 'Weight')}</span><input className="input" type="number" step="0.0001" value={shipMeta.package_weight ?? ''} onChange={(e) => setShipMeta({ ...shipMeta, package_weight: e.target.value })} disabled={!isDraft} /></label>
                    <label className="field"><span className="field-label">{t('fulfillment.shipmentDetail.length', 'Length')}</span><input className="input" type="number" step="0.0001" value={shipMeta.package_length ?? ''} onChange={(e) => setShipMeta({ ...shipMeta, package_length: e.target.value })} disabled={!isDraft} /></label>
                    <label className="field"><span className="field-label">{t('fulfillment.shipmentDetail.width', 'Width')}</span><input className="input" type="number" step="0.0001" value={shipMeta.package_width ?? ''} onChange={(e) => setShipMeta({ ...shipMeta, package_width: e.target.value })} disabled={!isDraft} /></label>
                    <label className="field"><span className="field-label">{t('fulfillment.shipmentDetail.height', 'Height')}</span><input className="input" type="number" step="0.0001" value={shipMeta.package_height ?? ''} onChange={(e) => setShipMeta({ ...shipMeta, package_height: e.target.value })} disabled={!isDraft} /></label>
                </div>
                <div className="fg2">
                    <label className="field"><span className="field-label">{t('fulfillment.shipmentDetail.shipTo', 'Ship to')}</span><input className="input" value={shipMeta.ship_to?.name ?? ''} onChange={(e) => setShipMeta({ ...shipMeta, ship_to: { ...(shipMeta.ship_to ?? {}), name: e.target.value } })} disabled={!isDraft} /></label>
                    <label className="field"><span className="field-label">{t('fulfillment.shipmentDetail.address', 'Address')}</span><input className="input" value={shipMeta.ship_to?.address ?? ''} onChange={(e) => setShipMeta({ ...shipMeta, ship_to: { ...(shipMeta.ship_to ?? {}), address: e.target.value } })} disabled={!isDraft} /></label>
                </div>
                {isDraft && <button className="btn" disabled={!gate.allowed} onClick={saveShipping}>{t('fulfillment.shipmentDetail.saveShipping', 'Save shipping details')}</button>}
                <h3>{t('fulfillment.shipmentDetail.rates', 'Rates')}</h3>
                <div className="report-grid">
                    {rates.map((r) => <div className="widget-card" key={r.service_code}>
                        <div className="widget-card-label">{t(`fulfillment.service.${r.service_code}`, r.service_name)}</div>
                        <div className="widget-card-value">{r.amount} {r.currency}</div>
                        <div className="muted">{t('fulfillment.shipmentDetail.estimatedDays', ':count days', { count: r.estimated_days })}</div>
                        <button className="btn btn--sm" disabled={!gate.allowed} onClick={() => generateLabel(r.service_code)}>{t('fulfillment.shipmentDetail.useRate', 'Use rate & label')}</button>
                    </div>)}
                </div>
                {(label?.label || s.label_payload) && <div className="label-card shipping-label">
                    <strong>{(label?.label ?? s.label_payload).carrier} {t(`fulfillment.service.${(label?.label ?? s.label_payload).service_code}`, (label?.label ?? s.label_payload).service_name)}</strong>
                    <span>{s.shipment_number}</span>
                    <code>{(label?.label ?? s.label_payload).tracking_number}</code>
                    <span className="qr-preview" dangerouslySetInnerHTML={{ __html: (label?.label ?? s.label_payload).qr_svg }} />
                </div>}
            </div>}
            {tab === 'tracking' && <div className="panel">
                {!carrierTracking ? <EmptyState title={t('fulfillment.shipmentDetail.noTrackingTitle', 'No tracking yet')} hint={t('fulfillment.shipmentDetail.noTrackingHint', 'Generate a label to create tracking.')} /> : <>
                    <dl className="kv"><dt>{t('fulfillment.common.carrier', 'Carrier')}</dt><dd>{carrierTracking.carrier}</dd><dt>{t('fulfillment.common.trackingNumber', 'Tracking #')}</dt><dd>{carrierTracking.tracking_number}</dd><dt>{t('fulfillment.common.status', 'Status')}</dt><dd>{t(`fulfillment.trackingStatus.${carrierTracking.status}`, carrierTracking.status)}</dd></dl>
                    <table className="data-table"><thead><tr><th>{t('fulfillment.shipmentDetail.time', 'Time')}</th><th>{t('fulfillment.common.status', 'Status')}</th><th>{t('fulfillment.shipmentDetail.event', 'Event')}</th></tr></thead>
                    <tbody>{(carrierTracking.events ?? []).map((e, i) => <tr key={i}><td>{e.occurred_at}</td><td>{t(`fulfillment.trackingStatus.${e.status}`, e.status)}</td><td>{trackingEventLabel(e)}</td></tr>)}</tbody></table>
                </>}
            </div>}

            {isDraft && (
                <div className="panel">
                    <h3>{t('fulfillment.shipmentDetail.overrideControls', 'Override controls')}</h3>
                    <label className="trace-override"><input type="checkbox" disabled={!canOverrideExpired.allowed}
                        checked={overrides.allow_expired_lot} onChange={(e) => setOverrides({ ...overrides, allow_expired_lot: e.target.checked })} />
                        {t('fulfillment.shipmentDetail.allowExpired', 'Allow shipping expired lots')} {!canOverrideExpired.allowed && <span className="muted">{t('fulfillment.common.noPermission', '(no permission)')}</span>}</label>
                    <label className="trace-override"><input type="checkbox" disabled={!canOverrideQuarantine.allowed}
                        checked={overrides.allow_quarantined_lot} onChange={(e) => setOverrides({ ...overrides, allow_quarantined_lot: e.target.checked })} />
                        {t('fulfillment.shipmentDetail.allowQuarantined', 'Allow shipping quarantined/recalled lots')} {!canOverrideQuarantine.allowed && <span className="muted">{t('fulfillment.common.noPermission', '(no permission)')}</span>}</label>
                </div>
            )}

            <div className="doc-actions">
                {isDraft && <button className="btn" disabled={!gate.allowed || savingPicks || anyQtyProblem || nothingToShip} onClick={savePicks}>{savingPicks ? t('fulfillment.common.saving', 'Saving…') : t('fulfillment.shipmentDetail.saveTraceability', 'Save lot/serial')}</button>}
                {isDraft && <button className="btn btn--primary" disabled={!gate.allowed || !captureComplete || anyQtyProblem || nothingToShip} title={captureComplete ? '' : t('fulfillment.shipmentDetail.captureFirst', 'Complete lot/serial capture first')} onClick={() => setConfirmPost(true)}>{t('fulfillment.shipmentDetail.postShipment', 'Post shipment')}</button>}
                {s.reversed_at && <span className="badge badge--demo">{t('fulfillment.shipmentDetail.reversedByReturn', 'Reversed by return #:reference', { reference: s.reversal_sales_return_id })}</span>}
                {offer?.can_issue && (
                    <button className="btn" disabled={!gate.allowed} onClick={issueNote}>{t('fulfillment.shipmentDetail.deliveryNote', 'Delivery note')}</button>
                )}
                {data?.delivery_note?.url && <a className="btn" href={data.delivery_note.url} target="_blank" rel="noopener noreferrer">{t('fulfillment.shipmentDetail.deliveryNote', 'Delivery note')}</a>}
                {s.status === 'posted' && !s.reversed_at && <button className="btn" disabled={!canReturn.allowed} onClick={() => nav(`/sales-returns/new?shipment_id=${s.id}`)}>{t('fulfillment.shipmentDetail.createReversal', 'Create source reversal')}</button>}
            </div>
            {offer?.note && (
                <div className="card dn-card" style={{ marginTop: 12 }}>
                    <div className="doc-actions">
                        <strong><bdi>{offer.note.number}</bdi></strong>
                        {offer.note.status === 'cancelled' && <span className="badge badge--demo">{t('fulfillment.shipmentDetail.dn.cancelled', 'Cancelled')}{offer.note.replaced_by_number ? ` · ${t('fulfillment.shipmentDetail.dn.replacedBy', 'Replaced by :number', { number: offer.note.replaced_by_number })}` : ''}</span>}
                        {offer.note.receiver_name && <span className="muted">{t('fulfillment.shipmentDetail.dn.received', 'Received by :name', { name: offer.note.receiver_name })}</span>}
                        <a className="btn" href={offer.note.print_url} target="_blank" rel="noopener noreferrer">{t('fulfillment.shipmentDetail.dn.print', 'Print')}</a>
                    </div>
                    {offer.note.can_receive && (
                        <form className="form-grid" style={{ marginTop: 8 }} onSubmit={saveReceipt}>
                            <label>{t('fulfillment.shipmentDetail.dn.receiverName', 'Receiver name')}<input className="input" required maxLength={160} value={rc.receiver_name} onChange={(e) => setRc({ ...rc, receiver_name: e.target.value })} /></label>
                            <label>{t('fulfillment.shipmentDetail.dn.receiverMobile', 'Mobile')}<input className="input" type="tel" dir="ltr" maxLength={40} value={rc.receiver_mobile} onChange={(e) => setRc({ ...rc, receiver_mobile: e.target.value })} /></label>
                            <label>{t('fulfillment.shipmentDetail.dn.receivedAt', 'Date received')}<input className="input" type="date" required value={rc.received_at} onChange={(e) => setRc({ ...rc, received_at: e.target.value })} /></label>
                            <label>{t('fulfillment.shipmentDetail.dn.exceptions', 'Exceptions, shortages or damaged goods')}<textarea className="input" rows={2} maxLength={2000} value={rc.exceptions} onChange={(e) => setRc({ ...rc, exceptions: e.target.value })} /></label>
                            <div className="doc-actions"><button className="btn btn--primary" type="submit" disabled={!gate.allowed}>{t('fulfillment.shipmentDetail.dn.save', 'Save receipt')}</button></div>
                        </form>
                    )}
                    {offer.note.can_cancel && (
                        <form className="form-grid" style={{ marginTop: 8 }} onSubmit={cancelNote}>
                            <label>{t('fulfillment.shipmentDetail.dn.cancelReason', 'Reason for cancellation')}<input className="input" required minLength={3} maxLength={500} value={cancelReason} onChange={(e) => setCancelReason(e.target.value)} /></label>
                            <div className="doc-actions"><button className="btn" type="submit" disabled={!gate.allowed || cancelReason.trim().length < 3}>{t('fulfillment.shipmentDetail.dn.confirmCancel', 'Confirm cancellation')}</button></div>
                        </form>
                    )}
                </div>
            )}
            {isDraft && !captureComplete && <p className="muted">{t('fulfillment.shipmentDetail.captureRequired', 'Select lot/serial for every tracked line before posting.')}</p>}
            <ConfirmPostModal open={confirmPost} name={t('fulfillment.shipmentDetail.confirmPostName', 'shipment')}
                onConfirm={async () => { if (await post()) setConfirmPost(false); }} onCancel={() => setConfirmPost(false)} />
        </section>
    );
}
