import { defineConfig } from 'vitest/config';

// Unit-тести острівця запису (чиста логіка: телефон, ім'я, дати, форматування, розбір відповідей API) і раннера evals
// агента майстра (evals/scripts: підсумок прогону, умови CI, вибір моделі — задача 1.5.7).
// Наскрізний потік у браузері — Playwright (tests/e2e, playwright.config.ts).
export default defineConfig({
    test: {
        include: ['resources/js/**/*.test.ts', 'evals/scripts/**/*.test.mjs'],
        environment: 'node',
    },
});
