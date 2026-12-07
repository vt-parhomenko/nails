import { describe, expect, it } from 'vitest';
import { buildIcs, icsFold, icsText, icsUtc } from './ics';

describe('ics', () => {
    it('builds one VEVENT in UTC with CRLF line endings', () => {
        const ics = buildIcs(
            {
                uid: 'p1@example.ua',
                start: '2026-12-08T10:00:00+02:00',
                end: '2026-12-08T11:30:00+02:00',
                summary: 'Манікюр + Френч — Демо-студія',
                description: 'Майстер: Олена\nЗмінити час чи скасувати: https://example.ua/b/Ab3dEf9hIjKl',
                url: 'https://example.ua/b/Ab3dEf9hIjKl',
                tentative: false,
            },
            new Date('2026-12-06T12:00:00Z'),
        );
        const lines = ics.split('\r\n');

        expect(ics.endsWith('\r\n')).toBe(true);
        expect(lines[0]).toBe('BEGIN:VCALENDAR');
        expect(lines).toContain('UID:p1@example.ua');
        expect(lines).toContain('DTSTAMP:20261206T120000Z');
        expect(lines).toContain('DTSTART:20261208T080000Z');
        expect(lines).toContain('DTEND:20261208T093000Z');
        expect(lines).toContain('STATUS:CONFIRMED');
        expect(lines).toContain('URL:https://example.ua/b/Ab3dEf9hIjKl');
        expect(ics.replace(/\r\n /g, '')).toContain('DESCRIPTION:Майстер: Олена\\nЗмінити час чи скасувати: https://example.ua/b/Ab3dEf9hIjKl');
        expect(buildIcs({ uid: 'u', start: '2026-12-08T10:00:00+02:00', end: '2026-12-08T11:00:00+02:00', summary: 's', description: 'd', url: 'u', tentative: true })).toContain('STATUS:TENTATIVE');
    });

    it('escapes text values', () => {
        expect(icsText('a;b,c\\d\ne')).toBe('a\\;b\\,c\\\\d\\ne');
    });

    it('folds long lines at 75 octets without splitting a character', () => {
        const folded = icsFold(`SUMMARY:${'Манікюр '.repeat(20)}`);
        const encoder = new TextEncoder();

        folded.split('\r\n').forEach((line, index) => {
            expect(encoder.encode(line).length).toBeLessThanOrEqual(75);
            expect(index === 0 || line.startsWith(' ')).toBe(true);
        });
        expect(folded.replace(/\r\n /g, '')).toBe(`SUMMARY:${'Манікюр '.repeat(20)}`);
        expect(icsFold('SHORT:1')).toBe('SHORT:1');
    });

    it('formats moments as UTC date-time', () => {
        expect(icsUtc('2027-03-28T03:30:00+03:00')).toBe('20270328T003000Z');
    });
});
