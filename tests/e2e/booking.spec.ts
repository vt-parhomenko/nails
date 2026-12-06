import { expect, test, type Page, type Request } from '@playwright/test';
import { uk } from '../../resources/js/booking/lang/uk';
import { e2eEnv } from './env';

/*
 * Сторінка запису /{slug}/book у мобільному viewport (задача 1.1.7, арх. 11.4).
 *
 * «Запис проходить» іде повністю по-справжньому: дні й вікна з публічного API стенда, віджет Turnstile Cloudflare
 * (на dev і staging — тестові ключі, що пропускають будь-кого), POST /bookings створює запис у БД стенда.
 * Решта сценаріїв підміняє лише відповідь POST /bookings (409, 422, обрив зв'язку) і скрипт Turnstile, щоб
 * перевірити реакцію сторінки, нічого не записуючи.
 */

const BOOK_PATH = `/${e2eEnv.slug}/book`;

async function openBooking(page: Page, query = ''): Promise<void> {
    await page.goto(`${BOOK_PATH}${query}`);
    await expect(page.getByRole('heading', { level: 2, name: uk.services.heading })).toBeVisible();
}

/** Перший вільний день (за потреби — у наступних місяцях) і перше вікно в ньому. */
async function pickFirstSlot(page: Page): Promise<void> {
    const calendar = page.locator('section[aria-labelledby="calendar-heading"]');

    for (let month = 0; month < 3; month++) {
        await expect(calendar.getByText(uk.calendar.loading)).toHaveCount(0);
        const day = calendar.locator('button:enabled').filter({ hasText: /^\d+$/ }).first();

        if ((await day.count()) > 0) {
            await day.click();
            break;
        }

        await calendar.getByRole('button', { name: uk.calendar.nextMonth }).click();
    }

    const slots = page.locator('section[aria-labelledby="slots-heading"]');
    await expect(slots.getByText(uk.slots.loading)).toHaveCount(0);
    await slots.getByRole('button').first().click();
    await expect(page.getByRole('button', { name: uk.summary.next })).toBeEnabled();
}

async function fillContacts(page: Page, name: string, phone: string): Promise<void> {
    await page.getByLabel(uk.contacts.nameLabel, { exact: true }).fill(name);
    await page.getByLabel(uk.contacts.phoneLabel, { exact: true }).pressSequentially(phone);
    await page.getByRole('checkbox').check();
}

function submitButton(page: Page) {
    return page.getByRole('button', { name: new RegExp(`^${uk.contacts.submit}`) });
}

/** Випадковий київстарівський номер: записи E2E не склеюються з чужими клієнтами стенда. */
function randomPhone(): string {
    return `067${String(Math.floor(Math.random() * 10_000_000)).padStart(7, '0')}`;
}

/**
 * Скрипт Turnstile, що одразу видає токен stub-1, а після reset — stub-2, stub-3… (для сценаріїв з підміненим POST).
 */
