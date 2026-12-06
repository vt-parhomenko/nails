import { expect, test } from '@playwright/test';
import { uk } from '../../resources/js/booking/lang/uk';
import { demoStudio, e2eEnv } from './env';
import { addonChip, bookingResponse, downloadedText, fillContacts, openBooking, pickFirstSlot, randomPhone, serviceCard, staffChoice, submitButton } from './helpers';

/*
 * Сторінка запису студії (задача 1.3.2, арх. 6.4, 11.4, 11.6) на справжніх даних демо-студії (demo:seed --studio,
 * App\Modules\Ops\Support\DemoStudio): «Будь-який вільний» і ціни майстрів, комбо зі знижкою й діапазоном часу,
 * додаткові послуги, клієнт із чорного списку. Записи справді створюються в БД стенда.
 */

const SLUG = e2eEnv.studioSlug;

test('studio: any free master by default with «from» prices, a chosen master gets their own prices', async ({ page }) => {
    await openBooking(page, SLUG);

    await expect(staffChoice(page, uk.staff.any)).toHaveAttribute('aria-pressed', 'true');
    await expect(staffChoice(page, demoStudio.owner)).toContainText('650 ₴');
    await expect(staffChoice(page, demoStudio.master)).toContainText('700 ₴');
    await expect(serviceCard(page, demoStudio.manicure)).toContainText('від 650 ₴');

    await staffChoice(page, demoStudio.master).click();
    await expect(staffChoice(page, demoStudio.master)).toHaveAttribute('aria-pressed', 'true');
    await expect(serviceCard(page, demoStudio.manicure)).toContainText('700 ₴');
    await expect(serviceCard(page, demoStudio.manicure)).not.toContainText('від');

    // Комбо майстриня не робить: вибір повертається до «будь-якого», у рядку — лише ті, хто виконує комбо.
    await serviceCard(page, demoStudio.combo).click();
    await expect(staffChoice(page, uk.staff.any)).toHaveAttribute('aria-pressed', 'true');
    await expect(staffChoice(page, demoStudio.master)).toHaveCount(0);
    await expect(serviceCard(page, demoStudio.combo)).toContainText('−10%');
    await expect(serviceCard(page, demoStudio.combo)).toContainText('1 500 ₴');
});

test('studio: a combo with an addon for any free master is booked end to end with the master assigned by the server', async ({ page }) => {
    await openBooking(page, SLUG, '?src=qr');
    await serviceCard(page, demoStudio.combo).click();
    await addonChip(page, demoStudio.french).click();
    await expect(addonChip(page, demoStudio.french)).toHaveAttribute('aria-pressed', 'true');
    await expect(addonChip(page, demoStudio.french)).toContainText('+20 хв · +150 ₴');

    const slot = await pickFirstSlot(page);
    // Комбо — діапазоном і з поясненням (арх. 11.4); 210 + 20 хв.
    await expect(page.getByText(new RegExp(`«${demoStudio.combo.replace('+', '\\+')}» — усі послуги одним візитом`))).toBeVisible();
    await expect(page.getByText(/3 год 50 хв/)).toBeVisible();
    await expect(page.locator('section[aria-labelledby="slots-heading"] button').first()).toHaveText(/^\d\d:\d\d – \d\d:\d\d$/);
    expect((Date.parse(slot.end) - Date.parse(slot.start)) / 60_000).toBe(230);

    await page.getByRole('button', { name: uk.summary.next }).click();
    await expect(page.getByText(`${demoStudio.combo} + ${demoStudio.french}`)).toBeVisible();
    await expect(page.getByText(uk.staff.anyLong)).toBeVisible();
    const phone = randomPhone();
    await fillContacts(page, 'Студія Плейрайт', phone);

    const response = bookingResponse(page);
    await submitButton(page).click();
    const answer = await response;
    expect(answer.status()).toBe(201);
    const body = answer.request().postDataJSON() as { staff_id: string | null; addon_ids: string[]; src: string };
    expect(body.staff_id).toBeNull();
    expect(body.addon_ids).toHaveLength(1);
    expect(body.src).toBe('qr');

    await expect(page.getByRole('heading', { name: new RegExp(`${uk.done.confirmed}|${uk.done.pending}`) })).toBeVisible();
    const details = page.locator('dl');
    await expect(details).toContainText(demoStudio.combo);
    await expect(details).toContainText(demoStudio.french);
    // Комбо виконує лише власниця — її й призначено.
    await expect(details).toContainText(demoStudio.owner);
    await expect(details).toContainText('1 500 ₴');

    const download = page.waitForEvent('download');
    await page.getByRole('button', { name: uk.done.addToCalendar }).click();
    const ics = (await downloadedText(await download)).replace(/\r\n /g, '');
    expect(ics).toContain(`SUMMARY:${demoStudio.combo} + ${demoStudio.french} — `);
    expect(ics).toContain(`Майстер: ${demoStudio.owner}`);
});

test('studio: a client from the blacklist is asked to contact the master', async ({ page }) => {
    await openBooking(page, SLUG);
    await serviceCard(page, demoStudio.manicure).click();
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();
    await fillContacts(page, 'Заблокована', demoStudio.blockedPhone);

    const response = bookingResponse(page);
    await submitButton(page).click();
    expect((await response).status()).toBe(422);

    await expect(page.getByText(uk.notices.contactMaster)).toBeVisible();
    await expect(page.getByRole('link', { name: `@${demoStudio.instagram}` })).toHaveAttribute('href', `https://instagram.com/${demoStudio.instagram}`);
    await expect(page.getByRole('link', { name: /^\+380/ })).toHaveAttribute('href', /^tel:\+380/);
    // Введене лишається: людина може виправити номер, якщо помилилася.
    await expect(page.getByLabel(uk.contacts.nameLabel, { exact: true })).toHaveValue('Заблокована');
});
