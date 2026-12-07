import { afterEach, describe, expect, it, vi } from 'vitest';
import { LoadError } from '../api';
import { cancelAppointment, fetchRescheduleDays, fetchRescheduleSlots, isActive, rescheduleAppointment, type ManagedAppointment } from './api';
import { readManageBootstrap } from './bootstrap';

const API = '/api/public/v1/b/Ab3dEf9hIjKl';

const APPOINTMENT: ManagedAppointment = {
    public_id: 'p1',
    status: 'confirmed',
    starts_at: '2026-12-08T10:00:00+02:00',
    ends_at: '2026-12-08T11:00:00+02:00',
    timezone: 'Europe/Kyiv',
    service: { id: 'svc', name: 'Манікюр' },
    addons: [{ id: 'add', name: 'Френч' }],
    staff: { id: 'stf', display_name: 'Олена' },
    show_staff: false,
    total_duration_min: 60,
    total_price_amount: 50000,
    currency: 'UAH',
    can_cancel: true,
    can_reschedule: true,
    tenant: { name: 'Олена Манікюр', booking_path: '/olena/book' },
    contacts: { phone: null, instagram: { username: 'olena', url: 'https://instagram.com/olena' }, viber: null },
};

function respond(status: number, body: unknown): ReturnType<typeof vi.fn> {
    const fetchMock = vi.fn(async () => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('cancel and reschedule', () => {
    it('posts the new start and returns the appointment after the change', async () => {
        const fetchMock = respond(200, { data: { ...APPOINTMENT, status: 'pending', starts_at: '2026-12-09T12:00:00+02:00' } });

        const outcome = await rescheduleAppointment(API, '2026-12-09T12:00:00+02:00');

        expect(outcome).toEqual({ kind: 'changed', appointment: expect.objectContaining({ status: 'pending', starts_at: '2026-12-09T12:00:00+02:00' }) });
        expect(fetchMock).toHaveBeenCalledWith(`${API}/reschedule`, expect.objectContaining({ method: 'POST', body: JSON.stringify({ start: '2026-12-09T12:00:00+02:00' }) }));
    });

    it('cancels', async () => {
        const fetchMock = respond(200, { data: { ...APPOINTMENT, status: 'cancelled', can_cancel: false, can_reschedule: false } });

        expect(await cancelAppointment(API)).toEqual({ kind: 'changed', appointment: expect.objectContaining({ status: 'cancelled' }) });
        expect(fetchMock).toHaveBeenCalledWith(`${API}/cancel`, expect.objectContaining({ method: 'POST' }));
    });

    it.each([
        [409, { code: 'slot_taken', alternatives: [{ start: 'a', end: 'b', staff_id: 's' }] }, { kind: 'slot_taken', alternatives: [{ start: 'a', end: 'b', staff_id: 's' }] }],
        [409, { code: 'slot_not_offered', alternatives: [] }, { kind: 'slot_not_offered', alternatives: [] }],
        [422, { code: 'invalid_status_transition', detail: 'Візит уже почався', appointment_status: 'confirmed' }, { kind: 'not_allowed', detail: 'Візит уже почався' }],
        [422, { code: 'invalid_status_transition' }, { kind: 'not_allowed', detail: null }],
        [404, { code: 'not_found' }, { kind: 'gone' }],
        [429, { code: 'too_many_requests' }, { kind: 'rate_limited' }],
        [500, { code: 'server_error' }, { kind: 'failed' }],
        [200, { data: { status: 'confirmed' } }, { kind: 'failed' }],
    ])('maps HTTP %i to an outcome', async (status, body, expected) => {
        respond(status, body);

        expect(await rescheduleAppointment(API, '2026-12-09T12:00:00+02:00')).toEqual(expected);
    });

    it('reports a lost connection', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => Promise.reject(new TypeError('Failed to fetch'))));

        expect(await cancelAppointment(API)).toEqual({ kind: 'network' });
    });
});

describe('reschedule windows', () => {
    it('asks for the days and slots of the appointment by period and date only', async () => {
        const fetchMock = respond(200, { data: { days: ['2026-12-08'] } });
        expect(await fetchRescheduleDays(API, '2026-12-01', '2026-12-31', new AbortController().signal)).toEqual(['2026-12-08']);
        expect(fetchMock).toHaveBeenCalledWith(`${API}/days?from=2026-12-01&to=2026-12-31`, expect.anything());

        const slotsMock = respond(200, { data: { slots: [{ start: 's', end: 'e' }] } });
        expect(await fetchRescheduleSlots(API, '2026-12-08', new AbortController().signal)).toEqual([{ start: 's', end: 'e' }]);
        expect(slotsMock).toHaveBeenCalledWith(`${API}/slots?date=2026-12-08`, expect.anything());
    });

    it('turns a refused selection into a readable reason', async () => {
        respond(422, { code: 'validation_failed', errors: { service: ['Ця послуга зараз недоступна для онлайн-запису.'] } });

        await expect(fetchRescheduleDays(API, '2026-12-01', '2026-12-31', new AbortController().signal)).rejects.toEqual(
            new LoadError('HTTP 422', 'Ця послуга зараз недоступна для онлайн-запису.'),
        );
    });
});

describe('bootstrap', () => {
    // Середовище Vitest — node: замість DOM лише getElementById, якого досить readManageBootstrap.
    const documentWith = (text: string | null) =>
        ({ getElementById: (id: string) => (text === null || id !== 'manage-bootstrap' ? null : { textContent: text }) }) as unknown as Document;

    it('reads the appointment, the API address and the horizon', () => {
        const boot = readManageBootstrap(documentWith(JSON.stringify({ api_url: API, rules: { horizon_days: 60 }, appointment: APPOINTMENT })));

        expect(boot?.api_url).toBe(API);
        expect(boot?.rules.horizon_days).toBe(60);
        expect(boot?.appointment.service.name).toBe('Манікюр');
    });

    it('rejects a bootstrap of another shape', () => {
        expect(readManageBootstrap(documentWith('{"api_url": 1}'))).toBeNull();
        expect(readManageBootstrap(documentWith('not json'))).toBeNull();
        expect(readManageBootstrap(documentWith(null))).toBeNull();
    });
});

describe('isActive', () => {
    it('treats only pending and confirmed appointments as active', () => {
        expect(isActive(APPOINTMENT)).toBe(true);
        expect(isActive({ ...APPOINTMENT, status: 'pending' })).toBe(true);
        expect(['completed', 'cancelled', 'declined', 'no_show'].map((status) => isActive({ ...APPOINTMENT, status: status as ManagedAppointment['status'] }))).toEqual([false, false, false, false]);
    });
});
