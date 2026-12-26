import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig } from 'vite';

export default defineConfig({
    // Lets one build serve PayHub from the top of a domain or from a folder ("/payhub"):
    // script chunks ask window.__assetUrl() for their address at run time (see lib/basePath.ts).
    // Font addresses are fixed up by the root view (resources/views/app.blade.php).
    experimental: {
        renderBuiltUrl(filename, { hostType, ssr }) {
            if (ssr) {
                return undefined;
            }

            if (hostType === 'js') {
                return { runtime: `window.__assetUrl(${JSON.stringify(filename)})` };
            }

            return undefined;
        },
    },
    server: {
        host: '127.0.0.1',
    },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            ssr: 'resources/js/ssr.ts',
            refresh: true,
            fonts: [
                // Staff pages and the classic guest theme.
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
                // One set per guest theme (App\Enums\GuestTheme::fontAliases). A page loads only its own.
                bunny('IBM Plex Sans', { weights: [400, 500, 600, 700] }),
                bunny('IBM Plex Mono', { weights: [500, 600] }),
                bunny('Sora', { weights: [400, 500, 600, 700] }),
                bunny('Bricolage Grotesque', { weights: [600, 700] }),
                bunny('Figtree', { weights: [400, 500, 600] }),
                bunny('DM Sans', { weights: [400, 500, 600, 700] }),
                bunny('Archivo', { weights: [400, 500, 600, 700, 800] }),
            ],
        }),
        inertia(),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        wayfinder({
            formVariants: true,
        }),
    ],
});
