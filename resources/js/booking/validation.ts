// Перевірка імені й телефону на кроці «Контакти» (арх. 11.4). Це лише підказка людині: джерело істини — сервер
// (`phone:UA,mobile`, шаблон імені в CreatePublicBookingRequest), його помилки острівець показує під полями.
import { fill, uk } from './lang/uk';

/**
 * Телефон як у прототипі: зберігаємо лише 9 цифр після +380. Відкидаємо 380, 80 (з довшого рядка) або 0 на початку,
 * тож вставлений «+380 67 123 45 67», «80671234567» чи «067 123 45 67» дають ті самі цифри.
 */
export function normalizePhoneDigits(value: string): string {
    let digits = value.replace(/\D/g, '');

    if (digits.startsWith('380')) {
        digits = digits.slice(3);
    } else if (digits.startsWith('80') && digits.length > 9) {
        digits = digits.slice(2);
    } else if (digits.startsWith('0')) {
        digits = digits.slice(1);
    }

    return digits.slice(0, 9);
}

/** Маска XX XXX XX XX. */
export function formatPhoneDigits(digits: string): string {
    return [digits.slice(0, 2), digits.slice(2, 5), digits.slice(5, 7), digits.slice(7, 9)].filter((part) => part !== '').join(' ');
}

/** Номер для API і для показу: '671234567' → '+380671234567'. */
export function phoneE164(digits: string): string {
    return `+380${digits}`;
}

/** Порожній рядок — номер схожий на мобільний; інакше текст помилки. */
export function phoneError(digits: string, operatorCodes: readonly string[]): string {
    if (digits === '') {
        return uk.errors.phoneRequired;
    }

    const code = digits.slice(0, 2);

    if (digits.length >= 2 && operatorCodes.length > 0 && !operatorCodes.includes(code)) {
        return fill(uk.errors.phoneOperator, { code });
    }

    if (digits.length < 9) {
        return uk.errors.phoneIncomplete;
    }

    return '';
}

const NAME_ALLOWED = /^[\p{L}\p{M} '’ʼ-]+$/u;
const NAME_LETTER = /\p{L}/gu;

/** Ім'я так, як його збереже сервер: без пробілів на краях і з одним пробілом між словами. */
export function cleanName(name: string): string {
    return name.trim().replace(/\s+/gu, ' ');
}

/** Порожній рядок — ім'я підходить; інакше текст помилки. Правила сервера: 2–40 символів, першою — літера. */
export function nameError(name: string): string {
    const clean = cleanName(name);

    if (clean === '') {
        return uk.errors.nameRequired;
    }

    if (!NAME_ALLOWED.test(clean)) {
        return uk.errors.nameChars;
    }

    if (!/^\p{L}/u.test(clean)) {
        return uk.errors.nameFirstLetter;
    }

    if ((clean.match(NAME_LETTER) ?? []).length < 2) {
        return uk.errors.nameLetters;
    }

    if ([...clean].length > 40) {
        return uk.errors.nameTooLong;
    }

    return '';
}
