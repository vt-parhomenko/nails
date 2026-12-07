import { expect, test } from '@playwright/test';
import { uk } from '../../resources/js/booking/lang/uk';
import { ukManage } from '../../resources/js/booking/lang/uk-manage';
import { HISTORY_MARK } from '../../resources/js/booking/platform/web';
import { e2eEnv } from './env';
import { bookingBootstrap, bookViaApi, downloadedText, postBookingViaApi } from './helpers';

/*
 * Керування записом за посиланням /b/{code} у мобільному viewport (задача 1.3.3, арх. 11.5). Запис створюється
 * справжнім POST /bookings стенда (Turnstile — тестовий ключ), далі все — на справжніх даних: деталі, перенесення з
 * вікнами без самого запису, 409, коли новий час щойно зайняли, скасування з підтвердженням і 404 для чужого коду.
 */

const SLUG = e2eEnv.slug;

/** «2026-12-08T10:00:00+02:00» → «10:00». */
const timeOf = (moment: string): string => moment.slice(11, 16);

test('the link shows the booking and lets the client move it to another day', async ({ page }) => {
    const booked = await bookViaApi(page, SLUG);
    const response = await page.goto(booked.managePath);

    expect(response?.status()).toBe(200);
    expect(response?.headers()['cache-control']).toContain('no-store');
    expect(response?.headers()['referrer-policy']).toBe('no-referrer');
    expect(response?.headers()['x-robots-tag']).toContain('noindex');
    await expect(page.getByRole('heading', { level: 2, name: new RegExp(`${ukManage.status.confirmed}|${ukManage.status.pending}`) })).toBeVisible();
    await expect(page.getByText(`${timeOf(booked.start)}–${timeOf(booked.end)}`)).toBeVisible();

    // .ics з цієї сторінки — з посиланням на неї ж.
    const download = page.waitForEvent('download');
    await page.getByRole('button', { name: uk.done.addToCalendar }).click();
    expect((await downloadedText(await download)).replace(/\r\n /g, '')).toContain(booked.managePath);

    await page.getByRole('button', { name: ukManage.reschedule }).click();
    await expect(page.getByRole('heading', { level: 1, name: ukManage.rescheduleTitle })).toBeVisible();

    // Інший день, ніж запис: друга активна дата календаря (за потреби — у наступному місяці).
    const calendar = page.locator('section[aria-labelledby="calendar-heading"]');
    await expect(calendar.getByText(uk.calendar.loading)).toHaveCount(0);
    const bookedDay = String(Number(booked.start.slice(8, 10)));
    let day = calendar.locator('button:enabled').filter({ hasText: /^\d+$/ }).filter({ hasNotText: new RegExp(`^${bookedDay}$`) }).first();

    if ((await day.count()) === 0) {
        await calendar.getByRole('button', { name: uk.calendar.nextMonth }).click();
        await expect(calendar.getByText(uk.calendar.loading)).toHaveCount(0);
        day = calendar.locator('button:enabled').filter({ hasText: /^\d+$/ }).first();
    }

    const slotsResponse = page.waitForResponse((r) => r.url().includes(`${booked.managePath.replace('/b/', '/api/public/v1/b/')}/slots?`) && r.ok());
    await day.click();
    const slots = ((await (await slotsResponse).json()) as { data: { slots: Array<{ start: string; end: string }> } }).data.slots;
    const target = slots[0];

    if (target === undefined) {
        throw new Error('The chosen day has no windows.');
    }

    await page.locator('section[aria-labelledby="slots-heading"]').getByRole('button').first().click();
    const reschedule = page.waitForResponse((r) => r.url().endsWith('/reschedule') && r.request().method() === 'POST');
    await page.getByRole('button', { name: new RegExp(`^${ukManage.submit.split(' · ')[0]}`) }).click();
    expect((await reschedule).status()).toBe(200);

    await expect(page.getByRole('status')).toHaveText(new RegExp(`${ukManage.rescheduledNow}|${ukManage.rescheduledPending}`));
    await expect(page.getByText(`${timeOf(target.start)}–${timeOf(target.end)}`)).toBeVisible();

    // Після перезавантаження — той самий новий час із сервера. Закритий крок «Перенести» знімає свій запис історії
    // (history.back() у WebPlatform) асинхронно: перезавантаження посеред цього переходу браузер обриває (ERR_ABORTED).
    await page.waitForFunction((mark) => !(typeof history.state === 'object' && history.state !== null && mark in history.state), HISTORY_MARK);
    await page.reload();
    await expect(page.getByText(`${timeOf(target.start)}–${timeOf(target.end)}`)).toBeVisible();
});