async function stubTurnstile(page: Page): Promise<void> {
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

type Body = { start: string; staff_id: string; service_id: string; turnstile_token: string };

function created(body: Body, status: 'confirmed' | 'pending' = 'confirmed') {
    return {
        status: 201,
        contentType: 'application/json',
        body: JSON.stringify({
            data: {
                public_id: '01a2-e2e',
                status,
                starts_at: body.start,
                ends_at: body.start.replace(/T(\d\d):(\d\d)/, 'T$1:59'),
                timezone: 'Europe/Kyiv',
                staff: { id: body.staff_id, display_name: 'Майстер' },
                service: { id: body.service_id, name: 'Послуга E2E' },
                total_duration_min: 60,
                total_price_amount: 50000,
                currency: 'UAH',
                manage_url: 'https://example.ua/b/E2eE2eE2eE2e',
                telegram_link: null,
            },
        }),
    };
}

function problem(status: number, extra: Record<string, unknown>) {
    return { status, contentType: 'application/problem+json', body: JSON.stringify({ type: 'about:blank', title: 'E2E', status, ...extra }) };
}

test('a client books a free window end to end', async ({ page }) => {
    await openBooking(page, '?src=link');
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();

    await expect(page.getByRole('heading', { name: uk.contacts.heading })).toBeVisible();
    const phone = randomPhone();
    await fillContacts(page, 'Тест Плейрайт', phone);
    await expect(page.getByLabel(uk.contacts.phoneLabel, { exact: true })).toHaveValue(`${phone.slice(1, 3)} ${phone.slice(3, 6)} ${phone.slice(6, 8)} ${phone.slice(8)}`);

    const response = page.waitForResponse((r) => r.url().endsWith('/bookings') && r.request().method() === 'POST');
    await submitButton(page).click();
    expect((await response).status()).toBe(201);

    await expect(page.getByRole('heading', { name: new RegExp(`${uk.done.confirmed}|${uk.done.pending}`) })).toBeVisible();
    await expect(page.getByText('Тест Плейрайт')).toBeVisible();
    await expect(page.getByText(`+380 ${phone.slice(1, 3)} ${phone.slice(3, 6)} ${phone.slice(6, 8)} ${phone.slice(8)}`)).toBeVisible();
    await expect(page.getByRole('link', { name: uk.done.reschedule })).toHaveAttribute('href', /\/b\/[A-Za-z0-9]{12}$/);
});

test('the contacts step explains invalid input before sending anything', async ({ page }) => {
    await stubTurnstile(page);
    const posts: Request[] = [];
    await page.route('**/bookings', (route) => {
        posts.push(route.request());

        return route.abort();
    });
    await openBooking(page);
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();

    await submitButton(page).click();
    await expect(page.getByText(uk.errors.nameRequired)).toBeVisible();
    await expect(page.getByText(uk.errors.phoneRequired)).toBeVisible();
    await expect(page.getByText(uk.errors.consentRequired)).toBeVisible();

    await page.getByLabel(uk.contacts.nameLabel, { exact: true }).fill('Олена1');
    await page.getByLabel(uk.contacts.phoneLabel, { exact: true }).pressSequentially('0441234567');
    await expect(page.getByText(uk.errors.nameChars)).toBeVisible();
    await expect(page.getByText('Код 044 не схожий на мобільний оператор України')).toBeVisible();
    expect(posts).toHaveLength(0);

    // «Назад» (і системна кнопка «Назад») повертає до вибору часу, введене не губиться.
    await page.goBack();
    await expect(page.getByRole('button', { name: uk.summary.next })).toBeEnabled();
    await page.getByRole('button', { name: uk.summary.next }).click();
    await expect(page.getByLabel(uk.contacts.nameLabel, { exact: true })).toHaveValue('Олена1');
});

test('409: the page offers the alternatives and retries with a new key and a new Turnstile token', async ({ page }) => {
    await stubTurnstile(page);
    const bodies: Body[] = [];
    const keys: string[] = [];
    await page.route('**/bookings', async (route) => {
        const body = route.request().postDataJSON() as Body;
        bodies.push(body);
        keys.push((await route.request().headerValue('idempotency-key')) ?? '');

        if (bodies.length === 1) {
            const start = body.start.replace(/T\d\d:\d\d/, 'T18:00');

            return route.fulfill(problem(409, { code: 'slot_taken', alternatives: [{ start, end: start.replace('T18:00', 'T19:00'), staff_id: body.staff_id }] }));
        }

        return route.fulfill(created(body));
    });

    await openBooking(page);
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();
    await fillContacts(page, 'Ірина', '0671234567');
    await submitButton(page).click();

    await expect(page.getByText(uk.notices.slotTaken)).toBeVisible();
    await page.getByRole('button', { name: /18:00–19:00/ }).click();
    await expect(page.getByText(/· 18:00–19:00/)).toBeVisible();
    await expect(page.getByLabel(uk.contacts.nameLabel, { exact: true })).toHaveValue('Ірина');

    await submitButton(page).click();
    await expect(page.getByRole('heading', { name: uk.done.confirmed })).toBeVisible();

    expect(bodies).toHaveLength(2);
    expect(bodies[1]?.start).toMatch(/T18:00/);
    expect(keys[0]).toMatch(/^[0-9a-f-]{36}$/);
    expect(keys[1]).not.toBe(keys[0]);
    expect(bodies[1]?.turnstile_token).not.toBe(bodies[0]?.turnstile_token);
});

test('409 slot_not_offered says the time is not available for booking (nobody took it) and offers the windows', async ({ page }) => {
    await stubTurnstile(page);
    await page.route('**/bookings', async (route) => {
        const body = route.request().postDataJSON() as Body;
        const start = body.start.replace(/T\d\d:\d\d/, 'T18:00');

        return route.fulfill(problem(409, { code: 'slot_not_offered', alternatives: [{ start, end: start.replace('T18:00', 'T19:00'), staff_id: body.staff_id }] }));
    });

    await openBooking(page);
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();
    await fillContacts(page, 'Ірина', '0671234567');
    await submitButton(page).click();

    await expect(page.getByText(uk.notices.slotNotOffered)).toBeVisible();
    await expect(page.getByText(uk.notices.slotTaken)).toHaveCount(0);
    await expect(page.getByRole('button', { name: /18:00–19:00/ })).toBeVisible();
});

test('422 contact_master shows the master contacts; a dropped connection retries with the same key', async ({ page }) => {
    await stubTurnstile(page);
    const keys: string[] = [];
    await page.route('**/bookings', async (route) => {
        keys.push((await route.request().headerValue('idempotency-key')) ?? '');

        if (keys.length === 1) {
            return route.abort('internetdisconnected');
        }

        return route.fulfill(problem(422, { code: 'contact_master', contacts: { phone: '+380671112233', instagram: { username: 'olena.nails', url: 'https://instagram.com/olena.nails' }, viber: null } }));
    });

    await openBooking(page);
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();
    await fillContacts(page, 'Ірина', '0671234567');

    await submitButton(page).click();
    await expect(page.getByText(uk.notices.network)).toBeVisible();

    await submitButton(page).click();
    await expect(page.getByText(uk.notices.contactMaster)).toBeVisible();
    await expect(page.getByRole('link', { name: '+380671112233' })).toHaveAttribute('href', 'tel:+380671112233');
    await expect(page.getByRole('link', { name: '@olena.nails' })).toHaveAttribute('href', 'https://instagram.com/olena.nails');
    expect(keys).toHaveLength(2);
    expect(keys[1]).toBe(keys[0]);
});

test('422 for the Turnstile token resets the widget and the server message is shown for the consent version', async ({ page }) => {
    await stubTurnstile(page);
    const tokens: string[] = [];
    await page.route('**/bookings', (route) => {
        tokens.push((route.request().postDataJSON() as Body).turnstile_token);

        return tokens.length === 1
            ? route.fulfill(problem(422, { code: 'validation_failed', errors: { turnstile_token: ['Не вдалося підтвердити, що ви не робот.'] } }))
            : route.fulfill(problem(422, { code: 'validation_failed', errors: { 'consent.document_version': ['Текст згоди оновився.'] } }));
    });

    await openBooking(page);
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();
    await fillContacts(page, 'Ірина', '0671234567');

    await submitButton(page).click();
    await expect(page.getByText(uk.notices.turnstileFailed)).toBeVisible();
    await submitButton(page).click();
    await expect(page.getByText(uk.notices.consentOutdated)).toBeVisible();
    await expect(page.getByRole('button', { name: uk.notices.reload })).toBeVisible();
    expect(tokens).toHaveLength(2);
    expect(tokens[1]).not.toBe(tokens[0]);
});

test('the consent text opens in a dialog', async ({ page }) => {
    await stubTurnstile(page);
    await openBooking(page);
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();

    await page.getByRole('button', { name: uk.contacts.consentLink }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Закрити' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('checkbox')).not.toBeChecked();
});
