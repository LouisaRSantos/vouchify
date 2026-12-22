# Progress

**Next:** the order the user chose (2026-12-21): 13 (System configuration); no plan for it is approved yet. The user decides when to start it. Slices 10, 12, 14, 15 and 16 are done.

Update after every slice: tick it, add the date, set **Next**. Slices after 0 are a draft order;
reorder or split them when planning.

## Slices
- [x] 0. Query budget (done 2026-12-21) (rules in `docs/optimization.md`, Enforcement)
  - Middleware: throws in local/testing over 3 queries, logs over 200 ms to `storage/logs/budget.log`,
    adds a `Server-Timing` header.
  - `assertMaxQueries` test helper.
- [x] 1a. Access schema (done 2026-12-21): `roles`, `permissions`, `role_permissions`, staff columns on
  `users`, role seeder, `Asia/Manila` time zone
- [x] 1b. Reference schema and seeders (done 2026-12-21): `issue_types`, `return_reasons` (seeded empty, list
  unknown), `settings` (`auto_approve_limit` "0.00" as text, `returned_reminder_days` 14)
- [x] 2a. Look and login page (done 2026-12-21) (`docs/design.md` is written): plain-CSS tokens and base, self-hosted fonts,
  Alpine, guest layout, `GET /login` with the 3D egg loaded lazily (self-hosted three.min.js r128, SVG egg
  first). The form shows but does not submit yet.
- [x] 2b. Sign-in works (done 2026-12-21): login and logout, `activity_logs`, first-admin command, placeholder signed-in home
- [x] 2b+. Continue with Google (done 2026-12-21; needs `GOOGLE_*` in `.env` to show) (staff only): Socialite, signs in only an existing active user by email, never
  creates one. Google's "G" button above the form with an "or" divider, logo self-hosted as inline SVG. Needs a
  Google OAuth client in `.env` (the user adds it). Customers wait on the customer sign-in Open item.
- [x] 2c. Permission checks and the staff shell (done 2026-12-21): cached permissions (0 queries), `config/pages.php`,
  `GET /api/me`, top bar or sidebar (6+ pages), account menu, skeleton nav, placeholder home
- [x] 2d. Phone bar (done 2026-12-21): tabs from `/api/me` (Me tab, or 3 + More at 6+ pages), count badges (`counts`, empty until
  screens exist), hides with the keyboard. The Find egg shows only once `requests.index` exists (`find` in `/api/me`).
  Left for later: Alerts tab and bell (no notifications yet), top-bar back button, Find box, File egg (customers).
- [x] 3. Reference data screens (done 2026-12-21): Issue types (`/issues`) and Return reasons (`/reasons`), one shared
  controller (`ReferenceController`), page and Alpine component. List, add, rename, on/off; every write logged to
  `activity_logs`. Lists cached (`CachedList`). Left for slice 4: "Customer sees", request counts, Delete.
  Return reasons built as a plain list; "Sent to" waits for the Open item in `docs/rules.md`.
- [x] 4. Filing a request (done 2026-12-21, parts 4a to 4c): `customers`, `voucher_requests`, `request_events`;
  permission `requests.file` (the seeder grants a new permission once to the roles that default to it); staff file for a
  customer at `/requests/new` and see `/requests`. Ticket `RTV-<order digits>-<DR digits>`, a DR can be filed once, ever.
  Phone bar is now at most 4 tabs. Left for 4d: proof photos (`request_photos`), the phone's 3-step wizard.
  Left for the review slice: a request screen, an admin "reopen" button.
