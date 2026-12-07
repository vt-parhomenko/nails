import { describe, expect, it } from 'vitest';
import { calendarLegend } from './legend';

/** Дні грудня 2026 з вікнами: усі, крім неділь (6, 13, 20, 27) і переданих. */
function december(except: string[] = [], from = 1): Set<string> {
    const days = new Set<string>();

    for (let day = from; day <= 31; day++) {
        const date = `2026-12-${String(day).padStart(2, '0')}`;

        if (new Date(`${date}T00:00:00Z`).getUTCDay() !== 0 && !except.includes(date)) {
            days.add(date);
        }
    }

    return days;
}

const RANGE = { from: '2026-12-01', to: '2026-12-31' };

describe('calendarLegend', () => {
    it('names the weekday that never has free windows in the month instead of the static «Sunday is off»', () => {
        expect(calendarLegend({ month: '2026-12', range: RANGE, available: december(), lastDay: '2027-02-04' })).toEqual(['По неділях вільних вікон немає.']);
    });

    it('joins several closed weekdays and explains other grey days', () => {
        const saturdays = ['2026-12-05', '2026-12-12', '2026-12-19', '2026-12-26'];

        expect(calendarLegend({ month: '2026-12', range: RANGE, available: december([...saturdays, '2026-12-09']), lastDay: '2027-02-04' })).toEqual([
            'По суботах і неділях вільних вікон немає.',
            'Сірим позначено дні без вільних вікон.',
        ]);
    });

    it('explains the past days of the current month and the end of the booking horizon', () => {
        expect(calendarLegend({ month: '2026-12', range: { from: '2026-12-07', to: '2026-12-20' }, available: december([], 7), lastDay: '2026-12-20' })).toEqual([
            'По неділях вільних вікон немає.',
            'Сірим позначено дні без вільних вікон.',
            'Онлайн-запис відкрито до 20 грудня.',
        ]);
    });

    it('does not call a single grey weekday a rule', () => {
        expect(calendarLegend({ month: '2026-12', range: { from: '2026-12-25', to: '2026-12-31' }, available: december([], 25), lastDay: '2027-02-04' })).toEqual([
            'Сірим позначено дні без вільних вікон.',
        ]);
    });
});
