// Форматування для людини: гроші, тривалість, дати й час українською.
import { dateOfMoment, timeOfMoment, weekdaySundayFirst } from './dates';
import { fill, uk } from './lang/uk';

const CURRENCY_SIGNS: Record<string, string> = { UAH: '₴' };

/** Копійки → «1 250 ₴» (як у прототипі: toLocaleString('uk-UA') + знак валюти). */
export function formatMoney(amount: number, currency: string): string {
    const value = new Intl.NumberFormat('uk-UA', { maximumFractionDigits: 2 }).format(amount / 100);

    return `${value} ${CURRENCY_SIGNS[currency] ?? currency}`;
}

/** Ціна послуги з урахуванням «від» (price_is_from). */
export function formatPrice(amount: number, currency: string, isFrom: boolean): string {
    const price = formatMoney(amount, currency);

    return isFrom ? fill(uk.format.priceFrom, { price }) : price;
}

/** Тривалість вибору з урахуванням «від» (у майстрів різна). */
export function formatDurationFrom(minutes: number, isFrom: boolean): string {
    const duration = formatDuration(minutes);

    return isFrom ? fill(uk.format.durationFrom, { duration }) : duration;
}

/** Хвилини → «1 год 30 хв», «45 хв», «2 год». */
export function formatDuration(minutes: number): string {
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;
    const parts: string[] = [];

    if (hours > 0) {
        parts.push(`${hours} ${uk.format.hours}`);
    }

    if (rest > 0 || hours === 0) {
        parts.push(`${rest} ${uk.format.minutes}`);
    }

    return parts.join(' ');
}

function dayAndMonth(date: string): string {
    const month = Number(date.slice(5, 7)) - 1;

    return `${Number(date.slice(8, 10))} ${uk.format.monthsGenitive[month] ?? ''}`;
}

/** '2026-12-07' → «Пн, 7 грудня». */
export function formatDayLabel(date: string): string {
    return `${uk.format.weekdaysShort[weekdaySundayFirst(date)] ?? ''}, ${dayAndMonth(date)}`;
}

/** '2026-12-07' → «7 грудня» (підпис дня в календарі для читачів екрана). */
export function formatDayAria(date: string): string {
    return dayAndMonth(date);
}

/** '2026-12' → «Грудень 2026». */
export function formatMonthLabel(month: string): string {
    return `${uk.format.months[Number(month.slice(5, 7)) - 1] ?? ''} ${month.slice(0, 4)}`;
}

/** Вибір: «Манікюр + Френч + Зняття покриття». */
export function formatSelectionName(serviceName: string, addonNames: readonly string[]): string {
    return [serviceName, ...addonNames].join(' + ');
}

/** Вікно з моментів у зсуві тенанта → «12:00–13:30». */
export function formatTimeRange(start: string, end: string): string {
    return `${timeOfMoment(start)}–${timeOfMoment(end)}`;
}

/** Вікно → «Пн, 7 грудня · 12:00–13:30». */
export function formatSlot(start: string, end: string): string {
    return `${formatDayLabel(dateOfMoment(start))} · ${formatTimeRange(start, end)}`;
}
