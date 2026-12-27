# Optimization

How to meet the performance goals. These are strict, and code enforces them (see Enforcement).

## Goals
- Max 3 database queries per HTTP request, counting session and auth, on every connection (`erp` too).
- Max 200 ms server time per request on localhost.
  One exception: sign-in (`POST /login`) may take 600 ms, because the bcrypt check (cost 12) alone takes about
  300 ms. Security wins over speed there (user's decision, 2026-12-21). Its 3-query limit stays.
  `POST /api/users` and a `PATCH /api/users/{id}` that sets a password may take 600 ms for the same reason (user's OK, 2026-12-21).
  `POST /api/invite/{token}` (a person sets their password from the emailed link) too (slice 21b).
  The Google callback (`GET /auth/google/callback`) may take 1500 ms: it makes two calls to Google that we do not
  control (user's OK, 2026-12-21). Its 3-query limit stays. No other route gets an exception without the user's OK.
- A module and its data on screen in under 1 second on localhost.

## Setup that makes the budget possible
- `SESSION_DRIVER=file` and `CACHE_STORE=file`, in `.env.example` and in `.env`. The database
  drivers would spend the whole budget on the session alone. Claude cannot edit `.env`: ask the user to.
- OPcache on for the local PHP, including the CLI one that `php artisan serve` uses:
  `zend_extension=opcache`, `opcache.enable=1`, `opcache.enable_cli=1`. Without it, even `/up`
  takes about 500 ms (framework compile); with it a bare page is about 30 ms warm.
- `phpunit.xml` already uses `array` for both. It also blanks every live key, and `TestCase` refuses a call to the internet that no `Http::fake` answers (QA-27).
- `QUEUE_CONNECTION=database` stays. Dispatching a job from a request is 1 query: count it in the plan.

## Where the 3 queries go
| Request | Auth | Data | Total |
| --- | --- | --- | --- |
| Page shell (Blade) | 1 | 0 | 1 |
| JSON endpoint | 1 | up to 2 | 3 |
| Sign-in submit | 0 | staff: find user, `last_login_at`, log. Customer: find user (miss), find customer, log (`last_login_at` after the response). A wrong password: 3 (user, customer, log). Blocked by a limit: 0 | 3 |
| Sign-out | 1 | log | 2 |
| `/home` shell, `GET /api/me` (a customer, slices 30a and 31a; the Customer role's pages come from the cache) | 1 | 0 | 1 |
| `/my-requests` shell (`auth:customer`) | 1 | 0 | 1 |
| `/my-requests/{id}` shell | 1 | 0 | 1 |
| `GET /api/my/requests/{id}` (slice 31b) | 1 | the request joined to the specialist and the voucher, with Previous / Next / position as scalar subselects, 1 (404 for an id that is not theirs: still 2) | 2 |
| `GET /api/my/requests/{id}/history`, `/photos`, `GET /api/my/photos/{id}` (slice 31b) | 1 | the events, the files or the file, joined to the ownership check, 1 (a hidden id: an empty list, or a 404 for the file) | 2 |
| `GET /api/my/home` (a customer's Home, slice 32b; the activity pop-up of slice 32d reads the same response, no request of its own) | 1 | the voucher totals in one aggregate 1, the open requests (10) and the latest 5 used vouchers as one `UNION ALL` 1 (a part the Customer role may not see, or no used voucher, costs no query; issue names from the cache) | 3 (1 to 2 with a part left out) |
| `/my-vouchers` shell (`auth:customer`, `vouchers.view`, slice 32a) | 1 | 0 | 1 |
| `GET /api/my/vouchers` (slice 32a; `?q=`, `?ready=`, `?used=`; the Home reveal, slice 32c, calls it with `ready=50&used=1` when the egg is tapped) | 1 | the totals and the search matches in one aggregate over the customer's vouchers 1, the newest ready and used tickets as one `UNION ALL` of two limited selects 1 (issue names from the cache) | 3 |
| `/my-orders` shell, `GET /api/my/orders` (a customer's own orders, slice 34b; `?q=` search, slice 34s, in the same statement) | 1 | shell 0; the orders with the open request on each (a grouped subquery) and the codes used on it (a scalar subselect) in one statement 1 (a customer with no Shopify ID: 0; issue names and settings from the cache, +1 each when cold) | 1, 2 |
| `POST /api/my/preview` (the tester's customer preview switch, `docs/rules.md` Customer preview) | 1 | on: the previewed customer 1, the log row 1; off: the log row 1 (settings from the cache; cold: a 409 that asks for a reload) | 3 on, 2 off |
| `/file`, `/my-requests/{id}/fix` and `/confirm` shells (a customer filing, slice 33; `requests.add`, `requests.edit`) | 1 | 0 | 1 |
| `GET /api/my/orders/{name}/drs` (the filing form's "Which delivery?", slice 34d; `requests.form`) | 1 | the order's DRs joined to `orders` on the customer's Shopify ID, "already filed" as an `exists` on `dr_no` in requests and vouchers, 1 (no Shopify ID: 0) | 2 (1) |
| `GET /api/my/file/options` (slice 33) | 1 | the active specialists who can endorse, with the one on the customer's newest request as a scalar subselect 1, their unconfirmed RA requests 1 (issue types from the cache) | 3 |
| `POST /api/my/requests` (slice 33) | 1 | one `INSERT ... SELECT` from the specialist's row (no row = not an endorser: nothing written) 1, the event 1, written only if nobody else holds the delivery (else both are taken back). The ticket number taken by another customer: a failed insert, a second one with the suffix, the event after the response. Already filed: the answer names no ticket. The insert must not read `voucher_requests`: on MySQL two filings at the same moment then deadlock | 3 (2) |
| `POST /api/my/requests/{id}/photos` (slice 33, `RequestPhotoController::store` with the customer's scope) | 1 | one guarded `INSERT ... SELECT` 1 | 2 |
| `POST /api/my/requests/{id}/fix` (slice 33) | 1 | one guarded `UPDATE` (theirs, returned, the specialist an endorser, nobody else holding the delivery) 1, the event 1; nothing moved: one read to say why 1 | 3 |
| `POST /api/my/requests/{id}/confirm` (pilot part 7) | 1 | one guarded `UPDATE` (theirs, an unconfirmed RA request still filed) 1, the event 1; nothing moved: one read to say why | 3 |
| `GET /api/my/requests` (a customer's own requests, slice 31a) | 1 | how many match 1, one page of 10 joined to the specialist and the voucher 1 (issue names from the cache) | 3 |
| `GET /api/me` (the shell's nav and account) | 1 | 0 warm, +1 when the role cache is cold; +1 for the Home badge `counts.home` of someone who can act and has no Dashboard (slice 25) | 1 (2 cold; 2 warm and 3 cold with the badge) |
| `/privacy` (public, a static page) | 0 | none | 0 |
| Google redirect | 0 | none | 0 |
| Google callback | 0 | find user, `last_login_at`, log | 3 |
| Reference page shell (`/issues`, `/reasons`) | 1 | 0 | 1 |
| Reference list (`GET /api/{kind}`) | 1 | 0 warm, +1 when the list cache is cold | 1 (2 cold) |
| Reference write (`POST`, `PATCH /api/{kind}`) | 1 | write 1, `activity_logs` 1 | 3 |
| File page and Requests shells | 1 | 0 | 1 |
| `GET /api/requests/options` | 1 | the staff who can verify 1 (issue types and the most pieces from the cache; settings cold: the default, no query, also when filing) | 2 |
| `GET /api/requests/customers?q=` (`requests.form`; the filing form's customer picker, slice 4e) | 1 | up to 8 customers by name, email or store code 1 (an empty list for under 2 characters: no query) | 2 (1) |
| `POST /api/customers` (only "Add a new customer" on the filing form) | 1 | new: insert + log. Existing: failed insert + select | 3 |
| `POST /api/requests` | 1 | the same insert as `POST /api/my/requests` (`RequestController::insertRequest`) + event. A DR already filed: failed insert + select its ticket. One with a voucher or a wrong specialist: 0 rows + one read says which | 3 |
| `GET /api/requests` | 1 | counts per stage (and matches for the search, and "Needs you" via `?stage=me`) 1, one page of 10 (sorted, filtered; its ids first) 1; scoped to the user's own requests without `requests.every` | 3 |
| `GET /api/requests/find?q=` (Find, slice 29) | 1 | up to 8 matches with the "needs you" flag and order in one select, scoped as the list is | 2 (3 on a cold role cache) |
| `GET /api/requests/{id}` | 1 | the request joined with customer and specialist, whose order the DR is on as a scalar subselect 1, its BOS lines 1 (issue type from the cache) | 3 (2 for a hidden id: 404) |
| `GET /api/requests/{id}/history` | 1 | visibility and Previous / Next position in one query 1, the events 1 | 3 (2 for a hidden id: 404) |
| `POST /api/requests/{id}/review` | 1 | one guarded update (stage, who may see it, endorser) 1, event 1. Refused, or asked about an unusual amount: update 0 rows + 1 read; approving above the highest voucher amount: 0 (settings from the cache; cold: a 409 that asks for a reload); endorsing a delivery another request holds: failed update + 1 read. Rejecting an approved one: its failed voucher is deleted after the response | 3 |
| `POST /api/requests/{id}/edit` (pilot part 5) | 1 | one guarded update (a claim still filed, visible to this person) 1, event 1. Refused: 0 rows (409) | 3 (2 refused) |
| `POST /api/requests/{id}/ask-photo` (pilot part 8) | 1 | one guarded `INSERT ... SELECT` into `request_events` (an RA request still filed, theirs, not asked today) 1; 0 rows = 409 | 2 |
| `POST /api/requests/{id}/fix` | 1 | one guarded update (returned, visible to this person, a specialist who can endorse) 1, event 1. DR already filed: failed update + 1 read. Refused: 0 rows + 1 read | 3 |
| Fix page shell (`/requests/{id}/fix`) | 1 | 0 (the form reads `/api/requests/options` and `/api/requests/{id}`) | 1 |
| `GET /api/requests/reasons` | 1 | the ready-made remarks (cache) 0 warm, 1 cold | 1 (2 cold) |
| Home shell (the Dashboard for admins) | 1 | 0 (who sees it is decided in the browser from `/api/me`) | 1 |
| `GET /api/dashboard` (`dashboard.view`) | 1 | requests grouped by period, stage, issue, imported or not (with the approved ones that have no voucher, and the failing mails as a scalar subselect) 1, the 20 open ones that waited longest (which ones first, then their names) 1 | 3 |
| `GET /api/dashboard/eggs` | 1 | pcs per item (BOS lines) 1 | 2 |
| `GET /api/dashboard/vouchers` | 1 | approvals grouped by day 1 | 2 |
| `/users` shell, `GET /api/users` (`users.view`) | 1 | shell 0; list: people joined to roles 1, roles with their code 1 (`me` and `can` come from the cached permissions, 0) | 1, 3 |
| `/roles` shell (`roles.view`) | 1 | 0 | 1 |
| `POST /api/users`, `PATCH /api/users/{id}` | 1 | add: insert (INSERT ... SELECT from `roles`, so only a staff role is taken) 1, log 1. Change: log row first with INSERT ... SELECT (reads "before" and checks a new role in the same query) 1, update 1, in one transaction | 3 |
| `POST /api/roles`, `PATCH /api/roles/{id}` | 1 | add: insert 1, log 1. Change: log row first with INSERT ... SELECT (reads "before"; the turn-off rule is in that select) 1, update 1, in one transaction; a refused change: the select finds nothing, then one read names the reason | 3 |
| `GET /api/roles`, `PUT /api/roles/{role}/permissions/{code}` | 1 | list: roles with their grants and people count (subselect) 1; the permission names come from the seeder constant and `config/roles.php`. Box: one write (INSERT ... SELECT or DELETE; the Customer rule is inside the INSERT) 1, log 1 (none when nothing changed) | 2, 3 |
| `POST /api/forgot` (public, 5 a minute per IP; the mail goes after the response) | 0 | send: guarded update 1, log 1 (an unknown email stops after the update); +1 on a cold settings cache | 3 |
| `POST /api/welcome`, `POST /api/welcome/reset` (customers' Set up your account, slice 30a; same limits and counts as the two forgot rows above, on `customers`) | 0 | send 2, reset 2; +1 on a cold settings cache | 3 |
| `POST /api/forgot/reset` (public, 10 a minute per IP; 600 ms like sign-in, the new password is hashed even for a wrong code) | 0 | guarded update 1, then log 1 (right code) or a try added 1 (wrong code); +1 on a cold settings cache | 3 |
| `/invite/{token}` shell, `GET /api/invite/{token}`, `POST /api/invite/{token}` (public, 10 a minute per IP) | 0 | shell 0; check: find by token hash 1; set: find 1, one guarded update 1, log 1 (a refused or invalid one stops earlier) | 0, 1, 3 (2 once signed in: auth) |
| `POST /api/users` and `PATCH /api/users/{id}` with `invite: true` | 1 | as above, no password to hash. The mail is sent by the job `SendInvites`, never in the request (job: 1 to find the work, then 1 update and 1 log per mail; setting read from the file cache) | 3 |
| `POST /api/ra/requests` (RA key, no session) | 0 | customer insert-or-ignore 1, request `INSERT ... SELECT` 1, event `INSERT ... SELECT` 1. A repeat: customer 1, failed insert, 1 read | 3 (2 counted on a repeat) |
| `POST /api/requests/{id}/resend` (`vouchers.resend`) | 1 | one guarded `INSERT ... SELECT` into `request_events` 1. Refused: 0 rows, then one read says why (404 or 409) | 2 (3 refused) |
| `POST /api/requests/{id}/cover` | 1 | one guarded update 1, event 1. Refused: 0 rows (409) | 3 (2 refused) |
| `GET /api/customers` (`customers.view`; slice 15c adds the BOS code counts and the `?codes=` filter) | 1 | the counts and chip totals (subqueries) 1, one page of 25 with its code counts as subselects 1 | 3 |
| `GET /api/customers/{id}/codes` | 1 | the codes 1 | 2 |
| `POST /api/customers/{id}/codes` | 1 | insert 1, log 1. A code already used: failed insert, 1 read for its owner | 3 (2 counted on a clash) |
| `PATCH`, `DELETE /api/customers/{id}/codes/{code}` | 1 | log row first with `INSERT ... SELECT` (reads "before"; 0 rows = 404 and no write) 1, update or delete 1, one transaction | 3 |
| `/settings` shell, `GET /api/settings` (`settings.view`) | 1 | shell 0; settings from the file cache 0 warm, 1 cold; the latest `sync_runs` row of each job type, one grouped query (slice 20a) | 1, 2 (3 cold) |
| `POST /api/settings/connections/{name}/test` (`settings.run`) | 1 | log 1, queue row 1 (the `TestConnection` job runs later, from `queue:work`, outside the request); a click inside the 60 s lock 0 | 3 (1 when locked) |
| `POST /api/settings/jobs/{key}/run` (`settings.run`) | 1 | log 1, queue row 1 (`RunJobNow` runs later, from `queue:work`); a click inside the 60 s lock 0; `sheet` also reads the settings cache (0 warm, a cold one answers 409 `reload`) | 3 (1 when locked) |
| `PUT /api/settings/{key}` | 1 | upsert 1, log 1 ("before" comes from the cache; a cold cache answers 409 `reload`, no 4th query) | 3 (1 for a refused value) |
| `POST /api/requests/{id}/photos` (`requests.add`, one file, 2 MB) | 1 | one guarded `INSERT ... SELECT` (right stage, allowed person, under 6 files; 0 rows = 409, nothing is written). A refusal by the file checks (type, size) is 1 | 2 (1 for a refused file) |
| `GET /api/requests/{id}/photos` (`requests.view`) | 1 | the uploaded files and old Drive photos (slice 12c) joined to the request's visibility 1 (a hidden request gives an empty list) | 2 |
| `GET /api/photos/{id}` (`requests.view`; the file is read from disk, no cache header: `no-store` stays) | 1 | the file joined to visibility 1; 404 for a hidden, deleted or missing file. An old Drive photo not kept yet: 202, and Drive is asked after the response (outside the budget; lock and failure mark in the file cache, 0 queries) | 2 |
| `/items` shell | 1 | 0 | 1 |
| `GET /api/items` (`items.view`) | 1 | the totals, chip counts and last sync: `items` joined to the claim counts grouped by `item_code` (indexed) 1, one page of 25 with the same join 1 | 3 |
| `GET /api/staff/home` (`requests.view`; the Up next card, slice 25b) | 1 | the oldest request that needs this person, joined to its customer, with the first image proof as a subselect 1 (none for someone who cannot act) | 2 (1) |
| `GET /api/items/{code}/claims` (`items.view`) | 1 | the newest 5 counted requests joined to lines and customers 1 | 2 |
| `/vouchers` shell | 1 | 0 | 1 |
| `GET /api/vouchers` (`vouchers.view`; slices 26a and 26b: also `?customers=`, `?days=`, `?per=`, and `?view=customers` for one row per customer, then 10 a page) | 1 | the status totals and the match count in one aggregate over `vouchers` alone (customers joined only for a search) 1, one page of 10, its ids first, then joined to request, customer and approver 1; scoped to the person's own requests without `requests.every` | 3 |
| `GET /api/vouchers/customers?q=` (`vouchers.view`; the Customer picker, slice 26b) | 1 | the customers that have a visible voucher with what is still usable, at most 30, 1 | 2 |
| `/ras` shell | 1 | 0 | 1 |
| `GET /api/ras` (`ras.view`; slice 28) | 1 | how many RA requests match the search 1, one page of 10 joined to the customer 1; scoped to the person's own without `requests.every`; issue names from the cache | 3 |
| `POST /api/items/sync` (`items.sync`) | 1 | log row 1, the queue row 1 (the 60 s lock is in the file cache). A second click inside the lock: 0 | 3 (1 when locked) |
| `GET /api/pulse` (`requests.view`) | 1 | count and latest change of the requests this person sees, 1 (indexed on `updated_at`) | 2 |
| `GET /api/notifications` (staff and customers, slices 27a and 35; `requests.view` checked inside, none = an empty list and no events query; polled on `notifications_poll_seconds`, default 30 s) | 1 | the newest 20 events of the person's list joined to request, customer and issue type, scoped like the list 1 (a customer: their own requests, the voucher left-joined; the read marker is on the user or customer row; the interval from the settings cache: 0 warm, 1 cold) | 2 (3 cold) |
| `POST /api/notifications/read` | 1 | one update of the read marker on the user or customer row | 2 |
| `POST /api/walkthrough` (staff and customers, the Guide; 30 a minute) | 1 | one update of the seen mark or language on the user or customer row. `GET /api/me` adds `tour` from the row and permissions it already has: +0 | 2 |
| `/logs` shell; `GET /api/logs/people` (`logs.view`; slice 23a) | 1 | shell 0; the people for the Who list 1 | 1; 2 |
| `GET /api/logs` (`logs.view`; slice 23a) | 1 | the chips (the period) and the totals (7 days) as one `UNION ALL` of aggregates, each log from its index 1, the newest 50 of each log put together, then joined to person, role and ticket, and last to its own note and details 1. A search joins both logs first, for the counts and for the page | 3 |
| `/api-logs` shell | 1 | 0 | 1 |
| `GET /api/api-logs` (`api.view`; slice 24b) | 1 | one aggregate over the period (per system: matches, failures, the last 24 hours' calls and time; answered from an index, the ticket joined only for a search) 1, one page of 100 or more joined to the ticket 1 | 3 |
| `GET /api/api-logs/{id}` (`api.view`) | 1 | the call with its ticket 1 (404 for an unknown id: still 2) | 2 |

- Auth is 1 query: the user row, by session id.
- Permission checks cost 0: `Role::cached($roleId)` holds a role's name and permission codes in the file cache
  (key `role:{id}`, `role_id` is already on the user row). `$user->hasPermission()`, `@can` and the `can:`
  middleware all use it. A route that changes a role's permissions or name calls `Role::refreshCache($id)`: it
  forgets the copy and reads it again with `defer`, after the response (outside the budget), so the next request finds
  it warm. A migration or the seeder calls `Role::forgetCache()` (every role; the warm-up below refills them).
- **A page never fills a cache** (the cold-cache fix, 2026-12-22). A cold cache costs a request 1 more query per cache, which
  takes the 3-query routes to 4 or 5 (and throws locally). `App\Support\CacheWarmer` fills whatever is missing: role
  permissions (ids from `role:ids`, then one query for every missing role), the Admin role's id, the Customer role's id (slice 31a), issue types, return
  reasons, settings. 0 queries when all is warm, 7 when all is cold. It runs from the scheduler every minute (the cron's
  `schedule:run`) and as `php artisan vouchify:warm-cache`: **run it after every deploy and after `cache:clear`**.
  `CacheWarmTest` clears the cache, warms it, and checks the routes stay within 3. A new forever cache that a request
  reads goes into `CacheWarmer` too.
- Reference data (issue types, return reasons, settings) is read from the file cache, never per request.
  Issue types and return reasons use the `CachedList` trait (`cached()`, key `list:{table}`, no expiry). A write
  reads the cached list for its checks and the log's "before", then writes the new list back into the cache with no
  query. On a cold cache a write answers `409` with `reload: true` (the page reloads its list) instead of spending a
  4th query.
- If a route needs more than the table allows, redesign the route. Do not raise the limit.

## Page pattern
- Blade shells carry no data. Alpine.js calls `fetch` on load.
- One JSON endpoint returns everything the module needs for first paint. No chain of dependent calls.
- A tap answers within 100 ms: the shell is fetched ahead (`resources/js/pages.js`) when a finger lands on a link, when a mouse rests on it for 60 ms, and for the phone bar's tabs
  while the page is idle (not with the browser's data saver). It is the shell's usual 1 query, and is kept in memory for 10 minutes.
- Leaving a screen cancels its reads (`dropRequests` in `http.js`): `call()` then returns undefined, as when signed out. A write is never cancelled. A read whose answer is kept for
  other screens passes `{ keep: true }`.
- A screen's data is asked for with `for await (const r of read(url))` (`http.js`): the last answer at once, then the fresh one if it is different. Last answers stay in memory for 10 minutes, 40 at most,
  never on disk and never in the service worker. Any change we send empties them, and so does a full page load (logging out is one). A write that changes no screen (a notice was read) passes `{ keep: true }`.
  **Never use `read` where someone acts on a voucher or an amount:** the request screen (approve), the filing form and the reveal use `call`, always fresh; My vouchers copies a code only after the fresh answer.
- Show a skeleton at once, then fill it. Paginate every list. Return only the fields the screen shows.
- **A long list is drawn in steps** (`inSteps` in `rows.js`: Audit logs, API logs, My orders, the groups of Roles): the first 12 rows, then 6 at a time, so no tap waits for the rest. Any list that takes over 50 ms to draw on a slowed phone (4 times) uses it.
- Dates and pesos come from `rows.js` (`day`, `when`, `clock`, `peso`, `manila({...})`). Never make an `Intl` formatter inside a row's function: it was a third of the time API logs took.
- What is not on screen is not built: a section, tab or closed `<details>` with many fields goes in `<template x-if>`, not `x-show` (Settings, the compare table of Roles).
- No `:has()` that styles what is beside or above a list (`.mod:has(.mt) .cap button`): every added row then restyles the whole screen. Give the screen a class.
- Assets are built locally with Vite. Fonts and scripts are self-hosted: no CDN, no third-party request.
- No heavy JS library on the critical path. A heavy visual (the 3D egg) never blocks the page or its data.
  Pattern: "Heavy visuals" in `docs/design.md`.

## Installed app (service worker)
- `public/sw.js` keeps only the built files (`/build/assets/`, named by their content) and the icons, and shows `offline.html` when a
  page load fails. It never stores a page, an API answer, a voucher code or customer data: pages and `/api` pass by untouched.
- What it keeps at once (the shell's and sign-in's styles and scripts, what they import, the fonts) is `public/build/sw-assets.js`,
  written by `npm run build` (`swAssets` in `vite.config.js`), with `BUILD`, the build's id. Any other built file is kept the first
  time it loads. A screen's new entry point needs nothing here.
- A new build changes `sw-assets.js`, so the browser installs the worker again (`updateViaCache: 'none'`). It takes over at once; a page
  that was open on the old build shows **Update available** with Reload (`install.js`, `.upd` in `layouts/app.blade.php`). The last
  build's files stay one build longer, so an old page can still load what it lazily needs.
- `public/.htaccess`: compression for text answers, a year of caching (`immutable`) for content-named `.js`, `.css` and `.woff2`
  and for `three.min.js` (its folder is named by its version), `no-cache` for `sw.js`, `sw-assets.js` and `manifest.webmanifest`. Each block is skipped where the host lacks its module.
  Upload `public/.htaccess` and the whole `public/build` on deploy. `php artisan serve` ignores `.htaccess`.
- The manifest's `start_url` is `/home` (no redirect from `/`); its `id` stays `/`, so installed apps keep working.

## Polling (live updates)
- No push: the hosting has no daemon. Screens that show requests (the list, the Dashboard, an open request) call
  `startPulse()` from `resources/js/pulse.js`. It polls `GET /api/pulse` every 30 s and, when the stamp moves, sends
  `rq-changed` with `{ pulse: true }`; the list and the Dashboard already reload on that event, and the request screen
  refreshes quietly (no skeleton, typed remarks kept, a note when its stage changed).
- Only while the tab is visible and the person is active (10 minutes without mouse, key or touch pauses it, because a
  polling tab would keep the session alive for ever). A failed poll doubles the wait, up to 5 minutes.
- A new screen that shows requests calls `startPulse()` in its `init()`. Anything the stamp must notice has to change
  `voucher_requests.updated_at` (use the Eloquent `update`, or set it by hand in `DB::table`). The usage sync moves a request to `used`
  with `updated_at`, so it joins the stamp by itself.
- A page swap (in-place navigation, `docs/design.md`) calls `stopPulse()`; the next screen's `startPulse()` starts it again, so a screen with no requests (Customers) does not poll.
- For testing, `localStorage.pulseMs` overrides the 30 s.

## Query rules
- Select only the columns needed. Aggregate in SQL, not in PHP.
- Eager load or join. Turn on `Model::preventLazyLoading()` outside production.
- Models use `$fillable` (or `forceFill`), never `$guarded`: `$guarded` makes Eloquent read the table's
  columns once per process, and every real request is a new process. `TestCase` resets that cache so tests see it.
- Sign out with `logoutCurrentDevice()`, not `logout()`: `logout()` spends a query cycling the remember token.
- Insert and catch the unique-key violation. Do not check first and then insert. (A failed insert is not counted by
  the budget middleware, because it throws before the query event fires, but it is a real round trip: count it in the plan.)
- `LIKE` search: escape `%` and `_` and say `escape '!'`, because SQLite (tests) has no default escape character.
- Do not run `exists()` and then `get()` on the same data. One query.
- Index every column used in a `WHERE`, `JOIN` or `ORDER BY` of a hot route.
- Lists that stay fast as the data grows (QA-14, measured on MariaDB with 9 times today's requests):
  - Find the page's ids first (`fromSub`, with the filters, the order and the limit), then join names for those rows only, in the same order.
  - `leftJoin` customers even though every request has one. With an inner join MariaDB may start from every customer.
  - A count joins a table only when a search needs its column. Its index then holds every column it reads, so the rows are never opened.
  - Two tables shown as one list: take the page from each (order and limit inside the `UNION ALL`), then put them together. Long columns (JSON, notes)
    are joined last: inside the `UNION ALL` every row is copied whole.
  - A filter that most rows match is written so no index fits (`request_id + 0`, a `case` on the status): one pass over the table beats
    fetching thousands of rows one by one.
  - A new index and the query written for it ship together: an index alone can make MariaDB pick a slower plan. Look at `EXPLAIN` on MySQL,
    not on SQLite, and time the lists in a mix, because one list alone keeps the whole cache to itself.
  - An index that replaces the one of a foreign key: MySQL may or may not have dropped the old one by itself, so the migration asks
    (`Schema::hasIndex`), and puts it back before it drops the new one. Run the migration back and forward on MySQL.
- Never run external HTTP (Shopify, BOS) in a request path. Use a job.
- ERP queries use the `erp` connection and count toward the same budget.
- Jobs are outside the 3-query budget but still batch: one BOS read per 200 claims (`whereIn` on the indexed `dr_no`), never
  one per claim; connections are lazy, so a run with nothing to do never touches BOS; a claim whose result did not
  change costs one update and no event. `CreateShopifyVoucher`: 1 query when nothing is approved or due, at most 10 codes a run, about 4 queries each (6 for a retry). Every logged call adds 1 `api_logs` insert (slice 24a): each Shopify HTTP call, the BOS read of `CheckDrInErp` (per chunk), `SyncItems` and the test, each mail. `SyncItems` (a queued job: the scheduler and the Items button put it on the `jobs` table): 7 queries plus one upsert per 200 items (1 read of BOS, 1 `api_logs` row, 1 `items` count either side). `CoverRaRequests`: 1 query when there is no pair, 2 per cover. `SendRequestEmails`: 1 query when nothing is to send, at most 10 mails a run (about 3 queries each). `CheckDrInErp` over the network: about 0.9 s to connect and 0.4 s a query to BOS.

## Enforcement
Built in slice 0.
- Budget middleware counts queries across all connections. In `local` and `testing` it throws on the
  4th query, so the stack trace names the culprit.
- A request over 200 ms is logged to `storage/logs/budget.log`, in every environment.
- Every response carries a `Server-Timing` header with total time, database time and query count.
- `assertMaxQueries($max, $callback)` in `tests/TestCase.php` checks queries for a closure,
  such as a job or a service. Every new route test uses it with the number promised in the plan.

## Measuring
- Read the `Server-Timing` header in the browser Network tab, or with `curl -i`.
- Time the module-on-screen goal in the browser, on a cold load and a warm load.
- Check `storage/logs/budget.log` after a manual run. A new line means a slice is not done.
