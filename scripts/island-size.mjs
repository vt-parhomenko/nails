// Розмір JS острівця запису після `npm run build` (арх. 11.2: бюджет 30 КБ gzip; задача 1.1.7 — поки попередження).
// Рахує вхідний чанк і всі його статичні імпорти з public/build/manifest.json, gzip рівня 9.
//
//   npm run build && npm run size            # друкує розмір; понад бюджет — попередження ::warning (GitHub Actions)
//   npm run size -- --strict                 # понад бюджет — код виходу 1 (для 1.3.5, коли бюджет стане помилкою CI)
import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';

const ENTRY = 'resources/js/booking/main.tsx';
const BUDGET_BYTES = 30 * 1024;
const BUILD_DIR = 'public/build';
const strict = process.argv.includes('--strict');

const manifest = JSON.parse(readFileSync(`${BUILD_DIR}/manifest.json`, 'utf8'));

if (!(ENTRY in manifest)) {
    console.error(`У ${BUILD_DIR}/manifest.json немає ${ENTRY}: спершу npm run build.`);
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
visit(ENTRY);

const gzipSize = (file) => gzipSync(readFileSync(`${BUILD_DIR}/${file}`), { level: 9 }).length;
const kb = (bytes) => `${(bytes / 1024).toFixed(1)} КБ`;

let total = 0;

for (const file of files) {
    const size = gzipSize(file);
    total += size;
    console.log(`  ${file}: ${kb(size)} gzip`);
}

for (const file of css) {
    console.log(`  ${file}: ${kb(gzipSize(file))} gzip (CSS, у бюджет JS не входить)`);
}

console.log(`JS острівця запису: ${kb(total)} gzip, бюджет ${kb(BUDGET_BYTES)}.`);

if (total > BUDGET_BYTES) {
    const message = `JS острівця запису ${kb(total)} gzip перевищує бюджет ${kb(BUDGET_BYTES)} (арх. 11.2).`;
    console.log(`::warning title=Бюджет JS сторінки запису::${message}`);
    process.exit(strict ? 1 : 0);
}