- [x] 5. BOS check (done 2026-12-21, parts 5a and 5b): job `CheckDrInErp` runs from the scheduler every minute, reads BOS
  (`erp`) and item names (`bvap`), sets `erp_status`, `pcs_erp`, `amount_computed`, `auto_validated`, copies the returned
  lines to `request_lines`, logs a `request_events` row and a `sync_runs` row. Never moves a stage. Rules in `docs/rules.md`, BOS.
  5b: rechecks at admin times (`bos_recheck_times`, `bos_recheck_days`) and a price limit (`bos_price_check_on`,
  `bos_max_price_per_pc`); change them with `php artisan vouchify:set-setting`. Left for later: a Settings screen, the
  "BOS: no data yet" chip on Requests (needs the user's OK), the customer-code check (customer slices), and slice 6
  turning `ok` into approved. Open: does auto-approve still need the `auto_approve_limit` and a confirmed code? (`docs/rules.md`, Requests)
- [x] 6. Review flow, in four parts (user's decisions, 2026-12-21):
  - [x] 6a. Who sees which requests (done 2026-12-21): `requests.view_own` added, Logistics gets `view_all`, the AS gets
    `view_own` (one-time migration `..._000007`, same result from the seeder); the list is scoped (AS: own only), the
    Requests page and nav open to either permission (gate `requests.view`, `pages.php` accepts a list). Customers wait for sign-in.
  - [x] 6b. The request screen, read-only, in two parts (done 2026-12-21, 6b-1 and 6b-2 committed together).
    - [x] 6b-1. Data and JSON (done 2026-12-21): `bos_received_date` and `bos_cust_no` on requests (filled by `CheckDrInErp`, backfilled
      from earlier events), `GET /api/requests/{id}` (3 queries) and `/history` with the events and the Previous / Next position
      (3 queries); a hidden id is a 404 after 2. `RequestDetailController`. No screen yet.
    - [x] 6b-2. The screen itself (done 2026-12-21: `/requests/{id}` shell 1 query, list rows open it; `docs/design.md`, The request screen). Spec: following the prototype's `request()` screen: header, 4 progress eggs with the
    same labels for everyone, details, the BOS card with the comparison table (Affected, Customer, Delivered), history,
    Previous / Next with "i of n". Needs `bos_received_date` and `bos_cust_no` on the request, filled by `CheckDrInErp`.
    Customer row: request email against the BOS code, "Code not mapped yet", no tick (BOS has no email). No proof photos (4d).
    Detail 3 queries, history plus position 3 queries. Staff only see "BOS"; see `docs/rules.md`, Roles.
  - [x] 6b-3. Match the prototype's admin desktop look (user's request, 2026-12-21: "build it as is from the proto including the animations"; a UI part that looks wrong gets pointed out, not changed).
    - [x] Part 1 (done 2026-12-21): the sidebar from 5 pages, the top pill (path, turns into page search on hover; page search opens with / or Ctrl+K), the Requests list as in the prototype (avatars, Issue, Filed, Amount, Status, chips with counts, sortable headers, 10 a page with a pager). `GET /api/requests` is now 3 queries. Left out: the bell (no notifications yet), the "From RA" filter (no RA yet).
    - [x] Part 2 (done 2026-12-21): the request opens as a popup over the list with the sidebar layout (desktop and phone), Previous / Next / X, one shared body partial; no new routes or queries.
    - [x] Part 3 (done 2026-12-21): the admin Dashboard on Home for `users.manage` (`docs/design.md`, The Dashboard). Home shell 1 query; `GET /api/dashboard` 3, `/eggs` 2, `/vouchers` 2. Left out: the bell. Used stays 0 until the Shopify usage sync.
  - [x] 6c. Review actions (done 2026-12-21, one slice): Return (remarks required), Endorse, Approve (Logistics sets the amount, any amount above 0, BOS amount prefilled), Send back to the AS (remarks required); the endorser cannot approve; an AS acts only on their own requests. Auto-approve when `erp_status = ok` in `CheckDrInErp` (not when endorsed, or over the `auto_approve_limit` cap; 0 = no cap; the confirmed-code condition waits for the customer slices). `POST /api/requests/{id}/review` 3 queries; `GET /api/requests/reasons`; `actions` in the detail JSON. The side panel (no ticks), 7 common return reasons seeded (`ReturnReasonSeeder`). No emails yet (slice 8) and no voucher code yet (slice 7): approved requests wait at approved. Requests that were already `ok` and filed are not backfilled.
  - [x] 6d. Fix and resend, Reject, Reopen (done 2026-12-21, one slice): Fix and resend opens the filing form filled in at `/requests/{id}/fix` (`POST /api/requests/{id}/fix`, 3 queries; back to filed, BOS check again, ticket kept). Reject (admin, before approval, reason required) and Reopen (to filed) through the review route; new permission `requests.close` (migration `000009`, Admin only). "Covered" moves to slice 10.
- [x] 7. Shopify voucher (done 2026-12-21, one slice by the user's choice): `vouchers` table (migration `000010`), `Voucher` model, `App\Support\Shopify` (token cached 23 h, retry on 401, find, create, customer by email, delete), `App\Support\VoucherCode` (`MAD004902`), job `CreateShopifyVoucher` on the scheduler every minute (max 10 codes a run, retry after 15 min, 5 attempts). `approved` becomes `issued`, event `code_created`; a failure keeps the request `approved` with `code_failed`. Rules in `docs/rules.md`, Vouchers. Live test passed (a 1-peso `TEST-VOUCHIFY` code for the tester, deleted). No new routes. **Known gaps (user's decision):** no dashboard alert for failed vouchers, no manual retry after 5 attempts, the code is not shown on any screen. Needs `SHOPIFY_*` in `.env` (set).
- [x] 7b. Live updates (done 2026-12-21, user's request between slices): `GET /api/pulse` (2 queries), `pulse.js` polls every 30 s while the tab is visible and active, the list and Dashboard reload on a change, the open request refreshes quietly. Index on `voucher_requests.updated_at`. Rules in `docs/optimization.md`, Polling. Left out: the bell and nav badges (notifications), toasts, the Used status (slice 9 adds vouchers to the stamp).
- [x] 8. Customer emails (done 2026-12-21, one slice): job `SendRequestEmails` (scheduler every minute, 10 a run) mails received, returned, rejected and voucher (code and amount) from `request_events`; table `request_emails` (migration `000012`, once per event, retry after 15 min, 5 attempts); `RequestMail` + one view with a hero egg image per kind embedded in the message (`resources/mail/`). Mailbox on the cPanel server (`MAIL_*` set). No routes, no controller changes. Rules in `docs/rules.md`, Customer emails. Left out: "Shop now" button (needs the public store address), animated egg, a dashboard alert for emails that keep failing.
- [x] 9. Usage sync (done 2026-12-21, one slice): job `SyncVoucherUsage` (scheduler hourly, reads only, 100 codes a call, at most 5 calls a run) turns an `active` voucher into `used` when `asyncUsageCount` is 1 or more, moves the request `issued` -> `used` (new `used` stage: migration `000013`, label "Used", the list's Used chip, the request screen) and writes `code_used`; `used_order_name` is best effort. `Shopify::usageByIds` and `orderNameByCode` (checked live). The Dashboard "Vouchers used" card and chart line now fill from `vouchers.used_at` (`/api/dashboard/vouchers` 2 -> 3 queries). Rules in `docs/rules.md`, Vouchers. No new routes. Left out: an email or alert when a code is used, a failed-run alert on the Dashboard.
- [x] 10. RA endpoint and Covered (done 2026-12-21, user's OK for both parts; RA is a separate app, replaces `ScanErpReturns`)
  - [x] 10a. RA endpoint: `POST /api/ra/requests` (Bearer `RA_API_KEY`, 3 queries, 167 ms live; a repeat 2 queries), migration `000016` (`ra_no`), issue type always Returned breakages (so no `for_ra` on return reasons), unassigned RA requests visible to every AS (`VoucherRequest::mine`), never auto-approved, the AS approves alone from `filed` and cannot endorse it. Rules in `docs/rules.md`, Requests. **The user must add `RA_API_KEY=` to `.env`** (the endpoint answers 503 until then; `.env.example` has the line).
  - [x] 10b. Covered: job `CoverRaRequests` (every minute) and `POST /api/requests/{id}/cover` (3 queries); the request screen shows the paired request, "Covered by", and a "Keep this, cover the other" button. Left out: an email on cover, a list filter for RA, marking the claim auto-validated.
- [x] 11. Customer refresh (`RefreshShopifyCustomers`), in two parts
  - [x] 11a. The job (done 2026-12-21): `RefreshShopifyCustomers` (nightly 02:00, reads only) and `vouchify:refresh-customers`; `Shopify::customersPage`. First live load: 1,967 read, 1,961 added, 5 without email skipped, 0 clashes. Migration `000014` then added `first_name`, `last_name`, `store_code` (the default address company, null if none); all 1,962 linked rows reloaded (1,961 first names, 1,843 store codes). No new routes. Phone is not available (app not approved). Rules in `docs/rules.md`, Customers.
  - [x] 11b. The Customers screen (done 2026-12-21): `/customers` shell (1 query) and `GET /api/customers` (3 queries: auth, counts, page; 30 to 115 ms in a sandbox), `customers.manage`. Name, email, store code and Shopify ID, search, sort, 25 a page, last sync time. Checked in headless Chromium on desktop and phone. Left out: City, Orders, Spent, Claims, vouchers, filters, Sync now (`docs/design.md`, Customers).
- [ ] 12. Sheet import, in two parts (live sheet, kept in sync because the old form keeps running beside Vouchify)
  - [x] 12a. Dry run (done 2026-12-21): `GoogleSheet` (service account, read only), `vouchify:import-sheet --dry-run [--file=]`, `config/sheets.php`. Writes nothing; no routes. First live read: 5,563 rows, 14 s. Findings in `docs/rules.md`, Old data import.
  - [x] 12b-1. The import (done 2026-12-21): `SheetImporter`, `vouchify:import-sheet` (without `--dry-run`), migration `000015` (`row_hash`, issue types renamed to the sheet's), imports skipped by `CheckDrInErp` and `CreateShopifyVoucher`. Local run: 5,562 requests (167 returned, 100 filed, 2 endorsed, 9 approved, 5,284 issued), 5,284 vouchers (active, the usage sync checks them), 3 customers and 4 inactive users created; 1 row skipped (email `cust`); a second run changes nothing (2 s). No routes. Rules in `docs/rules.md`, Old data import.
  - [x] 12b-2. The scheduled sync (done 2026-12-21): job `SyncSheetRequests` every 15 minutes, setting `sheet_sync_on` (default off, set with `vouchify:set-setting`, left off by the user's choice). No `sync_runs` row for a run that changed nothing; a `used` request is never taken back. No routes.
- [x] 17. Logistics decision column (done 2026-12-21, user's request between slices): the Logistics tab on Requests lists every endorsed request, Pending first, with a Logistics column (Pending, Approved, Sent back) worked out from the stage and `endorsed_at`. `GET /api/requests` stays 3 queries; the chip number counts only Pending; "All" is a sum over every request. Checked in headless Edge on desktop and phone. Left out: the Dashboard's Logistics tile still counts endorsed plus approved. Rules in `docs/design.md`, Requests.
- [ ] 13. System configuration (added by the user, 2026-12-21, runs beside slice 9): a Settings screen under System for the
  values that today need `php artisan vouchify:set-setting`. Investigate what belongs there, plan, then design and build.
  Plan not yet approved.
- [x] 14. People and roles, in two parts (user's decisions 2026-12-21: initial password typed by the admin, reissue allowed, no delete)
  - [x] 14a. People (done 2026-12-21): `/team` shell (1 query), `GET/POST /api/team`, `PATCH /api/team/{id}` (3 queries each; add and password changes may take 600 ms). Name, role, active switch, new password; log with before and after. No migration. Rules in `docs/rules.md`, Roles. Checked in headless Chromium, desktop and phone.
  - [x] 14b. What each role can do (done 2026-12-21): the switches card on `/team`; `GET /api/team/roles` and `PUT /api/team/roles/{role}/permissions/{code}` (3 queries each). Rules in `docs/rules.md`, Roles. Checked in headless Chromium, desktop and phone.
  - original proposal: the admin screen (the prototype's `team`) to create staff users and give a role (Admin, Account Specialist, Logistics), turn people on or off, and set what each role may do; every change logged. Needs the sign-in rule for new people (an initial password is the proposal). Customers are not users. Slices 10 and 12 match AS emails to users.
- [x] 15. Customer BOS codes, in parts (15a done 2026-12-21: table `customer_bos_codes` (migration `000017`), `CustomerBosCode`, command `vouchify:backfill-bos-codes`, no routes, rules in `docs/rules.md`, Customers; 15b done 2026-12-22: `bos_code_status` on requests (migration `000018`), `CheckDrInErp` flags and only a confirmed code auto-approves, a note on the request screen's Customer row, so nothing auto-approves until 15c; 15c done 2026-12-22 in two parts: 15c-1 routes `GET/POST /api/customers/{id}/codes`, `PATCH/DELETE .../codes/{code}` (`CustomerCodeController`), counts and `?codes=` on `GET /api/customers`, `CheckDrInErp` re-checks held claims once their code is confirmed; 15c-2 the Customers screen (chips, BOS codes column, drawer). Rules in `docs/rules.md`, Customers). Original proposal: table `customer_bos_codes` filled from the imported DRs (`dr_cust_no` in BOS, unconfirmed), a screen to confirm or map the rest, then the customer-code check and the "code is confirmed" condition for auto-approve. Needs the open item "AS per customer".
- [x] 16. In-place navigation (done 2026-12-21, one slice, 120 ms fade by the user's choice; no new routes, a swap costs the page shell's 1 query; rules in `docs/design.md`, Layout and navigation; was asked as "14", but 14 and 15 are already taken in **Next**):
  moving between admin modules swaps the content area with `fetch` instead of reloading the page. Sidebar, bottom bar and
  top bar stay; the URL and Back button keep working; each screen's script must start and clean up (polling, popups,
  listeners). Checked in headless Chromium, desktop and phone. Left out: nav count badges do not refresh on a swap. Known, not from this slice: the empty-state request popup throws `you_endorsed` of null in the console.
