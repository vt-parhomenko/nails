// Публічний API сторінки запису (арх. 7.5, як реалізовано — 7.13): вільні дні, вікна дня й створення запису.
// Помилки сервер віддає як application/problem+json з полем code (арх. 7.11).
import * as z from 'zod/mini';

/** Запит, що не відповів за цей час, вважаємо обривом зв'язку. */
const TIMEOUT_MS = 15_000;

export const slotSchema = z.object({ start: z.string(), end: z.string() });

export const daysSchema = z.object({ data: z.object({ days: z.array(z.string()) }) });

export const slotsSchema = z.object({ data: z.object({ slots: z.array(slotSchema) }) });

const bookingSchema = z.object({
    data: z.object({
        public_id: z.string(),
        status: z.enum(['confirmed', 'pending']),
        starts_at: z.string(),
        ends_at: z.string(),
        staff: z.object({ id: z.string(), display_name: z.string() }),
        service: z.object({ id: z.string(), name: z.string() }),
        addons: z.optional(z.array(z.object({ id: z.string(), name: z.string() }))),
        total_price_amount: z.int(),
        currency: z.string(),
        manage_url: z.string(),
    }),
});

export const contactsSchema = z.object({
    phone: z.nullable(z.string()),
    instagram: z.nullable(z.object({ username: z.string(), url: z.string() })),
    viber: z.nullable(z.object({ url: z.string() })),
});

export const problemSchema = z.looseObject({
    code: z.optional(z.string()),
    errors: z.optional(z.record(z.string(), z.array(z.string()))),
    alternatives: z.optional(z.array(z.object({ start: z.string(), end: z.string(), staff_id: z.string() }))),
    contacts: z.optional(contactsSchema),
});

export type Slot = z.infer<typeof slotSchema>;
export type Booking = z.infer<typeof bookingSchema>['data'];
export type MasterContacts = z.infer<typeof contactsSchema>;
export type Alternative = { start: string; end: string; staff_id: string };

export type BookingRequest = {
    service_id: string;
    /** Додаткові послуги в порядку послуги. */
    addon_ids: string[];
    /** null — «будь-який вільний майстер»: сервер призначить сам (арх. 6.4). */
    staff_id: string | null;
    start: string;
    name: string;
    phone: string;
    consent: { document_version: string };
    src: string | null;
    turnstile_token: string;
};

export type BookingOutcome =
    | { kind: 'created'; booking: Booking }
    | { kind: 'slot_taken'; alternatives: Alternative[] }
    | { kind: 'slot_not_offered'; alternatives: Alternative[] }
    | { kind: 'contact_master'; contacts: MasterContacts | null }
    | { kind: 'invalid'; errors: Record<string, string[]> }
    | { kind: 'rate_limited' }
    | { kind: 'unavailable' }
    | { kind: 'network' }
    | { kind: 'failed' };

/**
 * Помилка завантаження днів чи вікон. Без reason — збій мережі чи сервера: острівець пропонує «Спробувати ще раз».
 * З reason — сервер відхилив вибір (422, наприклад «Оберіть майстра»): повтор не допоможе, показуємо текст сервера.
 */
export class LoadError extends Error {
    constructor(
        message: string,
        readonly reason: string | null = null,
    ) {
        super(message);
    }
}

/** Запит днів і вікон: вибір клієнта; staff null — «будь-який вільний». */
export type AvailabilityQuery = { service: string; addons: readonly string[]; staff: string | null };

/** UUID v4 для Idempotency-Key. crypto.randomUUID є лише в безпечному контексті (HTTPS), getRandomValues — скрізь. */
export function newIdempotencyKey(): string {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = ((bytes[6] ?? 0) & 0x0f) | 0x40;
    bytes[8] = ((bytes[8] ?? 0) & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export async function send(url: string, init: RequestInit, signal?: AbortSignal): Promise<Response> {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), TIMEOUT_MS);
    const abort = (): void => controller.abort();
    signal?.addEventListener('abort', abort);

    try {
        return await fetch(url, { ...init, signal: controller.signal, headers: { Accept: 'application/json', ...init.headers } });
    } finally {
        clearTimeout(timer);
        signal?.removeEventListener('abort', abort);
    }
}

