// Спільні кроки E2E сторінки запису (tests/e2e/*.spec.ts; задачі 1.1.7, 1.3.2).
import { expect, type Download, type Page, type Response } from '@playwright/test';
import { uk } from '../../resources/js/booking/lang/uk';
import type { Bootstrap } from '../../resources/js/booking/bootstrap';

export async function openBooking(page: Page, slug: string, query = ''): Promise<void> {
    await page.goto(`/${slug}/book${query}`);
    await expect(page.getByRole('heading', { level: 2, name: uk.services.heading })).toBeVisible();
}

/** Bootstrap сторінки (елемент лишається поза #booking і після старту острівця). */
export async function bootstrapOf(page: Page): Promise<Bootstrap> {
    return page.evaluate(() => JSON.parse(document.getElementById('booking-bootstrap')?.textContent ?? 'null') as Bootstrap);
}

export function serviceCard(page: Page, name: string) {
    return page.locator('section[aria-labelledby="services-heading"] button').filter({ hasText: name });
}

export function staffChoice(page: Page, name: string) {
    return page.locator('section[aria-labelledby="staff-heading"] button').filter({ hasText: name });
}

export function addonChip(page: Page, name: string) {
    return page.locator('section[aria-labelledby="addons-heading"] button').filter({ hasText: name });
}

/**
 * Перший вільний день (за потреби — у наступних місяцях) і перше вікно в ньому. Повертає вікна дня з API, тож тест
 * знає точний момент обраного вікна.
 */
export async function pickFirstSlot(page: Page): Promise<{ start: string; end: string }> {
    const calendar = page.locator('section[aria-labelledby="calendar-heading"]');
    let slotsResponse: Promise<Response> | null = null;

    for (let month = 0; month < 3; month++) {
        await expect(calendar.getByText(uk.calendar.loading)).toHaveCount(0);
        const day = calendar.locator('button:enabled').filter({ hasText: /^\d+$/ }).first();

        if ((await day.count()) > 0) {
            slotsResponse = page.waitForResponse((r) => r.url().includes('/availability/slots?') && r.ok());
            await day.click();
            break;
        }

        await calendar.getByRole('button', { name: uk.calendar.nextMonth }).click();
    }

    if (slotsResponse === null) {
        throw new Error('No free day within three months.');
    }

    const slots = ((await (await slotsResponse).json()) as { data: { slots: Array<{ start: string; end: string }> } }).data.slots;
    const grid = page.locator('section[aria-labelledby="slots-heading"]');
    await expect(grid.getByText(uk.slots.loading)).toHaveCount(0);
    await grid.getByRole('button').first().click();
    await expect(page.getByRole('button', { name: uk.summary.next })).toBeEnabled();

    const first = slots[0];

    if (first === undefined) {
        throw new Error('The free day has no windows.');
    }

    return first;
}

export async function fillContacts(page: Page, name: string, phone: string): Promise<void> {
    await page.getByLabel(uk.contacts.nameLabel, { exact: true }).fill(name);
    await page.getByLabel(uk.contacts.phoneLabel, { exact: true }).pressSequentially(phone);
    await page.getByRole('checkbox').check();
}

export function submitButton(page: Page) {
    return page.getByRole('button', { name: new RegExp(`^${uk.contacts.submit}`) });
}

/** Випадковий київстарівський номер: записи E2E не склеюються з чужими клієнтами стенда. */
export function randomPhone(): string {
    return `067${String(Math.floor(Math.random() * 10_000_000)).padStart(7, '0')}`;
}

/** «0671234567» → «+380 67 123 45 67», як на кроці «Готово». */
export function displayPhone(phone: string): string {
    return `+380 ${phone.slice(1, 3)} ${phone.slice(3, 6)} ${phone.slice(6, 8)} ${phone.slice(8)}`;
}

/**
 * Скрипт Turnstile, що одразу видає токен stub-1, а після reset — stub-2, stub-3… (для сценаріїв з підміненим POST).
 */
export async function stubTurnstile(page: Page): Promise<void> {
    await page.route('https://challenges.cloudflare.com/turnstile/**', (route) =>
        route.fulfill({
            contentType: 'text/javascript',
            body: `(() => {
                let tokens = 0;
                const widgets = new Map();
                const issue = (id) => setTimeout(() => widgets.get(id)?.callback('stub-' + (++tokens)), 50);
                window.turnstile = {
                    render(el, options) { const id = 'w' + (widgets.size + 1); widgets.set(id, options); issue(id); return id; },
                    reset(id) { issue(id); },
                    remove(id) { widgets.delete(id); },
                };
            })();`,
        }),
    );
}

/** Відповідь на справжній POST /bookings після «Записатися». */
export function bookingResponse(page: Page): Promise<Response> {
    return page.waitForResponse((r) => r.url().endsWith('/bookings') && r.request().method() === 'POST');
}

/** Вміст завантаженого файлу (.ics) як текст. */
export async function downloadedText(download: Download): Promise<string> {
    const chunks: Uint8Array[] = [];

    for await (const chunk of (await download.createReadStream()) as AsyncIterable<Uint8Array>) {
        chunks.push(chunk);
    }

    const bytes = new Uint8Array(chunks.reduce((size, chunk) => size + chunk.length, 0));
    chunks.reduce((offset, chunk) => {
        bytes.set(chunk, offset);

        return offset + chunk.length;
    }, 0);

    return new TextDecoder().decode(bytes);
}
