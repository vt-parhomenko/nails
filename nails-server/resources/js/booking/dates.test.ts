import { describe, expect, it } from 'vitest';
import { addDays, addMonths, dateOfMoment, monthCells, monthEnd, monthRange, monthsBetween, timeOfMoment, todayIn, weekdayMondayFirst } from './dates';
import { formatDayLabel, formatDuration, formatMoney, formatMonthLabel, formatPrice, formatSlot, formatTimeRange } from './format';

describe('dates', () => {
    it('takes today in the tenant time zone, not the browser one', () => {
        // 2026-12-06 22:30 UTC — у Києві (UTC+2) вже 7 грудня, у Нью-Йорку ще 6-те.
        const now = new Date(Date.UTC(2026, 11, 6, 22, 30));

        expect(todayIn('Europe/Kyiv', now)).toBe('2026-12-07');
        expect(todayIn('America/New_York', now)).toBe('2026-12-06');
    });

    it('does calendar arithmetic across months, years and DST', () => {
        expect(addDays('2026-12-31', 1)).toBe('2027-01-01');
        expect(addDays('2027-03-28', 1)).toBe('2027-03-29');
        expect(addDays('2026-12-06', 60)).toBe('2027-02-04');
        expect(addMonths('2026-12', 1)).toBe('2027-01');
        expect(monthEnd('2028-02')).toBe('2028-02-29');
        expect(weekdayMondayFirst('2026-12-07')).toBe(0);
        expect(weekdayMondayFirst('2026-12-06')).toBe(6);
    });

    it('builds a Monday-first month grid', () => {
        const cells = monthCells('2026-12');

        // 1 грудня 2026 — вівторок: одна порожня клітинка.
        expect(cells[0]).toBeNull();
        expect(cells[1]).toBe('2026-12-01');
        expect(cells.at(-1)).toBe('2026-12-31');
        expect(cells).toHaveLength(32);
    });

    it('clamps the month to today and the horizon', () => {
        expect(monthsBetween('2026-12-06', '2027-02-04')).toEqual(['2026-12', '2027-01', '2027-02']);
        expect(monthRange('2026-12', '2026-12-06', '2027-02-04')).toEqual({ from: '2026-12-06', to: '2026-12-31' });
        expect(monthRange('2027-01', '2026-12-06', '2027-02-04')).toEqual({ from: '2027-01-01', to: '2027-01-31' });
        expect(monthRange('2027-02', '2026-12-06', '2027-02-04')).toEqual({ from: '2027-02-01', to: '2027-02-04' });
        expect(monthRange('2027-03', '2026-12-06', '2027-02-04')).toBeNull();
    });

    it('reads date and time from a moment in the tenant offset', () => {
        expect(dateOfMoment('2026-12-08T10:00:00+02:00')).toBe('2026-12-08');
        expect(timeOfMoment('2026-12-08T10:00:00+02:00')).toBe('10:00');
    });
});

describe('format', () => {
    it('formats money in hryvnias from kopecks', () => {
        expect(formatMoney(65000, 'UAH')).toBe('650 ₴');
        expect(formatMoney(125050, 'UAH').replace(/\s/gu, ' ')).toBe('1 250,5 ₴');
        expect(formatMoney(10000, 'EUR')).toBe('100 EUR');
        expect(formatPrice(50000, 'UAH', true)).toBe('від 500 ₴');
    });

    it('formats durations', () => {
        expect(formatDuration(90)).toBe('1 год 30 хв');
        expect(formatDuration(45)).toBe('45 хв');
        expect(formatDuration(120)).toBe('2 год');
        expect(formatDuration(0)).toBe('0 хв');
    });

    it('formats days, months and slots in Ukrainian', () => {
        expect(formatDayLabel('2026-12-07')).toBe('Пн, 7 грудня');
        expect(formatDayLabel('2027-01-03')).toBe('Нд, 3 січня');
        expect(formatMonthLabel('2026-12')).toBe('Грудень 2026');
        expect(formatTimeRange('2026-12-07T12:00:00+02:00', '2026-12-07T13:30:00+02:00')).toBe('12:00–13:30');
        expect(formatSlot('2026-12-07T12:00:00+02:00', '2026-12-07T13:30:00+02:00')).toBe('Пн, 7 грудня · 12:00–13:30');
    });
});