export async function readJson(response: Response): Promise<unknown> {
    try {
        return await response.json();
    } catch {
        return null;
    }
}

export async function load<T>(url: string, schema: z.ZodMiniType<T>, signal: AbortSignal): Promise<T> {
    let response: Response;

    try {
        response = await send(url, { method: 'GET' }, signal);
    } catch (error) {
        throw new LoadError(String(error));
    }

    const json = await readJson(response);
    const parsed = schema.safeParse(json);

    if (!response.ok || !parsed.success) {
        throw new LoadError(`HTTP ${response.status}`, response.status === 422 ? selectionProblem(json) : null);
    }

    return parsed.data;
}

/** Текст 422 вибору (errors.service|addons|staff) з problem+json. */
function selectionProblem(json: unknown): string | null {
    const problem = problemSchema.safeParse(json);

    if (!problem.success) {
        return null;
    }

    const errors = problem.data.errors ?? {};

    return errors.staff?.[0] ?? errors.addons?.[0] ?? errors.service?.[0] ?? null;
}

function availabilityParams(query: AvailabilityQuery, extra: Record<string, string>): string {
    const params = new URLSearchParams({ service: query.service });
    query.addons.forEach((id) => params.append('addons[]', id));

    if (query.staff !== null) {
        params.set('staff', query.staff);
    }

    Object.entries(extra).forEach(([key, value]) => params.set(key, value));

    return params.toString();
}

/** Дати періоду [from, to], де для вибору є хоча б одне вікно. */
export async function fetchDays(apiUrl: string, query: AvailabilityQuery & { from: string; to: string }, signal: AbortSignal): Promise<string[]> {
    const response = await load(`${apiUrl}/availability/days?${availabilityParams(query, { from: query.from, to: query.to })}`, daysSchema, signal);

    return response.data.days;
}

/** Вікна дня: початок і кінець у зсуві часового поясу тенанта (для «будь-якого» — за тривалістю призначеного майстра). */
export async function fetchSlots(apiUrl: string, query: AvailabilityQuery & { date: string }, signal: AbortSignal): Promise<Slot[]> {
    const response = await load(`${apiUrl}/availability/slots?${availabilityParams(query, { date: query.date })}`, slotsSchema, signal);

    return response.data.slots;
}

/** POST /bookings. Новий idempotencyKey — на кожну нову спробу; той самий — лише для повтору після обриву зв'язку. */
export async function createBooking(apiUrl: string, body: BookingRequest, idempotencyKey: string): Promise<BookingOutcome> {
    let response: Response;

    try {
        response = await send(`${apiUrl}/bookings`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Idempotency-Key': idempotencyKey },
            body: JSON.stringify(body),
        });
    } catch {
        return { kind: 'network' };
    }

    const json = await readJson(response);

    if (response.status === 201) {
        const booking = bookingSchema.safeParse(json);

        return booking.success ? { kind: 'created', booking: booking.data.data } : { kind: 'failed' };
    }

    const problem = problemSchema.safeParse(json);
    const code = problem.success ? problem.data.code : undefined;

    if (response.status === 409 && code === 'slot_taken') {
        return { kind: 'slot_taken', alternatives: (problem.success && problem.data.alternatives) || [] };
    }

    // Час вільний, але онлайн-запису на нього немає (ущільнення, мінімальний час тощо): його ніхто не займав.
    if (response.status === 409 && code === 'slot_not_offered') {
        return { kind: 'slot_not_offered', alternatives: (problem.success && problem.data.alternatives) || [] };
    }

    if (response.status === 422 && code === 'contact_master') {
        return { kind: 'contact_master', contacts: (problem.success && problem.data.contacts) || null };
    }

    if (response.status === 422 && code === 'validation_failed') {
        return { kind: 'invalid', errors: (problem.success && problem.data.errors) || {} };
    }

    if (response.status === 429) {
        return { kind: 'rate_limited' };
    }

    if (response.status === 503) {
        return { kind: 'unavailable' };
    }

    return { kind: 'failed' };
}
