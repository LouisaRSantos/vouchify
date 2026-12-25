<?php

/*
 * The Roles screen's pages (slice 22a). Source: the prototype-v2 MODS(). One row per page of the permission codes
 * (`page.action`); the screen draws a row of boxes for each. `actions` are the View / Add / Edit boxes the page has,
 * `extras` are the other codes of the page with their label. A test checks that every code of
 * RoleAndPermissionSeeder::PERMISSIONS is listed here exactly once, so a new code cannot be forgotten.
 *
 * Left out until their feature exists: logs.export (23b), api.retry (24c), items.edit (Items is read only).
 */
return [
    'groups' => [
        ['name' => 'Work', 'pages' => [
            ['key' => 'dashboard', 'title' => 'Dashboard', 'hint' => 'The home page with counts and charts.', 'actions' => ['view'], 'extras' => []],
            ['key' => 'requests', 'title' => 'Requests', 'hint' => 'Add files a claim. Edit fixes a returned one.', 'actions' => ['view', 'add', 'edit'],
                'extras' => ['endorse' => 'Endorse or return', 'approve' => 'Approve amounts', 'every' => 'See every customer', 'close' => 'Reject and reopen']],
            ['key' => 'vouchers', 'title' => 'Vouchers', 'hint' => 'Codes are made by the system, so there is no Add.', 'actions' => ['view'], 'extras' => ['resend' => 'Resend email', 'check' => 'Mark flagged as checked']],
            ['key' => 'customers', 'title' => 'Customers', 'hint' => 'Edit maps BOS codes to a customer.', 'actions' => ['view', 'edit'], 'extras' => []],
            ['key' => 'ras', 'title' => 'RA records', 'hint' => 'Records come from the ERP. Edit links them to requests.', 'actions' => ['view', 'edit'], 'extras' => []],
        ]],
        ['name' => 'Reference data', 'pages' => [
            ['key' => 'items', 'title' => 'Items', 'hint' => 'Items come from the BOS item master. Sync pulls the latest.', 'actions' => ['view'], 'extras' => ['sync' => 'Sync from BOS']],
            ['key' => 'issues', 'title' => 'Issue types', 'hint' => 'The choices customers get when filing.', 'actions' => ['view', 'add', 'edit'], 'extras' => []],
            ['key' => 'reasons', 'title' => 'Return reasons', 'hint' => 'Ready-made remarks for returns.', 'actions' => ['view', 'add', 'edit'], 'extras' => []],
        ]],
        ['name' => 'System', 'pages' => [
            ['key' => 'settings', 'title' => 'Settings', 'hint' => 'Rules, connections and background jobs.', 'actions' => ['view', 'edit'], 'extras' => ['run' => 'Run jobs']],
            ['key' => 'users', 'title' => 'Users', 'hint' => 'Edit covers name, role and sign-in.', 'actions' => ['view', 'add', 'edit'], 'extras' => []],
            ['key' => 'roles', 'title' => 'Roles and permissions', 'hint' => 'Add makes a new role. Edit renames one, turns it on or off and sets what it can do.', 'actions' => ['view', 'add', 'edit'], 'extras' => []],
            ['key' => 'logs', 'title' => 'Audit logs', 'hint' => 'Entries can never be changed.', 'actions' => ['view'], 'extras' => []],
            ['key' => 'api', 'title' => 'API logs', 'hint' => 'Calls to Shopify, the ERP and email.', 'actions' => ['view'], 'extras' => []],
        ]],
    ],
];
