// Публічний API сторінки запису (арх. 7.5, як реалізовано — 7.13): вільні дні, вікна дня й створення запису.
// Помилки сервер віддає як application/problem+json з полем code (арх. 7.11).
import * as z from 'zod/mini';

/** Запит, що не відповів за цей час, вважаємо обривом зв'язку. */
const TIMEOUT_MS = 15_000;

const slotSchema = z.object({ start: z.string(), end: z.string() });

const daysSchema = z.object({ data: z.object({ days: z.array(z.string()) }) });

const slotsSchema = z.object({ data: z.object({ slots: z.array(slotSchema) }) });

const bookingSchema = z.object({
    data: z.object({
        public_id: z.string(),
        status: z.enum(['confirmed', 'pending']),
        starts_at: z.string(),
        ends_at: z.string(),
        staff: z.object({ id: z.string(), display_name: z.string() }),
        service: z.object({ id: z.string(), name: z.string() }),
        total_price_amount: z.int(),
        currency: z.string(),
        manage_url: z.string(),
    }),
});

const contactsSchema = z.object({
    phone: z.nullable(z.string()),
    instagram: z.nullable(z.object({ username: z.string(), url: z.string() })),
    viber: z.nullable(z.object({ url: z.string() })),
});

const problemSchema = z.looseObject({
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
    staff_id: string;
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

/** Помилка завантаження днів чи вікон: острівець показує «Спробувати ще раз». */
export class LoadError extends Error {}

/** UUID v4 для Idempotency-Key. crypto.randomUUID є лише в безпечному контексті (HTTPS), getRandomValues — скрізь. */
export function newIdempotencyKey(): string {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = ((bytes[6] ?? 0) & 0x0f) | 0x40;
    bytes[8] = ((bytes[8] ?? 0) & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

async function send(url: string, init: RequestInit, signal?: AbortSignal): Promise<Response> {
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

async function readJson(response: Response): Promise<unknown> {
    try {
        return await response.json();
    } catch {
        return null;
    }
}

async function load<T>(url: string, schema: z.ZodMiniType<T>, signal: AbortSignal): Promise<T> {
    let response: Response;

    try {
        response = await send(url, { method: 'GET' }, signal);
    } catch (error) {
        throw new LoadError(String(error));
    }

    const parsed = schema.safeParse(await readJson(response));

    if (!response.ok || !parsed.success) {
        throw new LoadError(`HTTP ${response.status}`);
    }

    return parsed.data;
}

/** Дати періоду [from, to], де для послуги й майстра є хоча б одне вікно. */
export async function fetchDays(
    apiUrl: string,
    query: { service: string; staff: string; from: string; to: string },
    signal: AbortSignal,
): Promise<string[]> {
    const response = await load(`${apiUrl}/availability/days?${new URLSearchParams(query).toString()}`, daysSchema, signal);

    return response.data.days;
}

/** Вікна дня: початок і кінець у зсуві часового поясу тенанта. */
export async function fetchSlots(
    apiUrl: string,
    query: { service: string; staff: string; date: string },
    signal: AbortSignal,
): Promise<Slot[]> {
    const response = await load(`${apiUrl}/availability/slots?${new URLSearchParams(query).toString()}`, slotsSchema, signal);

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
