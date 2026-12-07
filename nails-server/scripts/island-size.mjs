// Розмір JS острівців публічних сторінок після `npm run build` (арх. 11.2: бюджет 30 КБ gzip на сторінку).
// Для кожного острівця рахує вхідний чанк і всі його статичні імпорти (спільні чанки теж — їх вантажить сторінка)
// з public/build/manifest.json, gzip рівня 9.
//
//   npm run build && npm run size            # друкує розміри; понад бюджет — попередження ::warning (GitHub Actions)
//   npm run size -- --strict                 # понад бюджет — код виходу 1 (CI-джоб quality з задачі 1.3.5)
import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';

const ISLANDS = [
    { entry: 'resources/js/booking/main.tsx', name: 'сторінки запису /{slug}/book' },
    { entry: 'resources/js/booking/manage.tsx', name: 'керування записом /b/{code}' },
];
const BUDGET_BYTES = 30 * 1024;
const BUILD_DIR = 'public/build';
const strict = process.argv.includes('--strict');

const manifest = JSON.parse(readFileSync(`${BUILD_DIR}/manifest.json`, 'utf8'));
const gzipSize = (file) => gzipSync(readFileSync(`${BUILD_DIR}/${file}`), { level: 9 }).length;
const kb = (bytes) => `${(bytes / 1024).toFixed(1)} КБ`;

let failed = false;

for (const { entry, name } of ISLANDS) {
    if (!(entry in manifest)) {
        console.error(`У ${BUILD_DIR}/manifest.json немає ${entry}: спершу npm run build.`);
        process.exit(1);
    }

    const files = new Set();
    const css = new Set();
    const visit = (key) => {
        const chunk = manifest[key];

        if (chunk === undefined || files.has(chunk.file)) {
            return;
        }

        files.add(chunk.file);
        (chunk.css ?? []).forEach((file) => css.add(file));
        (chunk.imports ?? []).forEach(visit);
    };
    visit(entry);

    let total = 0;

    for (const file of files) {
        const size = gzipSize(file);
        total += size;
        console.log(`  ${file}: ${kb(size)} gzip`);
    }

    for (const file of css) {
        console.log(`  ${file}: ${kb(gzipSize(file))} gzip (CSS, у бюджет JS не входить)`);
    }

    console.log(`JS острівця ${name}: ${kb(total)} gzip, бюджет ${kb(BUDGET_BYTES)}.`);

    if (total > BUDGET_BYTES) {
        const message = `JS острівця ${name} ${kb(total)} gzip перевищує бюджет ${kb(BUDGET_BYTES)} (арх. 11.2).`;
        console.log(`::${strict ? 'error' : 'warning'} title=Бюджет JS публічної сторінки::${message}`);
        failed = true;
    }
}

process.exit(failed && strict ? 1 : 0);
