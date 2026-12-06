import { describe, expect, it } from 'vitest';
import { cleanName, formatPhoneDigits, nameError, normalizePhoneDigits, phoneE164, phoneError } from './validation';
import { uk } from './lang/uk';

const CODES = ['39', '50', '63', '66', '67', '68', '73', '75', '77', '91', '92', '93', '94', '95', '96', '97', '98', '99'];

describe('phone', () => {
    it.each([
        ['0671234567', '671234567'],
        ['067 123 45 67', '671234567'],
        ['+380 67 123 45 67', '671234567'],
        ['380671234567', '671234567'],
        ['80671234567', '671234567'],
        ['67 123 45 67', '671234567'],
        ['(067) 123-45-67', '671234567'],
        ['0671234567890', '671234567'],
        ['abc', ''],
    ])('keeps 9 digits after +380 for %s', (input, digits) => {
        expect(normalizePhoneDigits(input)).toBe(digits);
    });

    it('re-normalizing the masked value is stable while typing', () => {
        let digits = '';

        for (const key of '0671234567') {
            digits = normalizePhoneDigits(formatPhoneDigits(digits) + key);
        }

        expect(digits).toBe('671234567');
        expect(formatPhoneDigits(digits)).toBe('67 123 45 67');
    });

    it('formats with the XX XXX XX XX mask', () => {
        expect(formatPhoneDigits('')).toBe('');
        expect(formatPhoneDigits('67')).toBe('67');
        expect(formatPhoneDigits('67123')).toBe('67 123');
        expect(formatPhoneDigits('671234567')).toBe('67 123 45 67');
        expect(phoneE164('671234567')).toBe('+380671234567');
    });

    it('explains what is wrong with the number', () => {
        expect(phoneError('', CODES)).toBe(uk.errors.phoneRequired);
        expect(phoneError('44', CODES)).toBe('Код 044 не схожий на мобільний оператор України');
        expect(phoneError('6712', CODES)).toBe(uk.errors.phoneIncomplete);
        expect(phoneError('671234567', CODES)).toBe('');
        expect(phoneError('391234567', CODES)).toBe('');
    });

    it('trusts the server when the operator list is empty', () => {
        expect(phoneError('441234567', [])).toBe('');
    });
});

describe('name', () => {
    it.each([
        ['Олена', ''],
        ['  Анна-Марія  ', ''],
        ["Мар'яна", ''],
        ['Мар’яна', ''],
        ['Jean Luc', ''],
        ['', uk.errors.nameRequired],
        ['   ', uk.errors.nameRequired],
        ['Олена1', uk.errors.nameChars],
        ['Олена!', uk.errors.nameChars],
        ['-Олена', uk.errors.nameFirstLetter],
        ['Я', uk.errors.nameLetters],
        ['Я-', uk.errors.nameLetters],
        ['А'.repeat(41), uk.errors.nameTooLong],
        ['А'.repeat(40), ''],
    ])('%s → %s', (input, error) => {
        expect(nameError(input)).toBe(error);
    });

    it('cleans whitespace like the server', () => {
        expect(cleanName('  Анна   Марія ')).toBe('Анна Марія');
    });
});
