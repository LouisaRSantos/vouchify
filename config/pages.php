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
        ['key' => 'home', 'label' => 'Home', 'alt' => ['users.manage', 'Dashboard'], 'group' => 'Work', 'permission' => null, 'route' => 'home'],
        ['key' => 'requests', 'label' => 'Requests', 'group' => 'Work', 'permission' => ['requests.view_all', 'requests.view_own'], 'route' => 'requests.index'],
        ['key' => 'vouchers', 'label' => 'Vouchers', 'group' => 'Work', 'permission' => 'vouchers.view', 'route' => 'vouchers.index'],
        ['key' => 'customers', 'label' => 'Customers', 'group' => 'Work', 'permission' => 'customers.manage', 'route' => 'customers.index'],
        ['key' => 'ras', 'label' => 'RA records', 'group' => 'Work', 'permission' => 'ra.manage', 'route' => 'ras.index'],
        ['key' => 'file', 'label' => 'File a request', 'group' => 'Work', 'permission' => 'requests.file', 'route' => 'requests.create'],
        ['key' => 'issues', 'label' => 'Issue types', 'group' => 'Reference data', 'permission' => 'reference.manage', 'route' => 'issues.index'],
        ['key' => 'reasons', 'label' => 'Return reasons', 'group' => 'Reference data', 'permission' => 'reference.manage', 'route' => 'reasons.index'],
        ['key' => 'team', 'label' => 'People and roles', 'group' => 'System', 'permission' => 'users.manage', 'route' => 'team.index'],
        ['key' => 'settings', 'label' => 'Settings', 'group' => 'System', 'permission' => 'settings.manage', 'route' => 'settings.index'],
        ['key' => 'logs', 'label' => 'Activity', 'group' => 'System', 'permission' => 'logs.view', 'route' => 'logs.index'],
    ],
];
