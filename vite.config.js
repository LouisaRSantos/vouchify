import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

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
            ],
            refresh: true,
        }),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
