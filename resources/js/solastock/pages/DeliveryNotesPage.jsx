import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { useApiQuery } from '../hooks/useApiQuery.js';
import { api } from '../services/api.js';
import { Breadcrumbs, EmptyState } from '../components/ui.jsx';
import { useI18n } from '../i18n/context.jsx';

const TONE = { received: 'badge--live', cancelled: 'badge--muted' };

/** SolaInv's own delivery notes (no SolaCount connection). A note opens on its shipment, where it is printed, received or cancelled. */
export default function DeliveryNotesPage() {
    const { t } = useI18n();
    const [page, setPage] = useState(1);
    const { data, isLoading, error } = useApiQuery(['delivery-notes', page], () => api.deliveryNotes({ per_page: 50, page }), { fallback: [] });
    const rows = Array.isArray(data) ? data : (data?.data ?? []);
    const last = data?.meta?.last_page ?? 1;
    return (
        <section className="page index-page">
            <Breadcrumbs items={[{ label: t('deliveryNotes.title') }]} />
            <header className="page-head"><h1>{t('deliveryNotes.title')}</h1></header>
            <p className="muted">{t('deliveryNotes.intro')}</p>
            {error ? <p className="banner banner--warn" role="alert">{error.message}</p> : isLoading ? null : rows.length === 0
                ? <EmptyState title={t('deliveryNotes.emptyTitle')} hint={t('deliveryNotes.emptyHint')} /> : (
                <div className="index-table-scroll"><table className="data-table"><thead><tr>
                    <th>{t('deliveryNotes.number')}</th><th>{t('fulfillment.shipments.number')}</th><th>{t('deliveryNotes.customer')}</th><th>{t('fulfillment.common.date')}</th><th>{t('fulfillment.common.status')}</th>
                </tr></thead>
                <tbody>{rows.map((n) => (<tr key={n.id}>
                    <td><Link to={`/shipments/${n.shipment_id}`}><bdi>{n.number}</bdi></Link></td>
                    <td><bdi>{n.shipment_number ?? '—'}</bdi></td><td>{n.customer ?? '—'}</td><td>{n.note_date}</td>
                    <td><span className={`badge ${TONE[n.status] ?? 'badge--info'}`}>{t(`deliveryNotes.status.${n.status}`)}</span></td>
                </tr>))}</tbody></table></div>
            )}
            {last > 1 && <p className="pager">
                <button type="button" className="btn" disabled={page <= 1} onClick={() => setPage(page - 1)}>{t('deliveryNotes.previous')}</button>{' '}
                <span><bdi>{page} / {last}</bdi></span>{' '}
                <button type="button" className="btn" disabled={page >= last} onClick={() => setPage(page + 1)}>{t('deliveryNotes.next')}</button>
            </p>}
        </section>
    );
}
