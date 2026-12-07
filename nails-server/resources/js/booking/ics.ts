// «Додати в календар» (арх. 11.4, крок «Готово»; задача 1.3.2): файл iCalendar (RFC 5545) з одним записом, який
// острівець складає сам з відповіді POST /bookings і віддає людині через Platform.downloadFile. Даних клієнта в
// ньому немає: лише послуга, майстер, час і посилання «змінити чи скасувати».

export type CalendarEvent = {
    /** Унікальний і сталий для запису: повторне збереження оновлює подію, а не дублює її. */
    uid: string;
    /** Моменти ISO 8601 зі зсувом. */
    start: string;
    end: string;
    summary: string;
    description: string;
    /** Посилання «Змінити час / скасувати» (manage_url). */
    url: string;
    /** pending — майстер ще не підтвердив. */
    tentative: boolean;
};

export const ICS_MIME_TYPE = 'text/calendar;charset=utf-8';

/** Момент → дата-час UTC iCalendar: 20261208T080000Z. */
export function icsUtc(moment: string | Date): string {
    const date = typeof moment === 'string' ? new Date(moment) : moment;

    return date.toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
}

/** Екранування TEXT (RFC 5545, 3.3.11): \ ; , і переведення рядка. */
export function icsText(value: string): string {
    return value.replace(/\\/g, '\\\\').replace(/;/g, '\\;').replace(/,/g, '\\,').replace(/\r\n|\r|\n/g, '\\n');
}

const encoder = new TextEncoder();

/** Рядки довші за 75 октетів переносяться з пробілом на початку продовження (RFC 5545, 3.1), не розриваючи символ. */
export function icsFold(line: string): string {
    const parts: string[] = [];
    let current = '';
    let size = 0;

    for (const char of line) {
        const charSize = encoder.encode(char).length;
        // Перший рядок — до 75 октетів, продовження — пробіл + до 74.
        const limit = parts.length === 0 ? 75 : 74;

        if (size + charSize > limit) {
            parts.push(current);
            current = '';
            size = 0;
        }

        current += char;
        size += charSize;
    }

    parts.push(current);

    return parts.join('\r\n ');
}

export function buildIcs(event: CalendarEvent, now: Date = new Date()): string {
    const lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//nails//booking//UK',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'BEGIN:VEVENT',
        `UID:${event.uid}`,
        `DTSTAMP:${icsUtc(now)}`,
        `DTSTART:${icsUtc(event.start)}`,
        `DTEND:${icsUtc(event.end)}`,
        `SUMMARY:${icsText(event.summary)}`,
        `DESCRIPTION:${icsText(event.description)}`,
        `URL:${event.url}`,
        `STATUS:${event.tentative ? 'TENTATIVE' : 'CONFIRMED'}`,
        'END:VEVENT',
        'END:VCALENDAR',
    ];

    return `${lines.map(icsFold).join('\r\n')}\r\n`;
}

/** Домен для UID події (RFC 5545 радить «id@домен»). */
export function hostOf(url: string): string {
    try {
        return new URL(url).host;
    } catch {
        return 'booking';
    }
}
