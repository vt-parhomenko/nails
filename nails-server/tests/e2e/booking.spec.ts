import { expect, test, type Request } from '@playwright/test';
import { uk } from '../../resources/js/booking/lang/uk';
import { e2eEnv } from './env';
import { bookingResponse, bootstrapOf, displayPhone, downloadedText, fillContacts, openBooking, pickFirstSlot, randomPhone, stubTurnstile, submitButton } from './helpers';

/*
 * Сторінка запису соло-майстра /{slug}/book у мобільному viewport (задачі 1.1.7, 1.3.2, арх. 11.4). Студія — studio.spec.ts.
 *
 * «Запис проходить» іде повністю по-справжньому: дні й вікна з публічного API стенда, віджет Turnstile Cloudflare
 * (на dev і staging — тестові ключі, що пропускають будь-кого), POST /bookings створює запис у БД стенда.
 * Решта сценаріїв підміняє лише відповідь POST /bookings (409, 422, обрив зв'язку) і скрипт Turnstile, щоб
 * перевірити реакцію сторінки, нічого не записуючи.
 */

const SLUG = e2eEnv.slug;

type Body = { start: string; staff_id: string | null; addon_ids: string[]; service_id: string; turnstile_token: string };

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
                staff: { id: body.staff_id ?? 'assigned', display_name: 'Майстер' },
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

test('a client books a free window end to end and saves it to the calendar', async ({ page }) => {
    await openBooking(page, SLUG, '?src=link');
    // Соло: кроку «Майстер» немає, ціни — без «від».
    await expect(page.getByRole('heading', { name: uk.staff.heading })).toHaveCount(0);
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();

    await expect(page.getByRole('heading', { name: uk.contacts.heading })).toBeVisible();
    const phone = randomPhone();
    await fillContacts(page, 'Тест Плейрайт', phone);
    await expect(page.getByLabel(uk.contacts.phoneLabel, { exact: true })).toHaveValue(displayPhone(phone).slice(5));

    const response = bookingResponse(page);
    await submitButton(page).click();
    expect((await response).status()).toBe(201);

    await expect(page.getByRole('heading', { name: new RegExp(`${uk.done.confirmed}|${uk.done.pending}`) })).toBeVisible();
    await expect(page.getByText('Тест Плейрайт')).toBeVisible();
    await expect(page.getByText(displayPhone(phone))).toBeVisible();
    await expect(page.getByRole('link', { name: uk.done.reschedule })).toHaveAttribute('href', /\/b\/[A-Za-z0-9]{12}$/);

    // «Додати в календар»: .ics з цим записом (UTC), без даних клієнта.
    const created = ((await (await response).json()) as { data: { starts_at: string; manage_url: string } }).data;
    const download = page.waitForEvent('download');
    await page.getByRole('button', { name: uk.done.addToCalendar }).click();
    const file = await download;
    const ics = await downloadedText(file);

    expect(file.suggestedFilename()).toBe(`zapys-${created.starts_at.slice(0, 10)}.ics`);
    expect(ics).toContain('BEGIN:VEVENT');
    expect(ics).toContain(`DTSTART:${new Date(created.starts_at).toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '')}`);
    expect(ics.replace(/\r\n /g, '')).toContain(created.manage_url);
    expect(ics).not.toContain('Тест Плейрайт');
    expect(ics).not.toContain(phone.slice(1));
});

test('409 on real data: the window taken meanwhile offers the real alternatives and the contacts stay', async ({ page }) => {
    await openBooking(page, SLUG);
    const boot = await bootstrapOf(page);
    const slot = await pickFirstSlot(page);
    const serviceId = boot.services[0]?.id ?? '';
    await page.getByRole('button', { name: uk.summary.next }).click();
    const phone = randomPhone();
    await fillContacts(page, 'Ірина Плейрайт', phone);

    // Поки людина заповнювала форму, це вікно зайняв інший клієнт.
    const taken = await page.request.post(`${boot.api_url}/bookings`, {
        headers: { 'Idempotency-Key': crypto.randomUUID(), Accept: 'application/json' },
        data: { service_id: serviceId, addon_ids: [], staff_id: null, start: slot.start, name: 'Інший Клієнт', phone: randomPhone(), consent: { document_version: boot.consent.version }, src: null, turnstile_token: 'XXXX.DUMMY.TOKEN.XXXX' },
    });
    expect(taken.status()).toBe(201);

    const conflict = bookingResponse(page);
    await submitButton(page).click();
    expect((await conflict).status()).toBe(409);
    await expect(page.getByText(uk.notices.slotTaken)).toBeVisible();
    await expect(page.getByLabel(uk.contacts.nameLabel, { exact: true })).toHaveValue('Ірина Плейрайт');

    const alternative = page.getByRole('alert').getByRole('button').filter({ hasText: /\d\d:\d\d–\d\d:\d\d/ }).first();
    await alternative.click();
    const second = bookingResponse(page);
    await submitButton(page).click();
    expect((await second).status()).toBe(201);
    await expect(page.getByRole('heading', { name: new RegExp(`${uk.done.confirmed}|${uk.done.pending}`) })).toBeVisible();
});

test('the contacts step explains invalid input before sending anything', async ({ page }) => {
    await stubTurnstile(page);
    const posts: Request[] = [];
    await page.route('**/bookings', (route) => {
        posts.push(route.request());

        return route.abort();
    });
    await openBooking(page, SLUG);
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

            return route.fulfill(problem(409, { code: 'slot_taken', alternatives: [{ start, end: start.replace('T18:00', 'T19:00'), staff_id: body.staff_id ?? 'assigned' }] }));
        }

        return route.fulfill(created(body));
    });

    await openBooking(page, SLUG);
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

        return route.fulfill(problem(409, { code: 'slot_not_offered', alternatives: [{ start, end: start.replace('T18:00', 'T19:00'), staff_id: body.staff_id ?? 'assigned' }] }));
    });

    await openBooking(page, SLUG);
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

    await openBooking(page, SLUG);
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

    await openBooking(page, SLUG);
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
    await openBooking(page, SLUG);
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();

    await page.getByRole('button', { name: uk.contacts.consentLink }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Закрити' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('checkbox')).not.toBeChecked();
});
