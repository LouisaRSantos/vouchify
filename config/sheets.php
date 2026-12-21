<?php

// The old Google Sheet (the form responses). Jobs and commands only, never a page request (docs/rules.md, Old data import).
return [
    'id' => env('VOUCHIFY_GOOGLE_SHEET_ID'),
    'tab' => 'Form Responses',
    'report' => storage_path('app/private/import-dry-run.csv'),
    'key_file' => base_path('credentials/service-account.json'), // gitignored; the sheet must be shared with its client_email
];
