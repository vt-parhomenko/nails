// Bootstrap-JSON сторінки запису (арх. 7.5 «Bootstrap», задача 1.1.7): сервер вбудовує його в HTML
// (App\Modules\Booking\Http\Resources\BookingPageBootstrap) — форми змінюються разом.
import * as z from 'zod/mini';

export const BOOTSTRAP_ELEMENT_ID = 'booking-bootstrap';

const service = z.object({
    id: z.string(),
    name: z.string(),
    duration_min: z.int(),
    // Копійки.
    price_amount: z.int(),
    price_is_from: z.boolean(),
});

const staff = z.object({
    id: z.string(),
    display_name: z.string(),
});

const bootstrapSchema = z.object({
    api_url: z.string(),
    tenant: z.object({
        name: z.string(),
        timezone: z.string(),
        currency: z.string(),
    }),
    services: z.array(service),
    staff: z.array(staff),
    rules: z.object({
        min_lead_minutes: z.int(),
        horizon_days: z.int(),
    }),
    consent: z.object({ version: z.string() }),
    phone: z.object({ operator_codes: z.array(z.string()) }),
    turnstile: z.object({ site_key: z.nullable(z.string()) }),
});

export type Bootstrap = z.infer<typeof bootstrapSchema>;
export type Service = z.infer<typeof service>;
export type Staff = z.infer<typeof staff>;

/** Bootstrap зі сторінки або null, якщо елемента немає чи JSON не тієї форми. */
export function readBootstrap(doc: Document): Bootstrap | null {
    const text = doc.getElementById(BOOTSTRAP_ELEMENT_ID)?.textContent;

    if (text == null || text === '') {
        return null;
    }

    try {
        const parsed = bootstrapSchema.safeParse(JSON.parse(text));

        return parsed.success && parsed.data.services.length > 0 && parsed.data.staff.length > 0 ? parsed.data : null;
    } catch {
        return null;
    }
}
