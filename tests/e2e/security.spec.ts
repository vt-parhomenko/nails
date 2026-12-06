import { expect, test, type Page } from '@playwright/test';
import { uk } from '../../resources/js/booking/lang/uk';
import { ukManage } from '../../resources/js/booking/lang/uk-manage';
import { e2eEnv } from './env';
import { bookingResponse, bookViaApi, fillContacts, openBooking, pickFirstSlot, randomPhone, submitButton } from './helpers';

/*
 * Content-Security-Policy публічних сторінок у справжньому браузері (задача 1.3.4, арх. 11.2): лендінг, сторінка запису
 * зі справжнім віджетом Turnstile і сторінка керування записом працюють без жодного порушення CSP (inline-код дозволено
 * хешами, zod — без eval), а сторінки не вбудовуються в чужі фрейми.
 */

const SLUG = e2eEnv.slug;

/** Порушення CSP, які бачить сторінка (подія securitypolicyviolation), — збираються з першого рядка документа. */
async function watchViolations(page: Page): Promise<() => Promise<string[]>> {
    await page.addInitScript(() => {
        const store: string[] = [];
        (window as unknown as { __csp: string[] }).__csp = store;
        document.addEventListener('securitypolicyviolation', (event) => store.push(`${event.violatedDirective} ${event.blockedURI}`));
    });

    return () => page.evaluate(() => (window as unknown as { __csp: string[] }).__csp);
}

test('the landing runs under its policy, the lightbox included', async ({ page }) => {
    const violations = await watchViolations(page);
    const response = await page.goto(`/${SLUG}`);
    const policy = response?.headers()['content-security-policy'] ?? '';

    expect(policy).toContain("frame-ancestors 'none'");
    expect(policy).not.toContain('unsafe-inline');

    // Лайтбокс є, лише якщо в портфоліо демо-майстра є фото (у dev — так, на чистій БД CI — ні).
    const photo = page.locator('a[data-lightbox]').first();

    if ((await photo.count()) > 0) {
        await photo.click();
        await expect(page.locator('dialog#lightbox')).toBeVisible();
    }

    expect(await violations()).toEqual([]);
});

test('the booking page with the real Turnstile widget runs under its policy', async ({ page }) => {
    const violations = await watchViolations(page);
    await openBooking(page, SLUG);
    await pickFirstSlot(page);
    await page.getByRole('button', { name: uk.summary.next }).click();
    await fillContacts(page, 'Тест Безпека', randomPhone());

    // Запис проходить: віджет Turnstile (скрипт і iframe challenges.cloudflare.com) під політикою видав токен.
    const response = bookingResponse(page);
    await submitButton(page).click();
    expect((await response).status()).toBe(201);
    await expect(page.getByRole('heading', { name: new RegExp(`${uk.done.confirmed}|${uk.done.pending}`) })).toBeVisible();

    expect(await violations()).toEqual([]);
});

test('the manage page runs under its policy and refuses to be framed', async ({ page }) => {
    const booked = await bookViaApi(page, SLUG);
    const violations = await watchViolations(page);
    await page.goto(booked.managePath);
    await page.getByRole('button', { name: ukManage.reschedule }).click();
    await expect(page.locator('section[aria-labelledby="calendar-heading"]').getByText(uk.calendar.loading)).toHaveCount(0);

    expect(await violations()).toEqual([]);

    // Чужа сторінка не може вбудувати сторінку керування у фрейм (frame-ancestors 'none').
    await page.setContent(`<iframe src="${e2eEnv.baseUrl}${booked.managePath}"></iframe>`);
    await page.waitForTimeout(1000);
    const framed = page.frames().find((frame) => frame.url().includes('/b/'));
    expect(framed === undefined || (await framed.locator('#manage').count()) === 0).toBe(true);
});
