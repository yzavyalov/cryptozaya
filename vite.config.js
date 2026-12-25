import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/cold-wallet/create.mjs',
                'resources/js/cold-wallet/send.mjs',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
});
