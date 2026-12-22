<?php

return [
    // The shared key the RA app sends as `Authorization: Bearer <key>` (docs/rules.md, RA). Empty = the endpoint is off.
    'api_key' => env('RA_API_KEY'),
];
