import preact from '@preact/preset-vite';
import tailwindcss from '@tailwindcss/vite';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

// Публічні сторінки (арх. 11.2): тема й Tailwind — resources/css/public.css, острівець запису на Preact —
// resources/js/booking (задача 1.1.7). Бюджет острівця — 30 КБ gzip (арх. 11.2): розмір після збірки друкує
// scripts/island-size.mjs (npm run size, CI). Адмінка етапу 3 збирається окремо (web-admin/ → public/admin).
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/public.css', 'resources/js/booking/main.tsx'],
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
