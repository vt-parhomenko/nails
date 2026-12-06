import { defineConfig } from 'vitest/config';

// Unit-тести острівця запису (чиста логіка: телефон, ім'я, дати, форматування, розбір відповідей API).
// Наскрізний потік у браузері — Playwright (tests/e2e, playwright.config.ts).
export default defineConfig({
    test: {
        include: ['resources/js/**/*.test.ts'],
        environment: 'node',
    },
});
