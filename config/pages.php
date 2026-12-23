<?php

/*
 * The staff pages, in nav order. Source: the prototype's pages() in docs/design/prototype.html.
 * A role sees a page when it holds the permission (never by role name: docs/rules.md).
 * A page shows in the nav only once its route exists, so nothing leads to a dead link.
 * To add a screen: register its route with this name; the nav picks it up.
 *
 * key        id used by the front end (icon, current tab)
 * label      nav text; 'alt' => [permission, label] swaps it for someone who holds that permission
 * group      Work, Reference data or System (the sidebar headings)
 * permission null = every signed-in staff member; a list = any one of them is enough
 * route      route name
 */
return [
    'pages' => [
        ['key' => 'home', 'label' => 'Home', 'alt' => ['dashboard.view', 'Dashboard'], 'group' => 'Work', 'permission' => null, 'route' => 'home'],
        ['key' => 'requests', 'label' => 'Requests', 'group' => 'Work', 'permission' => 'requests.view', 'route' => 'requests.index'],
        ['key' => 'vouchers', 'label' => 'Vouchers', 'group' => 'Work', 'permission' => 'vouchers.view', 'route' => 'vouchers.index'],
        ['key' => 'customers', 'label' => 'Customers', 'group' => 'Work', 'permission' => 'customers.view', 'route' => 'customers.index'],
        ['key' => 'ras', 'label' => 'RA records', 'group' => 'Work', 'permission' => 'ras.view', 'route' => 'ras.index'],
        ['key' => 'file', 'label' => 'File a request', 'group' => 'Work', 'permission' => 'requests.add', 'route' => 'requests.create'],
        ['key' => 'items', 'label' => 'Items', 'group' => 'Reference data', 'permission' => 'items.view', 'route' => 'items.index'],
        ['key' => 'issues', 'label' => 'Issue types', 'group' => 'Reference data', 'permission' => 'issues.view', 'route' => 'issues.index'],
        ['key' => 'reasons', 'label' => 'Return reasons', 'group' => 'Reference data', 'permission' => 'reasons.view', 'route' => 'reasons.index'],
        ['key' => 'users', 'label' => 'Users', 'group' => 'System', 'permission' => 'users.view', 'route' => 'users.index'],
        ['key' => 'roles', 'label' => 'Roles', 'group' => 'System', 'permission' => 'roles.view', 'route' => 'roles.index'],
        ['key' => 'settings', 'label' => 'Settings', 'group' => 'System', 'permission' => 'settings.view', 'route' => 'settings.index'],
        ['key' => 'logs', 'label' => 'Audit logs', 'group' => 'System', 'permission' => 'logs.view', 'route' => 'logs.index'],
        ['key' => 'api', 'label' => 'API logs', 'group' => 'System', 'permission' => 'api.view', 'route' => 'api.index'],
    ],

    // The customer pages (slice 31a), same fields, checked against the Customer role's permissions. Vouchers joined in slice 32a; Orders joined in slice 34b, the File
    // egg in slice 33.
    'customer' => [
        ['key' => 'home', 'label' => 'Home', 'group' => 'Work', 'permission' => null, 'route' => 'home'],
        ['key' => 'orders', 'label' => 'Orders', 'group' => 'Work', 'permission' => null, 'route' => 'my.orders'], // slice 34b: every customer, their own
        ['key' => 'requests', 'label' => 'Requests', 'group' => 'Work', 'permission' => 'requests.view', 'route' => 'my.requests'],
        ['key' => 'vouchers', 'label' => 'Vouchers', 'group' => 'Work', 'permission' => 'vouchers.view', 'route' => 'my.vouchers'],
    ],
];
