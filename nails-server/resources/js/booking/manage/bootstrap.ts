// Bootstrap-JSON сторінки керування записом /b/{code} (арх. 11.5; задача 1.3.3): сервер вбудовує його в HTML
// (App\Modules\Booking\Http\Resources\ManagePageBootstrap) — форми змінюються разом.
import * as z from 'zod/mini';
import { appointmentSchema } from './api';

export const MANAGE_BOOTSTRAP_ELEMENT_ID = 'manage-bootstrap';

const manageBootstrapSchema = z.object({
    // /api/public/v1/b/{code}: той самий origin.
    api_url: z.string(),
    // Горизонт запису із загальних правил: до якої дати показувати календар перенесення.
    rules: z.object({ horizon_days: z.int() }),
    appointment: appointmentSchema,
});

export type ManageBootstrap = z.infer<typeof manageBootstrapSchema>;

/** Bootstrap зі сторінки або null, якщо елемента немає чи JSON не тієї форми. */
export function readManageBootstrap(doc: Document): ManageBootstrap | null {
    const text = doc.getElementById(MANAGE_BOOTSTRAP_ELEMENT_ID)?.textContent;

    if (text == null || text === '') {
        return null;
    }

    try {
        const parsed = manageBootstrapSchema.safeParse(JSON.parse(text));

        return parsed.success ? parsed.data : null;
    } catch {
        return null;
    }
}
