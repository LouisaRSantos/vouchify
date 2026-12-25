import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

// After a build: public/build/sw-assets.js, read by public/sw.js. BUILD changes with every build (so the installed app
// updates); SHELL is what the app keeps at once: the shell's and sign-in's styles and scripts, with what they import, and the fonts.
// The other built files are kept the first time they load. See docs/optimization.md, Installed app.
const SHELL = ['resources/css/app.css', 'resources/css/shell.css', 'resources/js/shell.js', 'resources/css/login.css', 'resources/js/app.js'];
let out; // the build folder (public/build, or --outDir)
const swAssets = {
    name: 'sw-assets',
    apply: 'build',
    configResolved(c) {
        out = c.build.outDir;
    },
    closeBundle() {
        const raw = readFileSync(join(out, 'manifest.json'), 'utf8');
        const m = JSON.parse(raw);
        const files = new Set();
        const add = (k) => {
            const e = m[k];
            if (!e || files.has(e.file)) return;
            files.add(e.file);
            (e.css ?? []).forEach((c) => files.add(c));
            (e.imports ?? []).forEach(add);
        };
        SHELL.forEach(add);
        Object.values(m).forEach((e) => e.file.endsWith('.woff2') && files.add(e.file));
        const id = createHash('sha256').update(raw).digest('hex').slice(0, 12);
        const list = JSON.stringify([...files].map((f) => '/build/' + f));
        writeFileSync(join(out, 'sw-assets.js'), `self.BUILD = '${id}';\nself.SHELL = ${list};\n`);
    },
};

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/login.css',
                'resources/css/shell.css',
                'resources/css/lists.css',
                'resources/css/requests.css',
                'resources/css/request.css',
                'resources/css/customers.css',
                'resources/css/items.css',
                'resources/css/dashboard.css',
                'resources/css/file.css',
                'resources/css/settings.css',
                'resources/css/users.css',
                'resources/css/roles.css',
                'resources/css/vouchers.css',
                'resources/css/logs.css',
                'resources/css/api-logs.css',
                'resources/css/my-requests.css',
                'resources/css/my-vouchers.css',
                'resources/css/my-orders.css',
                'resources/css/customer-home.css',
                'resources/css/reveal.css',
                'resources/js/app.js',
                'resources/js/shell.js',
                'resources/js/reference.js',
                'resources/js/requests.js',
                'resources/js/request.js',
                'resources/js/customers.js',
                'resources/js/items.js',
                'resources/js/dashboard.js',
                'resources/js/file.js',
                'resources/js/roles.js',
                'resources/js/settings.js',
                'resources/js/users.js',
                'resources/js/vouchers.js',
                'resources/js/ras.js',
                'resources/js/logs.js',
                'resources/js/api-logs.js',
                'resources/js/my-requests.js',
                'resources/js/my-vouchers.js',
                'resources/js/my-orders.js',
                'resources/js/customer-home.js',
            ],
            refresh: true,
        }),
        swAssets,
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
