import { afterEach, describe, expect, it, vi } from 'vitest';
import { createBooking, fetchDays, LoadError, newIdempotencyKey, type BookingRequest } from './api';
import { readBootstrap } from './bootstrap';

const API = '/api/public/v1/demo';

const BODY: BookingRequest = {
    service_id: 'svc',
    staff_id: 'stf',
    start: '2026-12-08T10:00:00+02:00',
    name: 'Ірина',
    phone: '+380671234567',
    consent: { document_version: '2026-12-06' },
    src: 'qr',
    turnstile_token: 'XXXX.DUMMY.TOKEN.XXXX',
};

function respond(status: number, body: unknown): ReturnType<typeof vi.fn> {
    const fetchMock = vi.fn(async () => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/problem+json' } }));
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('createBooking', () => {
    it('sends the idempotency key and returns the created booking', async () => {
        const booking = {
            public_id: 'p1',
            status: 'confirmed',
            starts_at: '2026-12-08T10:00:00+02:00',
            ends_at: '2026-12-08T11:30:00+02:00',
            timezone: 'Europe/Kyiv',
            staff: { id: 'stf', display_name: 'Олена' },
            service: { id: 'svc', name: 'Манікюр' },
            total_duration_min: 90,
            total_price_amount: 65000,
            currency: 'UAH',
            manage_url: 'https://example.ua/b/Ab3dEf9hIjKl',
            telegram_link: null,
        };
        const fetchMock = respond(201, { data: booking });

        const outcome = await createBooking(API, BODY, 'key-1');

        expect(outcome).toEqual({ kind: 'created', booking: expect.objectContaining({ public_id: 'p1', status: 'confirmed', manage_url: booking.manage_url }) });
        const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
        expect(url).toBe(`${API}/bookings`);
        expect(init.method).toBe('POST');
        expect(init.headers).toMatchObject({ 'Idempotency-Key': 'key-1', Accept: 'application/json', 'Content-Type': 'application/json' });
        expect(JSON.parse(String(init.body))).toEqual(BODY);
    });

    it('maps problem+json answers to outcomes', async () => {
        const alternatives = [{ start: '2026-12-08T12:00:00+02:00', end: '2026-12-08T13:30:00+02:00', staff_id: 'stf' }];
        respond(409, { code: 'slot_taken', status: 409, alternatives });
        expect(await createBooking(API, BODY, 'k')).toEqual({ kind: 'slot_taken', alternatives });

        respond(409, { code: 'slot_not_offered', status: 409, alternatives });
        expect(await createBooking(API, BODY, 'k')).toEqual({ kind: 'slot_not_offered', alternatives });

        const contacts = { phone: '+380671234567', instagram: null, viber: { url: 'viber://chat?number=%2B380671234567' } };
        respond(422, { code: 'contact_master', status: 422, contacts });
        expect(await createBooking(API, BODY, 'k')).toEqual({ kind: 'contact_master', contacts });

        respond(422, { code: 'validation_failed', status: 422, errors: { turnstile_token: ['Не вдалося…'] } });
        expect(await createBooking(API, BODY, 'k')).toEqual({ kind: 'invalid', errors: { turnstile_token: ['Не вдалося…'] } });

        respond(422, { code: 'idempotency_key_reuse', status: 422 });
        expect(await createBooking(API, BODY, 'k')).toEqual({ kind: 'failed' });

        respond(429, { code: 'too_many_requests', status: 429 });
        expect(await createBooking(API, BODY, 'k')).toEqual({ kind: 'rate_limited' });

        respond(503, { code: 'service_unavailable', status: 503 });
        expect(await createBooking(API, BODY, 'k')).toEqual({ kind: 'unavailable' });

        respond(500, 'oops');
        expect(await createBooking(API, BODY, 'k')).toEqual({ kind: 'failed' });
    });

    it('reports a dropped connection separately (the same key is reused for the retry)', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => Promise.reject(new TypeError('Failed to fetch'))));

        expect(await createBooking(API, BODY, 'k')).toEqual({ kind: 'network' });
    });
});

describe('fetchDays', () => {
    it('passes the query and returns the dates', async () => {
        const fetchMock = respond(200, { data: { days: ['2026-12-08', '2026-12-09'] } });

        const days = await fetchDays(API, { service: 's', staff: 't', from: '2026-12-06', to: '2026-12-31' }, new AbortController().signal);

        expect(days).toEqual(['2026-12-08', '2026-12-09']);
        expect(fetchMock.mock.calls[0]?.[0]).toBe(`${API}/availability/days?service=s&staff=t&from=2026-12-06&to=2026-12-31`);
    });

    it('fails with LoadError on an error answer', async () => {
        respond(422, { code: 'validation_failed', errors: { service: ['…'] } });

        await expect(fetchDays(API, { service: 's', staff: 't', from: 'a', to: 'b' }, new AbortController().signal)).rejects.toBeInstanceOf(LoadError);
    });
});

describe('newIdempotencyKey', () => {
    it('is a fresh UUID v4 every time', () => {
        const a = newIdempotencyKey();

        expect(a).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
        expect(newIdempotencyKey()).not.toBe(a);
    });
});

describe('readBootstrap', () => {
    const doc = (text: string | null) => ({ getElementById: () => (text === null ? null : { textContent: text }) }) as unknown as Document;
    const valid = {
        api_url: API,
        tenant: { name: 'Олена', timezone: 'Europe/Kyiv', currency: 'UAH' },
        services: [{ id: 's', name: 'Манікюр', duration_min: 90, price_amount: 65000, price_is_from: false }],
        staff: [{ id: 't', display_name: 'Олена' }],
        rules: { min_lead_minutes: 120, horizon_days: 60 },
        consent: { version: '2026-12-06' },
        phone: { operator_codes: ['67'] },
        turnstile: { site_key: null },
    };

    it('parses the server bootstrap', () => {
        expect(readBootstrap(doc(JSON.stringify(valid)))).toEqual(valid);
    });

    it('rejects a missing, broken or empty bootstrap', () => {
        expect(readBootstrap(doc(null))).toBeNull();
        expect(readBootstrap(doc('{'))).toBeNull();
        expect(readBootstrap(doc(JSON.stringify({ ...valid, services: [] })))).toBeNull();
        expect(readBootstrap(doc(JSON.stringify({ ...valid, rules: {} })))).toBeNull();
    });
});
