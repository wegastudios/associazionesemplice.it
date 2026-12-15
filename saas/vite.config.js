import { readFileSync } from 'node:fs';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { trasformaTesti } from './resources/js/testi/trasforma.js';

// Testi che un'associazione può cambiare: quelli dell'area soci si collegano alla compilazione (Core\Contracts\OrgTexts).
const testi = JSON.parse(readFileSync(new URL('./resources/testi/catalogo.json', import.meta.url), 'utf8'));

// Si compila su GitHub Actions: sul server non c'è Node.
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: { base: null, includeAbsolute: false },
                compilerOptions: { nodeTransforms: [trasformaTesti(testi)] },
            },
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
