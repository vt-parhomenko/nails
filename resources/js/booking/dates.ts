// Календарна арифметика острівця на датах YYYY-MM-DD і місяцях YYYY-MM. Рахується в UTC (Date.UTC), тож часовий
// пояс браузера й переходи на літній час на неї не впливають.

/** Дата YYYY-MM-DD у часовому поясі тенанта для моменту now (сьогодні з погляду майстра, а не браузера). */
export function todayIn(timeZone: string, now: Date = new Date()): string {
    const parts = new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(now);
    const part = (type: Intl.DateTimeFormatPartTypes): string => parts.find((p) => p.type === type)?.value ?? '';

    return `${part('year')}-${part('month')}-${part('day')}`;
}

function parse(date: string): Date {
    const [y = 1970, m = 1, d = 1] = date.split('-').map(Number);

    return new Date(Date.UTC(y, m - 1, d));
}

function format(date: Date): string {
    return date.toISOString().slice(0, 10);
}

export function addDays(date: string, days: number): string {
    const d = parse(date);
    d.setUTCDate(d.getUTCDate() + days);

    return format(d);
}

/** Місяць дати: '2026-12-07' → '2026-12'. */
export function monthOf(date: string): string {
    return date.slice(0, 7);
}

export function addMonths(month: string, months: number): string {
    const d = parse(`${month}-01`);
    d.setUTCMonth(d.getUTCMonth() + months);

    return format(d).slice(0, 7);
}

export function monthStart(month: string): string {
    return `${month}-01`;
}

export function monthEnd(month: string): string {
    return addDays(monthStart(addMonths(month, 1)), -1);
}

/** День тижня з понеділка: 0 — понеділок, 6 — неділя. */
export function weekdayMondayFirst(date: string): number {
    return (parse(date).getUTCDay() + 6) % 7;
}

/** День тижня з неділі, як Date.getUTCDay(). */
export function weekdaySundayFirst(date: string): number {
    return parse(date).getUTCDay();
}

/** Клітинки сітки місяця з понеділка: null — порожні клітинки перед першим числом. */
export function monthCells(month: string): Array<string | null> {
    const first = monthStart(month);
    const cells: Array<string | null> = Array.from({ length: weekdayMondayFirst(first) }, () => null);

    for (let day = first; monthOf(day) === month; day = addDays(day, 1)) {
        cells.push(day);
    }

    return cells;
}

/** Місяці від місяця first до місяця last включно. */
export function monthsBetween(first: string, last: string): string[] {
    const months: string[] = [];

    for (let month = monthOf(first); month <= monthOf(last); month = addMonths(month, 1)) {
        months.push(month);
    }

    return months;
}

/** Частина місяця в межах [first, last] (для запиту /availability/days) або null, якщо перетину немає. */
export function monthRange(month: string, first: string, last: string): { from: string; to: string } | null {
    const from = monthStart(month) > first ? monthStart(month) : first;
    const to = monthEnd(month) < last ? monthEnd(month) : last;

    return from <= to ? { from, to } : null;
}

/** Дата з моменту ISO 8601 у зсуві тенанта (сервер віддає моменти саме в ньому): '2026-12-08T10:00:00+02:00' → '2026-12-08'. */
export function dateOfMoment(moment: string): string {
    return moment.slice(0, 10);
}

/** Час з моменту ISO 8601 у зсуві тенанта: '2026-12-08T10:00:00+02:00' → '10:00'. */
export function timeOfMoment(moment: string): string {
    return moment.slice(11, 16);
}
