import { describe, expect, it } from 'vitest';
import type { Bootstrap } from './bootstrap';
import { addonQuote, availableAddons, defaultStaffId, discountPercent, normalizeSelection, quote, staffChoices } from './catalog';

// Студія як у demo:seed --studio: у Марії манікюр дорожчий, педикюру (і комбо) вона не робить, Френч — лише в Олени.
const offer = (service_id: string, duration_min: number, price_amount: number, regular_price_amount: number | null = null) => ({ service_id, duration_min, price_amount, regular_price_amount });

const STUDIO: Bootstrap = {
    api_url: '/api/public/v1/demo-studio',
    tenant: { name: 'Демо-студія', timezone: 'Europe/Kyiv', currency: 'UAH' },
    services: [
        { id: 'mani', kind: 'main', name: 'Манікюр', duration_min: 90, price_amount: 65000, price_is_from: false, addon_ids: ['french', 'removal'] },
        { id: 'pedi', kind: 'main', name: 'Педикюр', duration_min: 120, price_amount: 85000, price_is_from: false, addon_ids: [] },
        { id: 'combo', kind: 'combo', name: 'Манікюр + педикюр', duration_min: 210, price_amount: 135000, price_is_from: false, addon_ids: ['french'] },
    ],
    addons: [
        { id: 'french', name: 'Френч', duration_min: 20, price_amount: 15000, price_is_from: false },
        { id: 'removal', name: 'Зняття покриття', duration_min: 15, price_amount: 10000, price_is_from: false },
    ],
    staff: [
        { id: 'olena', display_name: 'Олена', offers: [offer('mani', 90, 65000), offer('pedi', 120, 85000), offer('combo', 210, 135000, 150000), offer('french', 20, 15000), offer('removal', 15, 10000)] },
        { id: 'maria', display_name: 'Марія', offers: [offer('mani', 90, 70000), offer('removal', 15, 10000)] },
    ],
    rules: { min_lead_minutes: 120, horizon_days: 60, any_staff: true },
    consent: { version: '2026-12-06' },
    phone: { operator_codes: ['67'] },
    turnstile: { site_key: null },
};

const SOLO: Bootstrap = { ...STUDIO, staff: [STUDIO.staff[0]!], rules: { ...STUDIO.rules, any_staff: false } };

describe('quote', () => {
    it('shows the cheapest price as «from» for any free master when the masters charge differently', () => {
        expect(quote(STUDIO, 'mani', [], null)).toEqual({ durationMin: 90, durationVaries: false, priceAmount: 65000, priceIsFrom: true, regularPriceAmount: null });
    });

    it('uses the chosen master\'s own price', () => {
        expect(quote(STUDIO, 'mani', [], 'maria')).toMatchObject({ priceAmount: 70000, priceIsFrom: false });
        expect(quote(STUDIO, 'mani', ['removal'], 'maria')).toMatchObject({ durationMin: 105, priceAmount: 80000, priceIsFrom: false });
    });

    it('prices a service the chosen master does not perform by those who do', () => {
        expect(quote(STUDIO, 'combo', [], 'maria')).toMatchObject({ priceAmount: 135000, priceIsFrom: false, regularPriceAmount: 150000 });
    });

    it('adds the addons to the combo discount base', () => {
        expect(quote(STUDIO, 'combo', ['french'], null)).toEqual({ durationMin: 230, durationVaries: false, priceAmount: 150000, priceIsFrom: false, regularPriceAmount: 165000 });
    });

    it('marks «from» for a service price set as «from»', () => {
        const boot = { ...SOLO, services: SOLO.services.map((s) => (s.id === 'pedi' ? { ...s, price_is_from: true } : s)) };

        expect(quote(boot, 'pedi', [], 'olena')).toMatchObject({ priceIsFrom: true });
    });

    it('is null when nobody performs the selection', () => {
        expect(quote(STUDIO, 'pedi', ['unknown'], null)).toBeNull();
        expect(quote({ ...STUDIO, staff: [STUDIO.staff[1]!] }, 'combo', [], null)).toBeNull();
    });
});

describe('selection', () => {
    it('defaults to any free master in a studio that allows it, otherwise to the first performer, and to the only master in solo', () => {
        expect(defaultStaffId(STUDIO, 'mani')).toBeNull();
        expect(defaultStaffId({ ...STUDIO, rules: { ...STUDIO.rules, any_staff: false } }, 'mani')).toBe('olena');
        expect(defaultStaffId(SOLO, 'mani')).toBe('olena');
    });

    it('offers only the masters who perform the service and the chosen addons', () => {
        expect(staffChoices(STUDIO, { serviceId: 'mani', addonIds: [], staffId: null }).map((s) => s.id)).toEqual(['olena', 'maria']);
        expect(staffChoices(STUDIO, { serviceId: 'mani', addonIds: ['french'], staffId: null }).map((s) => s.id)).toEqual(['olena']);
        expect(staffChoices(STUDIO, { serviceId: 'combo', addonIds: [], staffId: null }).map((s) => s.id)).toEqual(['olena']);
    });

    it('offers only the addons the chosen master can add', () => {
        expect(availableAddons(STUDIO, { serviceId: 'mani', addonIds: [], staffId: null }).map((a) => a.id)).toEqual(['french', 'removal']);
        expect(availableAddons(STUDIO, { serviceId: 'mani', addonIds: [], staffId: 'maria' }).map((a) => a.id)).toEqual(['removal']);
    });

    it('drops a master who does not perform the new service and the addons of another service', () => {
        expect(normalizeSelection(STUDIO, { serviceId: 'combo', addonIds: ['removal'], staffId: 'maria' })).toEqual({ serviceId: 'combo', addonIds: [], staffId: null });
        expect(normalizeSelection(STUDIO, { serviceId: 'mani', addonIds: ['french', 'removal'], staffId: 'maria' })).toEqual({ serviceId: 'mani', addonIds: ['removal'], staffId: 'maria' });
        expect(normalizeSelection(STUDIO, { serviceId: 'mani', addonIds: ['removal', 'french'], staffId: null })).toEqual({ serviceId: 'mani', addonIds: ['french', 'removal'], staffId: null });
    });

    it('never keeps «any free master» where it is not offered', () => {
        expect(normalizeSelection(SOLO, { serviceId: 'mani', addonIds: [], staffId: null }).staffId).toBe('olena');
    });

    it('quotes what an addon adds for the chosen master', () => {
        expect(addonQuote(STUDIO, { serviceId: 'mani', addonIds: [], staffId: null }, 'removal')).toMatchObject({ durationMin: 15, priceAmount: 10000, priceIsFrom: false });
        expect(addonQuote(STUDIO, { serviceId: 'mani', addonIds: [], staffId: 'maria' }, 'removal')).toMatchObject({ priceAmount: 10000, priceIsFrom: false });
        expect(addonQuote(STUDIO, { serviceId: 'mani', addonIds: [], staffId: null }, 'unknown')).toBeNull();
    });
});

describe('discountPercent', () => {
    it('is the rounded saving of a combo cheaper than its parts', () => {
        expect(discountPercent(quote(STUDIO, 'combo', [], null))).toBe(10);
        expect(discountPercent(quote(STUDIO, 'mani', [], null))).toBeNull();
        expect(discountPercent({ durationMin: 1, durationVaries: false, priceAmount: 100, priceIsFrom: false, regularPriceAmount: 100 })).toBeNull();
    });
});
