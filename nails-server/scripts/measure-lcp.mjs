// Вимір LCP публічних сторінок у профілі «середній Android у 4G» (арх. 11.2: ціль LCP < 2 с; задача 1.3.5).
//
//   E2E_BASE_URL=http://localhost:8080 npm run lcp -- /demo /demo/book /b/<код>     # 5 холодних завантажень кожної
//   E2E_BASE_URL=… npm run lcp -- --runs=9 /demo
//
// Профіль — мобільний за замовчуванням Lighthouse: Chromium з viewport Pixel 7, затримка 150 мс, 1,6 Мбіт/с вниз,
// 750 Кбіт/с вгору, процесор у 4 рази повільніший; кеш вимкнено, кожне завантаження — у новому контексті. Це емуляція
// на машині розробника, а не справжній телефон і не edge Cloudflare (HTTP/2, кеш HTML), тож результат — орієнтир:
// остаточний вимір — на пристрої після появи домену (арх. 11.12, 19).
import { chromium, devices } from '@playwright/test';

const base = (process.env.E2E_BASE_URL ?? 'http://localhost:8080').replace(/\/$/, '');
const runsArg = process.argv.find((arg) => arg.startsWith('--runs='));
const runs = runsArg === undefined ? 5 : Number(runsArg.slice('--runs='.length));
const paths = process.argv.slice(2).filter((arg) => !arg.startsWith('--'));
const TARGET_MS = 2000;

const PROFILE = {
    latency: 150,
    downloadThroughput: (1.6 * 1024 * 1024) / 8,
    uploadThroughput: (750 * 1024) / 8,
    cpuSlowdown: 4,
};

// Спостерігач LCP з першого рядка документа; рядком, бо виконується в браузері.
const OBSERVE_LCP = `
    window.__lcp = { time: 0, element: '' };
    new PerformanceObserver((list) => {
        for (const entry of list.getEntries()) {
            window.__lcp = { time: entry.startTime, element: entry.element ? entry.element.tagName.toLowerCase() + (entry.url ? ' ' + entry.url.split('/').pop() : '') : '' };
        }
    }).observe({ type: 'largest-contentful-paint', buffered: true });
`;

const READ_METRICS = `(() => {
    const paint = performance.getEntriesByName('first-contentful-paint')[0];
    const navigation = performance.getEntriesByType('navigation')[0];
    const resources = performance.getEntriesByType('resource');
    return {
        lcp: window.__lcp.time,
        element: window.__lcp.element,
        fcp: paint ? paint.startTime : 0,
        ttfb: navigation ? navigation.responseStart : 0,
        bytes: (navigation ? navigation.transferSize : 0) + resources.reduce((sum, r) => sum + r.transferSize, 0),
        requests: resources.length + 1,
    };
})()`;

const median = (values) => {
    const sorted = [...values].sort((a, b) => a - b);

    return sorted[Math.floor(sorted.length / 2)];
};

if (paths.length === 0) {
    console.error('Вкажіть шляхи сторінок: npm run lcp -- /demo /demo/book');
    process.exit(1);
}

const browser = await chromium.launch();
let failed = false;

try {
    for (const path of paths) {
        const samples = [];

        for (let run = 0; run < runs; run++) {
            const context = await browser.newContext({ ...devices['Pixel 7'], locale: 'uk-UA', timezoneId: 'Europe/Kyiv' });
            const page = await context.newPage();
            const cdp = await context.newCDPSession(page);
            await cdp.send('Network.enable');
            await cdp.send('Network.setCacheDisabled', { cacheDisabled: true });
            await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: PROFILE.latency, downloadThroughput: PROFILE.downloadThroughput, uploadThroughput: PROFILE.uploadThroughput });
            await cdp.send('Emulation.setCPUThrottlingRate', { rate: PROFILE.cpuSlowdown });
            await page.addInitScript(OBSERVE_LCP);

            const response = await page.goto(`${base}${path}`, { waitUntil: 'networkidle' });

            if (response === null || !response.ok()) {
                throw new Error(`${path}: HTTP ${response?.status() ?? 'немає відповіді'}`);
            }

            // LCP фіксується до першої взаємодії; дамо острівцю домалюватися.
            await page.waitForTimeout(1500);
            samples.push(await page.evaluate(READ_METRICS));
            await context.close();
        }

        const lcp = median(samples.map((s) => s.lcp));
        const line = `${path}: ` + [
            `LCP ${Math.round(lcp)} мс (від ${Math.round(Math.min(...samples.map((s) => s.lcp)))} до ${Math.round(Math.max(...samples.map((s) => s.lcp)))})`,
            `FCP ${Math.round(median(samples.map((s) => s.fcp)))} мс`,
            `TTFB ${Math.round(median(samples.map((s) => s.ttfb)))} мс`,
            `${(median(samples.map((s) => s.bytes)) / 1024).toFixed(1)} КБ за ${median(samples.map((s) => s.requests))} запитів`,
            `LCP-елемент: ${samples[samples.length - 1].element || '—'}`,
        ].join(' · ');
        console.log(line);

        if (lcp >= TARGET_MS) {
            console.log(`::warning title=LCP ${path}::медіана ${Math.round(lcp)} мс не досягає цілі ${TARGET_MS} мс (арх. 11.2)`);
            failed = true;
        }
    }
} finally {
    await browser.close();
}

console.log(`Профіль: затримка ${PROFILE.latency} мс, 1,6/0,75 Мбіт/с, процесор ×${PROFILE.cpuSlowdown}, ${runs} холодних завантажень; ціль LCP < ${TARGET_MS} мс.`);
process.exit(failed ? 1 : 0);