test('a time taken meanwhile offers the real alternatives', async ({ page }) => {
    const booked = await bookViaApi(page, SLUG);
    await page.goto(booked.managePath);
    await page.getByRole('button', { name: ukManage.reschedule }).click();

    const calendar = page.locator('section[aria-labelledby="calendar-heading"]');
    await expect(calendar.getByText(uk.calendar.loading)).toHaveCount(0);
    const slotsResponse = page.waitForResponse((r) => r.url().includes('/slots?') && r.ok());
    await calendar.locator('button:enabled').filter({ hasText: /^\d+$/ }).last().click();
    const slots = ((await (await slotsResponse).json()) as { data: { slots: Array<{ start: string; end: string }> } }).data.slots;
    const index = slots.findIndex((slot) => slot.start !== booked.start);
    const target = slots[index];

    if (target === undefined) {
        throw new Error('No other window on the chosen day.');
    }

    await page.locator('section[aria-labelledby="slots-heading"]').getByRole('button').nth(index).click();

    // Поки клієнт вирішував, цей час зайняв інший клієнт.
    expect((await postBookingViaApi(page, await bookingBootstrap(page, SLUG), target.start)).status).toBe(201);

    const conflict = page.waitForResponse((r) => r.url().endsWith('/reschedule'));
    await page.getByRole('button', { name: new RegExp(`^${ukManage.submit.split(' · ')[0]}`) }).click();
    expect((await conflict).status()).toBe(409);
    await expect(page.getByText(uk.notices.slotTaken)).toBeVisible();

    const alternative = page.getByRole('alert').getByRole('button').filter({ hasText: /\d\d:\d\d–\d\d:\d\d/ }).first();
    await alternative.click();
    const second = page.waitForResponse((r) => r.url().endsWith('/reschedule'));
    await page.getByRole('button', { name: new RegExp(`^${ukManage.submit.split(' · ')[0]}`) }).click();
    expect((await second).status()).toBe(200);
    await expect(page.getByRole('status')).toBeVisible();
});

test('the client cancels after confirming and can book again', async ({ page }) => {
    const booked = await bookViaApi(page, SLUG);
    await page.goto(booked.managePath);

    // Відмова в діалозі нічого не скасовує.
    page.once('dialog', (dialog) => void dialog.dismiss());
    await page.getByRole('button', { name: ukManage.cancel }).click();
    await expect(page.getByRole('heading', { level: 2, name: new RegExp(`${ukManage.status.confirmed}|${ukManage.status.pending}`) })).toBeVisible();

    page.once('dialog', (dialog) => {
        expect(dialog.message()).toBe(ukManage.cancelConfirm);
        void dialog.accept();
    });
    const cancel = page.waitForResponse((r) => r.url().endsWith('/cancel'));
    await page.getByRole('button', { name: ukManage.cancel }).click();
    expect((await cancel).status()).toBe(200);

    await expect(page.getByRole('heading', { level: 2, name: ukManage.status.cancelled })).toBeVisible();
    await expect(page.getByRole('status')).toHaveText(ukManage.cancelledNow);
    await expect(page.getByRole('button', { name: ukManage.cancel })).toHaveCount(0);
    await expect(page.getByRole('button', { name: ukManage.reschedule })).toHaveCount(0);
    await expect(page.getByRole('link', { name: ukManage.bookAgain })).toHaveAttribute('href', `/${SLUG}/book`);

    await page.reload();
    await expect(page.getByRole('heading', { level: 2, name: ukManage.status.cancelled })).toBeVisible();

    // Час звільнився: інший клієнт записується саме на нього.
    expect((await postBookingViaApi(page, await bookingBootstrap(page, SLUG), booked.start)).status).toBe(201);
});

test('an unknown link is a private 404', async ({ page }) => {
    const response = await page.goto('/b/AAAAAAAAAAAA');

    expect(response?.status()).toBe(404);
    expect(response?.headers()['cache-control']).toContain('no-store');
    expect(response?.headers()['referrer-policy']).toBe('no-referrer');
});
