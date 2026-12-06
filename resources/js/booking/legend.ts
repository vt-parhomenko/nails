// Динамічна легенда календаря (арх. 11.4; задача 1.3.2): пояснює саме ті сірі дні, які є у видимому місяці, — з даних
// /availability/days, без графіка майстра (його в кешованій сторінці немає). Прототип мав статичне «Неділя —
// вихідний»; тут те саме виходить із даних: день тижня, у який вільних вікон немає жодного разу за місяць.
import { addDays, monthCells, monthEnd, weekdayMondayFirst } from './dates';
import { fill, uk } from './lang/uk';

export type LegendInput = {
    /** Видимий місяць YYYY-MM. */
    month: string;
    /** Запитаний проміжок місяця (у межах сьогодні…горизонт) або null, якщо місяць увесь поза ним. */
    range: { from: string; to: string } | null;
    /** Дні з вільними вікнами. */
    available: ReadonlySet<string>;
    /** Останній день горизонту запису. */
    lastDay: string;
};

/** Скільки разів день тижня має бути без вікон, щоб назвати його закономірністю, а не випадком. */
const MIN_WEEKDAY_REPEATS = 2;

/** Речення легенди; порожній список — пояснювати нічого (усі дні місяця вільні). */
export function calendarLegend({ month, range, available, lastDay }: LegendInput): string[] {
    const dates = range === null ? [] : datesBetween(range.from, range.to);
    const seen = new Map<number, number>();
    const open = new Set<number>();

    for (const date of dates) {
        const weekday = weekdayMondayFirst(date);
        seen.set(weekday, (seen.get(weekday) ?? 0) + 1);

        if (available.has(date)) {
            open.add(weekday);
        }
    }

    const closed = [...seen.entries()]
        .filter(([weekday, count]) => count >= MIN_WEEKDAY_REPEATS && !open.has(weekday))
        .map(([weekday]) => weekday)
        .sort((a, b) => a - b);
    const sentences: string[] = [];

    // Якщо вікон немає взагалі, це каже окреме повідомлення календаря, а не легенда.
    if (closed.length > 0 && open.size > 0) {
        sentences.push(fill(uk.calendar.closedWeekdays, { days: joinWords(closed.map((weekday) => uk.calendar.weekdaysPlural[weekday] ?? '')) }));
    }

    const unexplained = monthCells(month).some((date) => date !== null && !available.has(date) && !closed.includes(weekdayMondayFirst(date)));

    if (unexplained) {
        sentences.push(uk.calendar.legend);
    }

    if (lastDay.slice(0, 7) === month && lastDay < monthEnd(month)) {
        sentences.push(fill(uk.calendar.horizon, { date: `${Number(lastDay.slice(8, 10))} ${uk.format.monthsGenitive[Number(lastDay.slice(5, 7)) - 1] ?? ''}` }));
    }

    return sentences;
}

function datesBetween(from: string, to: string): string[] {
    const dates: string[] = [];

    for (let date = from; date <= to; date = addDays(date, 1)) {
        dates.push(date);
    }

    return dates;
}

/** «суботах», «суботах і неділях», «понеділках, суботах і неділях». */
function joinWords(words: string[]): string {
    if (words.length <= 1) {
        return words.join('');
    }

    return `${words.slice(0, -1).join(', ')} ${uk.calendar.and} ${words[words.length - 1] ?? ''}`;
}
