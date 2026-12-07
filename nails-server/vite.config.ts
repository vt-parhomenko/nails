import preact from '@preact/preset-vite';
import tailwindcss from '@tailwindcss/vite';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

// Публічні сторінки (арх. 11.2): тема й Tailwind — resources/css/public.css, острівці на Preact — resources/js/booking:
// запис (main.tsx, задача 1.1.7) і керування записом за посиланням /b/{code} (manage.tsx, задача 1.3.3); спільний код
// Vite виносить в окремі чанки. Бюджет кожного острівця — 30 КБ gzip (арх. 11.2): розмір після збірки перевіряє
// scripts/island-size.mjs (npm run size, CI). Адмінка етапу 3 збирається окремо (web-admin/ → public/admin).
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/public.css', 'resources/js/booking/main.tsx', 'resources/js/booking/manage.tsx'],
            refresh: true,
        }),
        preact(),
        tailwindcss(),
    ],
    server: {
        host: '0.0.0.0',
        port: 5173,
        strictPort: true,
        watch: {
            ignored: ['**/storage/framework/views/**', '**/vendor/**'],
        },
    },
});
