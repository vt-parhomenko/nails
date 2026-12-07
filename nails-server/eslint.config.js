import js from '@eslint/js';
import reactHooks from 'eslint-plugin-react-hooks';
import tseslint from 'typescript-eslint';

export default tseslint.config(
    {
        ignores: ['public/**', 'vendor/**', 'node_modules/**', 'storage/**', 'bootstrap/cache/**', 'playwright-report/**', 'test-results/**', 'evals/node_modules/**', 'evals/reports/**'],
    },
    js.configs.recommended,
    ...tseslint.configs.recommended,
    {
        // Острівець запису на Preact: ті самі правила хуків, що й для React.
        files: ['resources/js/**/*.tsx', 'resources/js/**/*.ts'],
        ...reactHooks.configs.flat['recommended-latest'],
    },
    {
        // Inline-скрипти Blade-сторінок (лайтбокс лендінгу) — звичайний JS у браузері без збірки.
        files: ['resources/views/**/*.js'],
        languageOptions: {
            sourceType: 'script',
            globals: { document: 'readonly', HTMLDialogElement: 'readonly' },
        },
    },
    {
        // Службові скрипти збірки й CI та раннер evals виконуються в Node.
        files: ['scripts/**/*.mjs', 'evals/scripts/**/*.mjs'],
        languageOptions: {
            globals: { console: 'readonly', process: 'readonly', fetch: 'readonly' },
        },
    },
);
