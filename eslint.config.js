import js from '@eslint/js';
import reactHooks from 'eslint-plugin-react-hooks';
import tseslint from 'typescript-eslint';

export default tseslint.config(
    {
        ignores: ['public/**', 'vendor/**', 'node_modules/**', 'storage/**', 'bootstrap/cache/**', 'playwright-report/**', 'test-results/**'],
    },
    js.configs.recommended,
    ...tseslint.configs.recommended,
    {
        // Острівець запису на Preact: ті самі правила хуків, що й для React.
        files: ['resources/js/**/*.tsx', 'resources/js/**/*.ts'],
        ...reactHooks.configs.flat['recommended-latest'],
    },
    {
        // Службові скрипти збірки й CI виконуються в Node.
        files: ['scripts/**/*.mjs'],
        languageOptions: {
            globals: { console: 'readonly', process: 'readonly' },
        },
    },
);
