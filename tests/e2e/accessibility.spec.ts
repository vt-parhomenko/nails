import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import { uk } from '../../resources/js/booking/lang/uk';
import { ukManage } from '../../resources/js/booking/lang/uk-manage';
import { e2eEnv } from './env';
import { bookViaApi, openBooking, pickFirstSlot } from './helpers';

/*
 * Базова доступність публічних сторінок (задача 1.3.5, арх. 11.2): axe-core за правилами WCAG 2.1 A і AA — мітки полів,
 * доступні назви кнопок і посилань, контраст тексту, ролі й атрибути ARIA — на лендінгу, кроках «Вибір» і «Контакти»
 * (зокрема з помилками полів), на сторінці керування записом і на сторінках помилок; видимий фокус з клавіатури.
 */

const WCAG = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];

async function expectNoViolations(page: Page): Promise<void> {
    const result = await new AxeBuilder({ page }).withTags(WCAG).analyze();
    const violations = result.violations.map((v) => `${v.id} (${v.impact ?? '-'}): ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`);

    expect(violations).toEqual([]);
}

/** Елемент у фокусі має видимий контур (outline чи тінь), а не лише зміну кольору, якої хтось може не помітити. */
async function expectVisibleFocus(page: Page): Promise<void> {
    const style = await page.evaluate(() => {
        const element = document.activeElement;
        const css = element instanceof HTMLElement ? getComputedStyle(element) : null;

        return css === null ? null : { tag: element?.tagName ?? '', outline: css.outlineStyle, width: css.outlineWidth, shadow: css.boxShadow };
    });

    expect(style).not.toBeNull();
    expect(style?.tag).not.toBe('BODY');
    expect((style?.outline !== 'none' && style?.width !== '0px') || style?.shadow !== 'none').toBe(true);
}

test('the landing has no WCAG A/AA violations', async ({ page }) => {
    await page.goto(`/${e2eEnv.slug}`);
    await expectNoViolations(page);
});

test('the booking steps have labelled fields, readable contrast and a visible keyboard focus', async ({ page }) => {
    await openBooking(page, e2eEnv.studioSlug);
    await pickFirstSlot(page);
    await expectNoViolations(page);

    // Фокус з клавіатури видно на картці послуги, дні календаря й вікні.
    await page.locator('section[aria-labelledby="services-heading"] button').first().focus();
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Tab');
    await expectVisibleFocus(page);

    await page.getByRole('button', { name: uk.summary.next }).click();
    await expectNoViolations(page);

    // Помилки полів пов'язані з полями й не ламають доступність.
    await page.getByRole('button', { name: new RegExp(`^${uk.contacts.submit}`) }).click();
    await expect(page.getByText(uk.errors.nameRequired)).toBeVisible();
    await expectNoViolations(page);

    await page.getByLabel(uk.contacts.nameLabel, { exact: true }).focus();
    await page.keyboard.press('Tab');
    await expect(page.getByLabel(uk.contacts.phoneLabel, { exact: true })).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expectVisibleFocusWithin(page);
});

test('the manage page and its reschedule step have no WCAG A/AA violations', async ({ page }) => {
    const booked = await bookViaApi(page, e2eEnv.slug);
    await page.goto(booked.managePath);
    await expectNoViolations(page);

    await page.getByRole('button', { name: ukManage.reschedule }).click();
    await expect(page.locator('section[aria-labelledby="calendar-heading"]').getByText(uk.calendar.loading)).toHaveCount(0);
    await expectNoViolations(page);
});

test('the error pages are in Ukrainian and have no WCAG A/AA violations', async ({ page }) => {
    // Тексти — resources/lang/uk/errors.php; стандартна англійська сторінка Laravel тут була б помилкою.
    expect((await page.goto('/no-such-master-e2e'))?.status()).toBe(404);
    await expect(page.getByRole('heading', { name: 'Сторінку не знайдено' })).toBeVisible();
    await expect(page.locator('html')).toHaveAttribute('lang', 'uk');
    await expectNoViolations(page);

    expect((await page.goto('/b/AAAAAAAAAAAA'))?.status()).toBe(404);
    await expect(page.getByRole('heading', { name: 'Посилання на запис недійсне' })).toBeVisible();
    await expectNoViolations(page);
});

/** Поле в рамці: контур малює обгортка (focus-within), а не саме поле. */
async function expectVisibleFocusWithin(page: Page): Promise<void> {
    const outline = await page.evaluate(() => {
        const wrapper = document.activeElement?.parentElement;

        return wrapper === null || wrapper === undefined ? 'none' : getComputedStyle(wrapper).outlineStyle;
    });

    expect(outline).not.toBe('none');
}
