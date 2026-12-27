<?php

/*
 * The Audit logs screen (slice 23, docs/rules.md, Logging): how a row of `activity_logs` or `request_events` is shown.
 * The kind is worked out in SQL from the action, so the chips can count and filter on the server.
 */
return [
    // key => [label, icon]. The icons are the prototype's `LC`, drawn in logs.js.
    'kinds' => [
        'requests' => 'Request',
        'vouchers' => 'Voucher',
        'users' => 'Users',
        'roles' => 'Roles',
        'settings' => 'Settings',
        'system' => 'System',
    ],

    // activity_logs: the first matching prefix wins, anything else is System (customers, items, reference lists, jobs)
    'activity_kinds' => [
        'login' => 'users',
        'logout' => 'users',
        'user.' => 'users',
        'voucher.' => 'vouchers',
        'password.' => 'users',
        'role.' => 'roles',
        'setting.' => 'settings',
        'settings.' => 'settings',
    ],

    // request_events: these are Voucher, every other event is Request
    'voucher_events' => ['code_created', 'code_failed', 'code_used', 'emailed', 'email_resent'],

    // action => sentence. An action not listed is shown from its name ("code_failed" becomes "Code failed").
    'labels' => [
        'login' => 'Signed in',
        'login.failed' => 'Failed sign-in',
        'logout' => 'Signed out',
        'user.created' => 'Added a user',
        'user.updated' => 'Updated a user',
        'user.password_set' => 'Set a password',
        'user.invite_sent' => 'Sent an invite',
        'user.invite_failed' => 'Could not send an invite',
        'password.code_requested' => 'Asked for a password code',
        'password.code_failed' => 'Entered a wrong password code',
        'password.reset' => 'Reset a password',
        'role.created' => 'Added a role',
        'role.updated' => 'Updated a role',
        'role.permission_changed' => 'Changed what a role can do',
        'voucher.checked' => 'Marked a voucher as checked',
        'setting.changed' => 'Changed a setting',
        'settings.test_requested' => 'Tested a connection',
        'settings.job_requested' => 'Ran a job',
        'item.sync_requested' => 'Synced items from BOS',
        'customer.created' => 'Added a customer',
        'customer.code_added' => 'Added a BOS code',
        'customer.code_updated' => 'Updated a BOS code',
        'customer.code_confirmed' => 'Confirmed a BOS code',
        'customer.code_unconfirmed' => 'Unconfirmed a BOS code',
        'customer.code_removed' => 'Removed a BOS code',
        'issue_type.created' => 'Added an issue type',
        'issue_type.updated' => 'Updated an issue type',
        'return_reason.created' => 'Added a return reason',
        'return_reason.updated' => 'Updated a return reason',
        'filed' => 'Filed a request',
        'fixed' => 'Fixed and sent a request again',
        'endorsed' => 'Endorsed a request',
        'returned' => 'Returned a request',
        'approved' => 'Approved a request',
        'sent_back' => 'Sent a request back',
        'rejected' => 'Rejected a request',
        'reopened' => 'Reopened a request',
        'covered' => 'Covered a request',
        'edited' => 'Edited a request',
        'confirmed' => 'Confirmed an RA request',
        'photo_asked' => 'Asked the customer for a photo',
        'erp_checked' => 'Checked the DR in BOS',
        'imported' => 'Imported a request from the old sheet',
        'sheet_updated' => 'Updated a request from the old sheet',
        'code_created' => 'Created a voucher code',
        'code_failed' => 'Could not create a voucher code',
        'code_used' => 'A voucher code was used',
        'emailed' => 'Emailed the customer',
        'email_resent' => 'Sent the voucher email again',
    ],
];
