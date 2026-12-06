// API керування записом за посиланням (арх. 7.5, 11.5; задача 1.3.3): /api/public/v1/b/{code} — запис, вікна для
// перенесення (без самого запису), скасування й перенесення. Сервер: App\Modules\Booking\Http\Resources\
// ManagedAppointmentResource — форми змінюються разом.
import * as z from 'zod/mini';
import { contactsSchema, daysSchema, load, problemSchema, readJson, send, slotsSchema, type Alternative, type Slot } from '../api';

export const STATUSES = ['pending', 'confirmed', 'completed', 'cancelled', 'declined', 'no_show'] as const;

export const appointmentSchema = z.object({
    public_id: z.string(),
    status: z.enum(STATUSES),
    starts_at: z.string(),
    ends_at: z.string(),
    timezone: z.string(),
    service: z.object({ id: z.string(), name: z.string() }),
    addons: z.array(z.object({ id: z.string(), name: z.string() })),
    // display_name — null, якщо майстра вже немає.
    staff: z.object({ id: z.string(), display_name: z.nullable(z.string()) }),
    show_staff: z.boolean(),
    total_duration_min: z.int(),
    total_price_amount: z.int(),
    currency: z.string(),
    can_cancel: z.boolean(),
    can_reschedule: z.boolean(),
    tenant: z.object({ name: z.string(), booking_path: z.string() }),
    contacts: contactsSchema,
});

const responseSchema = z.object({ data: appointmentSchema });

export type ManagedAppointment = z.infer<typeof appointmentSchema>;

/** Результат скасування чи перенесення. */
export type ChangeOutcome =
    | { kind: 'changed'; appointment: ManagedAppointment }
    | { kind: 'slot_taken'; alternatives: Alternative[] }
    | { kind: 'slot_not_offered'; alternatives: Alternative[] }
    /** 422 invalid_status_transition: запис уже скасовано, він почався тощо; detail — текст сервера. */
    | { kind: 'not_allowed'; detail: string | null }
    /** 404: посилання вже не діє. */
    | { kind: 'gone' }
    | { kind: 'rate_limited' }
    | { kind: 'network' }
    | { kind: 'failed' };

/** Дати періоду [from, to] з вікнами для перенесення (ті самі послуги й майстер, без самого запису). */
export async function fetchRescheduleDays(apiUrl: string, from: string, to: string, signal: AbortSignal): Promise<string[]> {
    const response = await load(`${apiUrl}/days?${new URLSearchParams({ from, to }).toString()}`, daysSchema, signal);

    return response.data.days;
}

/** Вікна дня для перенесення. */
export async function fetchRescheduleSlots(apiUrl: string, date: string, signal: AbortSignal): Promise<Slot[]> {
    const response = await load(`${apiUrl}/slots?${new URLSearchParams({ date }).toString()}`, slotsSchema, signal);

    return response.data.slots;
}

export function cancelAppointment(apiUrl: string): Promise<ChangeOutcome> {
    return change(`${apiUrl}/cancel`, {});
}

export function rescheduleAppointment(apiUrl: string, start: string): Promise<ChangeOutcome> {
    return change(`${apiUrl}/reschedule`, { start });
}

async function change(url: string, body: Record<string, string>): Promise<ChangeOutcome> {
    let response: Response;

    try {
        response = await send(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    } catch {
        return { kind: 'network' };
    }

    const json = await readJson(response);

    if (response.ok) {
        const parsed = responseSchema.safeParse(json);

        return parsed.success ? { kind: 'changed', appointment: parsed.data.data } : { kind: 'failed' };
    }

    const problem = problemSchema.safeParse(json);
    const code = problem.success ? problem.data.code : undefined;
    const alternatives = (problem.success && problem.data.alternatives) || [];

    if (response.status === 409 && code === 'slot_taken') {
        return { kind: 'slot_taken', alternatives };
    }

    if (response.status === 409 && code === 'slot_not_offered') {
        return { kind: 'slot_not_offered', alternatives };
    }

    if (response.status === 422 && code === 'invalid_status_transition') {
        const detail = problem.success ? problem.data.detail : undefined;

        return { kind: 'not_allowed', detail: typeof detail === 'string' ? detail : null };
    }

    if (response.status === 404) {
        return { kind: 'gone' };
    }

    if (response.status === 429) {
        return { kind: 'rate_limited' };
    }

    return { kind: 'failed' };
}

/** Запис ще займає час майстра (його можна змінювати, поки він не почався). */
export function isActive(appointment: ManagedAppointment): boolean {
    return appointment.status === 'pending' || appointment.status === 'confirmed';
}
