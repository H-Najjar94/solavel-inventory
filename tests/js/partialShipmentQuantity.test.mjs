import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { en, ar } from '../../resources/js/solastock/i18n/fulfillmentPages.js';
import { en as settingsEn, ar as settingsAr } from '../../resources/js/solastock/i18n/settingsPages.js';

const page = readFileSync(new URL('../../resources/js/solastock/pages/ShipmentDetailPage.jsx', import.meta.url), 'utf8');
const NEW_KEYS = ['saveTraceability', 'qtyInvalid', 'qtyOverRemaining', 'qtyNothing', 'qtyFix', 'qtyFor', 'qtyOpen', 'deliveryNote']
    .map((k) => `fulfillment.shipmentDetail.${k}`);
const LOCALES = ['de', 'es', 'fr', 'it', 'pt', 'ru', 'tr', 'ur', 'zh'];

test('draft shipment lines have an editable, keyboard- and touch-friendly quantity input', () => {
    assert.match(page, /className="input qty-input" type="number" inputMode="decimal"/);
    assert.match(page, /aria-label=\{t\('fulfillment\.shipmentDetail\.qtyFor'/);
    assert.match(page, /aria-invalid=\{!!qtyProblem\(l\)\}/);
    assert.match(page, /e\.key === 'Enter'/);
    assert.doesNotMatch(page, /<td>\{l\.quantity\}<\/td>/, 'quantity must no longer be read-only text');
});

test('the saved lines send the edited quantity and drop zero lines; the server cap is shown, not replaced', () => {
    assert.match(page, /quantity: serial \? '1' : lineQty\(l\)/);
    assert.match(page, /Number\(lineQty\(l\)\) > 0/);
    assert.match(page, /order_remaining_entered_qty/);
    assert.match(page, /disabled=\{!gate\.allowed \|\| !captureComplete \|\| anyQtyProblem \|\| nothingToShip\}/);
});

test('the Delivery note action only renders from the server-provided link', () => {
    assert.match(page, /data\?\.delivery_note\?\.url/);
    assert.match(page, /rel="noopener noreferrer"/);
});

test('every new string exists in all 11 locales and Arabic uses the approved name', () => {
    for (const key of NEW_KEYS) {
        assert.ok(en[key]?.trim(), `en ${key}`);
        assert.ok(ar[key]?.trim(), `ar ${key}`);
        for (const locale of LOCALES) {
            const dict = JSON.parse(readFileSync(new URL(`../../resources/js/solastock/i18n/locales/${locale}.json`, import.meta.url), 'utf8'));
            assert.ok(String(dict[key] ?? '').trim(), `${locale} ${key}`);
        }
    }
    assert.equal(ar['fulfillment.shipmentDetail.deliveryNote'], 'سند تسليم');
    // placeholders survive translation
    for (const locale of LOCALES) {
        const dict = JSON.parse(readFileSync(new URL(`../../resources/js/solastock/i18n/locales/${locale}.json`, import.meta.url), 'utf8'));
        assert.match(dict['fulfillment.shipmentDetail.qtyOverRemaining'], /:max/, locale);
        assert.match(dict['fulfillment.shipmentDetail.qtyFor'], /:item/, locale);
    }
    assert.ok(settingsEn['settings.policy.protectReserved'] && settingsAr['settings.policy.protectReserved']);
});
