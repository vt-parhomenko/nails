import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

// Острівець запису (Preact, Tailwind) додасть задача 1.1.7; адмінку — етап 3.
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/js/app.ts'],
            refresh: true,
        }),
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
