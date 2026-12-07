import { defineConfig, devices } from '@playwright/test';
import { e2eEnv } from './tests/e2e/env';

// E2E сторінки запису в мобільному viewport (задача 1.1.7, арх. 14.6 `e2e-public`). Іде проти запущеного стенда:
//
//   E2E_BASE_URL=http://localhost:8080 E2E_SLUG=demo npx playwright test     # dev (README, «Сторінка запису»)
//   E2E_BASE_URL=https://<staging> npx playwright test                       # staging
//
// Браузер: npx playwright install chromium (один раз на машину).
export default defineConfig({
    testDir: 'tests/e2e',
    outputDir: 'test-results',
    timeout: 60_000,
    expect: { timeout: 15_000 },
    // Сценарії пишуть у БД стенда й займають вікна, тож по одному.
    workers: 1,
    fullyParallel: false,
    forbidOnly: e2eEnv.ci,
    retries: 0,
    reporter: [['list']],
    use: {
        baseURL: e2eEnv.baseUrl,
        locale: 'uk-UA',
        timezoneId: 'Europe/Kyiv',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [{ name: 'mobile-chrome', use: { ...devices['Pixel 7'] } }],
});
