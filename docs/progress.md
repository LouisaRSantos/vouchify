# Progress

**Next:** slice 21, Users (see "System modules" below; ask the Users question in `docs/rules.md`, Open, first). Slices 10 to 20b-2 are done.
Slices 18 to 24 are the system modules of `docs/design/prototype-v2.html`, to be done in that order (19 to 24 need 18's permission
codes). Post the plan and wait for the user's OK, as always. Before planning a slice, ask the user the matching questions in
`docs/rules.md`, Open (System modules). When a slice is done, set **Next** to the following number (19 -> 20 ... 24 -> nothing queued).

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
  - [x] 4d-1. Proof photos when filing (done 2026-12-22, user's request between slices; **Next** stays 18): table `request_photos` (migration `2026_12_22_000003`),
    `POST /api/requests/{id}/photos` (2 queries; 52 to 127 ms live), `RequestPhotoController`, the filing form's drop area (photos scaled in the
    browser, one upload a call, retry for failed ones). At least one file required in the form. Rules in `docs/rules.md`, Proof photos. No
    history line per photo.
  - [x] 4e. Customer picker on the filing form (done 2026-12-22, user's request between slices; **Next** stays 19b): the customer is a search box over the customer list and the email fills from the pick (read-only); "Not in the list? Add a new customer" keeps the typed name and email. `GET /api/requests/customers?q=` (`CustomerController::lookup`, 2 queries, 1 under 2 characters), `CustomerLookupTest` (7). Fix and resend opens with the customer picked. Checked in headless Edge, desktop and phone (type, arrow, Enter, send, new customer, nothing picked, fix). `docs/design.md`, File a request and Requests. Left out: a store-code or branch picker, a "recent customers" list.
  - [x] 4d-2. See the proof photos (done 2026-12-22, user's request between slices; **Next** stays 18, no browser cache by the user's choice): `GET /api/requests/{id}/photos` and `GET /api/photos/{id}` (2 queries each; 41 to 157 ms and 37 to 58 ms live), the Proof grid and the viewer on the request screen (full page and popup, desktop and phone, checked in headless Edge), the grid CSS moved to `base.css`. Rules in `docs/rules.md`, Proof photos. **Not done, not queued:** 4d-3 add or remove photos when fixing a returned request, imported Drive links, the phone wizard.
  - [x] 4f. Egg tray beside the filing form (done 2026-12-22, user's request between slices; **Next** unchanged): the prototype's `#ptray` on desktop (content 861 px and wider), also on Fix and resend. No new route; `/api/requests/options` gains `tray` per issue type (user's mapping: `returned_breakages` broken, `un_served` missing, the rest affected), still 2 queries (23 to 50 ms live). `FilingTest` checks the mapping. Checked in headless Edge, light and dark, desktop and phone (tap, untap, type 64, 30 and Next tray, missing, affected). Rules in `docs/design.md`, File a request. Phone tray waits for the wizard (slice 33).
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
- [x] 13. System configuration (done 2026-12-22, one slice; user's decisions: new permission `settings.manage`, sheet sync switch asks first): `/settings` shell (1 query), `GET /api/settings` (1 warm, 2 cold) and `PUT /api/settings/{key}` (3 queries; measured 28, 93 and 35 ms in a sandbox). Six values: `auto_approve_limit`, `bos_price_check_on`, `bos_max_price_per_pc`, `bos_recheck_times`, `bos_recheck_days`, `sheet_sync_on`. `SettingRules` is the one rule list, shared with `vouchify:set-setting` (which now also takes `auto_approve_limit`); values are cached in the file cache and every change is logged. Migration `2026_12_22_000002` (permission, Admin only). Rules in `docs/rules.md`, Roles; screen in `docs/design.md`, Settings. Checked in headless Chromium, desktop and phone. Left out: `returned_reminder_days` (Open item), a Settings link for non-admins.
- [x] 14. People and roles, in two parts (user's decisions 2026-12-21: initial password typed by the admin, reissue allowed, no delete)
  - [x] 14a. People (done 2026-12-21): `/team` shell (1 query), `GET/POST /api/team`, `PATCH /api/team/{id}` (3 queries each; add and password changes may take 600 ms). Name, role, active switch, new password; log with before and after. No migration. Rules in `docs/rules.md`, Roles. Checked in headless Chromium, desktop and phone.
  - [x] 14b. What each role can do (done 2026-12-21): the switches card on `/team`; `GET /api/team/roles` and `PUT /api/team/roles/{role}/permissions/{code}` (3 queries each). Rules in `docs/rules.md`, Roles. Checked in headless Chromium, desktop and phone.
  - original proposal: the admin screen (the prototype's `team`) to create staff users and give a role (Admin, Account Specialist, Logistics), turn people on or off, and set what each role may do; every change logged. Needs the sign-in rule for new people (an initial password is the proposal). Customers are not users. Slices 10 and 12 match AS emails to users.
- [x] 15. Customer BOS codes, in parts (15a done 2026-12-21: table `customer_bos_codes` (migration `000017`), `CustomerBosCode`, command `vouchify:backfill-bos-codes`, no routes, rules in `docs/rules.md`, Customers; 15b done 2026-12-22: `bos_code_status` on requests (migration `000018`), `CheckDrInErp` flags and only a confirmed code auto-approves, a note on the request screen's Customer row, so nothing auto-approves until 15c; 15c done 2026-12-22 in two parts: 15c-1 routes `GET/POST /api/customers/{id}/codes`, `PATCH/DELETE .../codes/{code}` (`CustomerCodeController`), counts and `?codes=` on `GET /api/customers`, `CheckDrInErp` re-checks held claims once their code is confirmed; 15c-2 the Customers screen (chips, BOS codes column, drawer). Rules in `docs/rules.md`, Customers). Original proposal: table `customer_bos_codes` filled from the imported DRs (`dr_cust_no` in BOS, unconfirmed), a screen to confirm or map the rest, then the customer-code check and the "code is confirmed" condition for auto-approve. Needs the open item "AS per customer".
- [x] 16. In-place navigation (done 2026-12-21, one slice, 120 ms fade by the user's choice; no new routes, a swap costs the page shell's 1 query; rules in `docs/design.md`, Layout and navigation; was asked as "14", but 14 and 15 are already taken in **Next**):
  moving between admin modules swaps the content area with `fetch` instead of reloading the page. Sidebar, bottom bar and
  top bar stay; the URL and Back button keep working; each screen's script must start and clean up (polling, popups,
  listeners). Checked in headless Chromium, desktop and phone. Left out: nav count badges do not refresh on a swap. Known, not from this slice: the empty-state request popup throws `you_endorsed` of null in the console.

## System modules from `docs/design/prototype-v2.html` (proposed 2026-12-22, nothing built, plans need the user's OK)
The prototype v2 is the first prototype plus six modules (Items, Settings, Users, Roles, Audit logs, API logs) and a new permission model.
Everything else in it is the same as `prototype.html`. Sidebar groups: Work; Reference data (Items, Issue types, Return reasons);
System (Settings, Users, Roles, Audit logs, API logs). The old `/team` (People and roles) is replaced by Users and Roles; "Activity" becomes
Audit logs. Each slice follows `docs/workflow.md` (plan with a query table, then stop). Rules go to `docs/rules.md` and the look to
`docs/design.md` when the slice is built, not before. Open questions for these slices are in `docs/rules.md`, Open.
- [x] 18a. Detailed permissions (done 2026-12-22, no new screen, no new route; user's decisions: Admin holds every code, `requests.close` stays as an extra, `dashboard.view` is Admin only for now). Migration `2026_12_22_000004` (per role, nobody gains or loses a thing; not reversible), 27 codes in `RoleAndPermissionSeeder::PERMISSIONS`, `App\Support\PermissionRules`, `Role::adminId()`. Routes now check `view` / `add` / `edit` per page (Reference lists check inside `ReferenceController`, `requests.form` gate for the filing form). `setPermission` applies the rules and answers `also` (the other codes it moved); the switches card shows locked switches. Query counts unchanged (PUT stays 3; a refused Admin-lock write costs 2, because the Admin role's id is read once and then cached). 358 tests pass; checked in headless Edge, desktop and phone. Rules in `docs/rules.md`, Roles. `vouchers.resend` was left for 18b. The user must run `php artisan migrate` on any other install (the local database already ran it, by its own path only; `000003` request_photos is still pending, it belongs to the unfinished slice 4d).
- [x] 18b. Resend voucher email (done 2026-12-22, user's request; imported requests allowed by the user's decision). `vouchers.resend` (migration `2026_12_22_000005`, Admin and Account Specialist; the seeder gives the same). The Vouchers page does not exist, so the button is on the request screen. `POST /api/requests/{id}/resend` (2 queries, 3 when refused; measured 68 ms in a sandbox database) writes an `email_resent` event and `SendRequestEmails` mails the voucher again within a minute (a new event is a new mail; skips a voucher that is no longer active; imported requests are mailed only for this event). Refused (409) while an earlier resend waits or when the code is used or failed. The detail JSON gained `resend` in `actions` (still 3 queries: the voucher is one more join). 373 tests pass; checked in headless Edge, desktop and phone, with a real click. Rules in `docs/rules.md`, Customer emails. Left out: a resend from a Vouchers page, an email preview ("See email"), a resend count or daily cap.
- 18 (original proposal, kept for the record). Prototype: `MODS()`, `ACL0()`, `OLD`.
  - Permission codes become `page.action`: `view`, `add`, `edit`, never `delete` (records are turned off or closed), plus a few extras
    (`requests.endorse`, `requests.approve`, `requests.every`, `settings.run`, `logs.export`, `api.retry`). Pages: dashboard, requests,
    vouchers, customers, ras, items, issues, reasons, settings, users, roles, logs, api.
  - A migration maps today's flat codes to the new ones, per role, so nobody gains or loses a thing (`requests.file` to `requests.add`,
    `requests.view_all` to `requests.every`, `users.manage` to `users.*` and `roles.*`, `settings.manage` to `settings.*`, and so on),
    and removes the old codes. Gates and `config/pages.php` use the new codes. The seeder grants new codes once, as slice 4 did.
  - Built-in rules in code, not switches: Add or Edit turns View on; turning View off removes the page's other actions; everyone keeps
    `dashboard.view` and their own requests; an admin keeps `users`, `roles` and `settings` (view, edit), so the system always has an admin;
    the endorser can never approve.
  - Only create a code for a feature that exists (`vouchers.resend` and `requests.close`, reject and reopen, need a decision first).
  - Done when: every existing screen and route behaves exactly as before, tests green, `docs/rules.md` Roles and `docs/vouchify-phase1.md`
    (`permissions`) show the new codes. No routes, no screens.
- [x] 19. Items, in three parts (all done 2026-12-22) (user's decisions 2026-12-22: **read only**, no Active switch, no edit code, no PATCH; `items.view` Admin only; BOS code shown).
  - [x] 19a. Data (done 2026-12-22): table `items` (migration `2026_12_22_000006`, also grants `items.view` to Admin; the seeder gives the same), `Item`, job `SyncItems` (nightly 02:30), `vouchify:sync-items`. No routes. First live load: 699 items in 2.7 s. 378 tests pass. Local database: only that migration was run (`000003` request_photos is still pending). Rules in `docs/rules.md`, Items.
  - [x] 19b. The screen (done 2026-12-22, user's OK with the defaults for the claim numbers): `/items` shell (1 query; 2 on a cold role cache) and `GET /api/items` (3 queries; 26 to 42 ms with 4 to 6 ms in the database, in a throwaway SQLite database with 699 items and 80 lines; the same controller on the local MySQL: 2 data queries, 6 to 64 ms), `ItemController`, migration `2026_12_22_000007` (index on `request_lines.item_code`), nav entry (Items first in Reference data), four totals, search, chips All / Claimed, sortable table, drawer. 389 tests pass. Checked in headless Edge: desktop, 1000 px and phone, drawer, a sort, the chip and an empty search. `budget.log` got one line for `/api/items` (315.9 ms) during the headless run, when the machine was so loaded that a sign-in took 14 s; measured alone it was 26 to 42 ms and it did not repeat. Local database: only migration `000007` was run (`000003` is still pending). Rules in `docs/rules.md`, Items; look in `docs/design.md`, Items.
  - [x] 19c. Sync from BOS and the latest claims (done 2026-12-22, user's OK; new permission `items.sync`, Admin only, migration `2026_12_22_000008`): `POST /api/items/sync` (3 queries; 38 to 45 ms warm; 1 query when a double click hits the 60 s lock), `GET /api/items/{code}/claims` (2 queries; 31 to 57 ms), `SyncItems` is now a queued job (the nightly run too, so it needs the cron's `queue:work`), `GET /api/items` gained `run` and `can.sync` (still 3 queries). The button queues, the page looks every 10 s for 2 minutes. Checked live in headless Edge: click, `queue:work` (2 s), "Items are up to date" and the "last synced" time moved; the drawer's latest claims; desktop and phone. Tests: the 19c ones were appended to `ItemListTest` (and `SyncItemsTest`), not new files. `budget.log`: one line, `POST /api/items/sync` 355.9 ms, the first request after the server started (the first `/login` took 728 ms the same way); warm it is 38 to 45 ms. Local database: only `000008` was run (after 000006 and 000007); `000003` is still pending. Rules in `docs/rules.md`, Items; look in `docs/design.md`, Items.
  - Original proposal, kept for the record (`/items`, group Reference data, first in the group). Prototype: `itemsPage`, `itemRows`, `itemView`.
  - New table `items` (code, name, type, unit, pieces per unit, `active`, `synced_at`), filled by a job from the BOS item view `vw_items_dbase`
    (connection `bvap`, read only, nightly and on **Sync from BOS**). The button only queues the job: a page never calls BOS.
  - Screen: four totals (Items, Claims, Pieces claimed, Refunded), search, chips All / Active / Inactive / Claimed with counts, sortable
    table (Item with shell picture and code, Type, Unit, Claims, Pieces, Amount, Last claimed, Status), a drawer with product info, an
    Active switch (`items.edit`), claim info and the latest 5 claims. "Last synced" line.
  - Claim numbers are counted from `request_lines` (BOS returned lines per item, as the Dashboard's "Which eggs" does) and the voucher amounts.
    Budget watch: the list is 2 data queries at most (items, one grouped count over `request_lines`); cache if it cannot fit.
  - Routes: `GET /items`, `GET /api/items`, `PATCH /api/items/{code}` (active), `POST /api/items/sync`; every change logged.
  - Needs answers first: which columns the view really has (type, unit, pieces per unit) and what "inactive" does (see Open).
- [x] 20. Settings, rebuilt to the prototype (done 2026-12-22, parts 20a, 20b-1 and 20b-2) (`/settings`, replaces the slice 13 screen). Prototype: `setPage`, `SET`, `JOBS`, `ctl`. Split in two by the user (2026-12-22).
  - [x] 20a. The screen (done 2026-12-22; user's decisions: no extra fields, save bar, Test and Run now queue a job): sections (General, Vouchers, Approvals, Connections, Background jobs; no Email), the save bar (one `PUT` per changed value, so the routes and log rows are unchanged), a read-only view for `settings.view` without `settings.edit` (`can.edit` in the JSON), Connections and Background jobs from the latest `sync_runs` row of each job type. No migration, no new route. `GET /api/settings` is 2 queries warm, 3 cold (measured 29 to 32 ms warm; shell 1 query, 30 to 54 ms; in a sandbox SQLite database). The BOS values sit under Approvals and `sheet_sync_on` is the On switch of the "Copy old sheet rows" job (my layout choice). 420 tests pass; checked in headless Edge, desktop and phone, including a refused value, Discard and a viewer. Rules in `docs/rules.md`, Roles; look in `docs/design.md`, Settings. Left out: warning about unsaved changes when leaving the page.
  - [x] 20b-1. Test (done 2026-12-22, user's OK for the split; Run now is 20b-2): permission `settings.run` (migration `2026_12_22_000009`, Admin only; the seeder gives the same), `POST /api/settings/connections/{name}/test` (3 queries, 1 when the 60 s lock answers), queued job `TestConnection` (Shopify shop name, BOS `select 1`; one `sync_runs` row of type `test_shopify` or `test_erp`), `Shopify::shopName`, a **Test** button on the Shopify and ERP cards that queues, says "Testing…" and looks every 10 s for 2 minutes. `GET /api/settings` gained `can.run` (still 2 queries warm, 3 cold). The Connections and Jobs sections now sit outside the disabled fieldset, so a runner who cannot edit can still press Test. 428 tests pass (`TestConnectionTest`, 7; `DetailedPermissionsTest` lists `settings.run` with the codes that have their own migration). Checked live in headless Edge against a sandbox (Shopify pointed nowhere, BOS replaced by the local XAMPP MySQL): click, `queue:work`, ERP chip "Last run failed" to "Connected" with "ERP test passed", Shopify "test failed", a viewer sees no buttons, desktop and phone. Local database: `000009` not run (only the sandbox ran it); run `php artisan migrate` for the project database.
  - [x] 20b-2. Run now (done 2026-12-22, from the 20b plan the user approved, list unchanged; this finishes slice 20): `POST /api/settings/jobs/{key}/run` (3 queries, 1 when the 60 s lock answers; `sheet` is refused 422 while its switch is off and 409 `reload` on a cold settings cache), queued job `RunJobNow` (runs the real job's `handle`; four jobs: usage, customers, items, sheet), `runnable` per job in `GET /api/settings` (still 2 queries warm, 3 cold), a **Run now** column in the jobs table (the sheet's button only while it is on). The Test and Run now buttons share one `ask()` in `settings.js` (renamed `testing` to `busy`). 433 tests pass (5 new in `TestConnectionTest`, now Test and Run now together). Checked live in headless Edge against a sandbox (Shopify nowhere, BOS item view replaced by the local XAMPP MySQL, so the run failed as expected): click, "Running…", `queue:work`, "Failed" and a toast on the row, desktop and phone, a viewer sees no buttons, no console errors. The success path is covered by a test (a faked customers run). Left out: Run now for Check DR, Create voucher, emails and Cover RA (by design).
  - Original 20b text, kept for the record: Test and Run now: new permission `settings.run` (migration, Admin only), `POST` routes that only queue a job (Test Shopify, Test ERP, Run now for the jobs with a button), the result read back from `sync_runs` (the page looks every 10 s for 2 minutes, as Items does). Needs its own plan.
  - Original proposal, kept for the record:
  - Left section list on desktop, a sticky chip row on a phone, one section at a time: General, Vouchers, Approvals, Email, Connections,
    Background jobs. A save bar ("N unsaved changes", Save, Discard) with a dot on sections that changed; a viewer role sees it read only
    (`settings.view`, `settings.edit`, `settings.run`).
  - Keeps the six values of slice 13 (auto-approve limit, BOS price check, max price per piece, recheck times, recheck days, sheet sync) and
    their rules (`SettingRules`, cached, logged with before and after). The save model changes from "save on blur" to the save bar:
    the user must OK that, since it is a UX change.
  - Connections: Shopify, ERP (BOS), BOS order API. **Test** queues a job and the card shows its last result (a page never calls
    Shopify or BOS). Background jobs: name, when it runs, last run (from `sync_runs`) with OK or Failed, **Run now** (`settings.run`, queues
    the job), an on/off for jobs that have a switch. Never any secret on the page.
  - Not built unless decided (see Open): system name, company name, time zone (fixed `Asia/Manila`, shown read only), voucher expiry,
    "combine with order discounts", "flag requests with no move after N days", returned-request reminder days, email on/off, sender name,
    reply-to. Several change how vouchers or mail already behave.
  - Left over from before: a Settings link for people without `settings.edit` (now they get the read-only view).
- [ ] 21. Users (`/users`, replaces the people half of `/team`). Prototype: `usersPage`, `userRows`, `userForm`, the add drawer.
  - List: search, chips All / role / Turned off with counts, avatar, name, "You", email, role with icon, Active or Turned off, last sign-in
    ("Never signed in"), a row that opens an edit drawer (a bottom sheet on a phone). Add user drawer with role cards that describe each role.
  - Edit drawer: name, role, "Can sign in" switch, a note when it is your own account (own role and sign-in locked, as today), a
    read-only note and disabled fields for `users.view` without `users.edit`. Every change logged with before and after.
  - Keeps the user's decisions of slice 14a: the admin types the initial password, reissue allowed, no delete. The prototype's
    "They get an email with a link" and "Send a password reset link" need a decision (see Open).
  - The roles' "N people" button on the Roles screen opens this list filtered by role.
  - Routes: `GET /users`, then `GET/POST /api/users`, `PATCH /api/users/{id}` (moved from `/api/team`; the 600 ms exception for password hashing
    moves with them). `/team` keeps only the roles card until slice 22.
- [ ] 22. Roles (`/roles`, replaces the roles card of `/team`). Prototype: `rolesPage2`, `rSync`, the `data-acl` handlers.
  - Roles list (icon, name, people count, "N of M pages") and a detail card: view, add, edit boxes per page, an extras column
    (Endorse or return, Approve amounts, See every customer, Run jobs, Export, Retry failed calls), a search box over pages and actions,
    **Select all** per group and per column that only touches the rows on screen, locked boxes with a lock icon, customers shown only the
    "Work" pages (staff pages say "Staff only"), a legend saying there is no delete, and a "Compare all roles side by side" table.
  - Each box saves at once with a "Permission updated" toast and a log row (before and after); bulk actions log one row with the count.
    Rules are those of slice 18, enforced in the server, not in the page.
  - Routes: `GET /roles`, `GET /api/roles`, `PUT /api/roles/{role}/permissions/{code}`, `PUT /api/roles/{role}/permissions` (bulk, one
    transaction). Budget watch: 3 queries each; the permission cache is cleared once per write. `/team` and its nav item are removed.
  - Creating new roles still waits for the Open item "Extra staff roles".
- [ ] 23. Audit logs (`/logs`, `logs.view`, replaces the unbuilt "Activity" page). Prototype: `auditPage`, `auditRows`, `auditView`.
  - One read-only, append-only list of every change: when ("Today", "Yesterday"), who (avatar and role, or the system), what happened, the
    request number (opens it), a kind chip (Request, Voucher, Users, Roles, Settings, System). Four totals (changes today, by people, by
    the system, admin changes in 7 days), search (person, action, VR number), Who (everyone, people only, system only, one person),
  - The prototype lists Customer as a role in this matrix, but customers are not users here (own guard, slice 30). Show Customer as a fixed,
    read-only row, or leave it out: ask before planning.
    period (today, 7, 30 days, all time), kind chips with counts, "Show 50 more". A drawer shows the entry, a Before / After table built
    from `meta`, and "Entry #n. Audit entries can't be edited or removed, not even by admins." No edit or delete route exists.
  - Export CSV (`logs.export`): the filtered period, never more than a set number of rows. It is itself logged.
  - Data: `activity_logs` plus `request_events` (whether to merge both is an Open item). Needs a `kind` the screen can filter on (derived
    from the action prefix, or a column added by migration) and server paging (the prototype's 200-entry shortcut is not used).
    Budget watch: auth 1, one query for the page (union or one source), one for the counts.
  - Routes: `GET /logs`, `GET /api/logs`, `GET /api/logs/{id}`, `GET /api/logs/export`.
- [ ] 24. API logs (`/api-logs`, `api.view`). Prototype: `apiPage`, `apiRows`, `apiView`, `seedApi`.
  - New table `api_logs` (system Shopify, ERP or Email; call name; endpoint text; status code; duration ms; ok; request id; masked request and
    response JSON; `created_at`). Written by the code that already makes those calls: `App\Support\Shopify` (token, find, create, usage,
    customers), the ERP reads in `CheckDrInErp` and the backfill, and the mail send. Keys, secrets, tokens and full customer IDs are masked
    before saving. A Shopify answer of 200 with `userErrors` counts as failed.
  - Screen: four totals (Calls and Failed in 24 h, Average time, BOS order API Off), search (call, code, request), chips All / Shopify / ERP /
    Email / Errors with counts, table (Time, System, Call with endpoint, Result chip, Took, Request), the latest 100, a drawer with Sent and
    Received, a note for 200-with-errors, and **Retry** for failed calls (`api.retry`) that queues the same job again, not a raw replay.
  - A prune job deletes calls older than 90 days (needs the user's OK: other logs are never deleted, see Open).
  - Routes: `GET /api-logs`, `GET /api/api-logs`, `GET /api/api-logs/{id}`, `POST /api/api-logs/{id}/retry`. The page itself never calls Shopify or BOS.
  - Budget watch: log writes happen in jobs, never in a page request; list plus counts in 2 data queries.

## Role views: what each person sees (proposed 2026-12-22, nothing built, plans need the user's OK)
The end goal is the output for each role. Checked against `docs/design/prototype-v2.html` on 2026-12-22. Built so far for staff: the Requests
list, the request screen with its review actions, Fix and resend, the Logistics tab, Customers, reference data, and the admin Dashboard.
**Not built:** the home of an Account Specialist (AS) or Logistics (a placeholder today), the staff Vouchers page, RA records, notifications,
the phone Find, and every customer screen (no customer sign-in, no customer role, no customer guard). The voucher code is shown on no screen.
Run order is not decided. Proposed: finish 19, then 25 to 29 (staff, no decisions needed), then 20 to 24, then 30 to 35 once customer
sign-in is decided. The user sets **Next**.
- [x] 25. Staff Home (done 2026-12-22, in two parts, 25a then 25b, the user's OK to run both in a row; done out of order, **Next** stays 19b; AS and Logistics; prototype `staff()`, `home0`, `queued`). The admin keeps the Dashboard.
  - 25a: the "Needs you" rule (`VoucherRequest::needsYou`, `needingQuery`; `docs/rules.md`, Requests), `GET /api/requests` gained `counts.me`, `own` and `?stage=me` (still 3 queries), `/api/me` gained `counts.home` (the phone's Home tab badge; +1 query, so 2 warm and 3 cold, none for the admin), the Home screen (heading, chips, the list as the shared `partials/request-list`). The stage select got the prototype's `.cap select` rule (beside the search).
  - 25b: `GET /api/staff/home` (`StaffHomeController`, 2 queries) and the Up next card. The BOS warning says "returned", as `CheckDrInErp::note` does (BOS counts returned pieces). Tests: `StaffHomeTest` (14). `docs/design.md`, The staff Home. Left out: the RA-pair hiding of the prototype, the admin's "stuck over 3 days" badge, the "Latest activity" card. Known, not from this slice: the request popup throws `you_endorsed` of null in the console (see slice 16); the Home now loads the popup too.
  - Original proposal, kept for the record:
  - Heading "N requests waiting for you" / "You're all caught up" (people who can endorse or approve), else "N requests in progress"; stage chips
    with counts, **Needs you** first, the chip for the role's own stage left out (it is the same list); the Requests list below; an **Up next** card:
    the oldest waiting request with its first proof photo, customer, pieces and issue, DR, how long ago it was filed, a one-line BOS mismatch
    warning, and a **Verify VR-...** / **Check DR for VR-...** button that opens the request popup. "Nothing needs you right now" when empty.
  - "Needs you" is one rule, shared with the Dashboard's "needs you" (filed ones for a verifier, endorsed ones for an approver who did not endorse
    them) and added to the Requests list (`?stage=me`). Staff who can act land on it. Phone: the Requests tab shows the waiting count.
  - Routes: no new page. `GET /api/staff/home` (counts per chip, up next) or the Requests endpoint with `stage=me` plus counts. Budget watch: 3
    queries (auth, counts by stage in one grouped query, the oldest request with its photo).
- [x] 26. Vouchers page for staff (done 2026-12-22, parts 26a and 26b), split by the plan the user approved (2026-12-22) into 26a (the list and the drawer) and 26b (the pickers and By customer). Done out of order: **Next** is unchanged.
  - [x] 26a. The list and the drawer (done 2026-12-22; user's decisions: an AS sees only the vouchers of their own requests, a used voucher with no order name shows the date only): `/vouchers` shell (1 query) and `GET /api/vouchers` (3 queries; `VoucherController`), the three status cards, search (code, name, email, order), sortable list, 10 a page, the drawer with the coral ticket, **Copy code** and **Resend email** (the route of slice 18b, no new write route). No migration. Real local MySQL with 5,285 vouchers, in-process as the admin: cold 364 ms (role cache and first connection after a cache clear; one `budget.log` line, removed), warm 77 ms, with a status filter, a sort or a search 35 to 53 ms, always 3 queries counting auth (the in-process run presets the user, so 2 data queries show). Sandbox SQLite + headless Edge: desktop, 1000 px, phone, light and dark, a used and a ready drawer, Resend click, empty search, paging. 445 tests pass (`VoucherListTest`, 11; `ShellTest` and `ReferenceDataTest` now expect Vouchers in the nav). `.kv` moved from `items.css` to `lists.css` (shared). Rules in `docs/rules.md`, Vouchers; look in `docs/design.md`, Vouchers. Known: the local database holds no `used` voucher today, so the Used card shows 0 there.
  - [x] 26b. The pickers, chips and By customer (done 2026-12-22, from the plan the user approved; user's OK with the recommendations: a pick applies at once, an opened group shows the newest 50 tickets): `GET /api/vouchers` gained `?customers=`, `?days=7|30|90`, `?per=` and `?view=customers` (still 3 queries; no new write), and `GET /api/vouchers/customers?q=` is the Customer picker (2 queries). Screen: Customer and Issued picker buttons, chips with Clear all, a List / By customer switch, groups that open to coral tickets. No migration. Real local MySQL (5,285 vouchers, the biggest customer has 163), in-process as the admin: By customer 91 ms warm (223 ms cold, one `budget.log` line, removed), a page 7 search 73 ms, with a status or days filter 39 ms, a group's tickets 15 ms, the list with `days` 30 to 36 ms, the picker 52 ms (7 to 11 ms narrowed); always 3 queries counting auth (2 for the picker). Sandbox SQLite + headless Edge, desktop and phone: switch view, open a group and a ticket, the drawer from a ticket, pick two customers, 30 days, back to the List with the same filters, remove a chip, Clear all, the empty state and its link. 471 tests pass (`VoucherListTest` is now 21: 10 new). Rules in `docs/rules.md`, Vouchers; look in `docs/design.md`, Vouchers. Known: the phone group row has no bar; a group shows at most the newest 50 tickets.
  - Original proposal, kept for the record. The nav entry exists in
  `config/pages.php`; the route does not.
  - Three status cards (All issued, Ready to use, Used) with amount and count; search (code, name, order, email); a Customer picker (many) with the
    usable amount each; an Issued picker (any time, 7, 30, 90 days); filter chips with "Clear all"; **List** (Voucher, Customer, Order, Issued, Status,
    Amount; sortable; 10 a page) and **By customer** (groups with a used/usable bar and their tickets).
  - A voucher opens a drawer: the coral ticket with the **code** (first screen to show it), customer, issued, approved by, request link, used on
    (order and date), **Copy code**, and **Resend email** (`vouchers.resend`, the route of slice 18b). No "Simulate a checkout": Shopify reports use.
  - Who sees which vouchers follows who sees the request (an AS only their own, `VoucherRequest::mine`); see Open.
  - Routes: `GET /vouchers`, `GET /api/vouchers`, `GET /api/vouchers/customers` (the picker). Budget watch: 3 queries (auth, status totals in one
    grouped query, the page); the picker is its own request.
- [ ] 27. Notification bell, one slice per role (prototype `notes()`, `bell()`, `markRead()`, `unread()`). Run 27a first: it builds the shared part. The customer's is slice 35.
  - **Shared rules (built in 27a, the others only add wording):** a notification is derived from `request_events`, never stored as its own row,
    never about your own action, limited to the requests that person may see (`VoucherRequest::mine` for an AS), newest 20, within 6 days. Each
    says what happened and the request, and opens it. One thing is stored: when each person last read, and which single ones they dismissed
    (one column or a small table). **Mark all read** and click-to-read. Live: the 30 second pulse (slice 7b) carries the unread count, so no
    new poll. Routes: `GET /api/notifications`, `POST /api/notifications/read`. Budget watch: 3 queries (auth, the events, the read marker).
    The desktop bell sits beside the page pill (`docs/design.md` waits for it); the phone gets the **Alerts** tab with the count, between Vouchers and Me.
  - [ ] 27a. Account Specialist bell (also the shared base above). Hears: a new request from a customer, a customer fixed one, Logistics returned one
    ("Logistics returned VR-..." with the note), one was approved, one was auto validated, and "New from RA: name" when RA started one for them.
    Auto filed requests are skipped on "Filed". Does not hear Logistics-only events (ready for a DR check).
  - [ ] 27b. Logistics bell. Hears: "Ready for a DR check" when an AS endorses (the same event also says "VR-... is approved" or "went back for a fix"
    once its stage moved on). Does not hear new filings, RA starts or approvals it made itself.
  - [ ] 27c. Admin bell. The admin can verify and approve, so it hears the union without RA starts and without "was approved" (the admin sees
    those in the Dashboard): new request, fixed, ready for a DR check, Logistics returned. Needs a look once real traffic exists: if it is
    too noisy, ask the user before narrowing it. The bell is added to the Dashboard top bar (the Dashboard has no bell today).
- [ ] 28. RA records (`/ras`, `ras.view`; prototype `raPage`, `raFill`). The nav entry exists; the route does not.
  - A list of the returns the RA app sent (search by name, RA or DR; sort; 10 a page): the RA, reason and pieces, received, BOS amount, and whether a
    request was **Created** or the DR was **Already filed** (with the VR number, which opens it). Read only for now (`ras.edit` has nothing to do yet).
    No "Simulate an RA": RA posts to `POST /api/ra/requests` (slice 10a).
  - Data: the requests with `source = ra` (`ra_no`); a "record" is a request, so no new table. Needs the user's say if RA records that created no
    request must also be listed (see Open). Routes: `GET /ras`, `GET /api/ras`. Budget watch: 3 queries.
- [ ] 29. Find (the phone egg for staff; prototype `find`, the top pill search). Find a request by DR, VR number or customer name from the egg, and from
  the desktop page search. Results open the request. `find` is already in `/api/me`; nothing opens yet. Route: `GET /api/requests/find?q=`
  (2 queries, 8 results, scoped like the list). Left out of earlier slices on purpose.
- [ ] 30. Customer sign-in and the customer shell. **Blocked by the Open item "Customer sign-in".** Built only after the user decides.
  - A `customer` guard and provider on `customers` (not `users`), a sign-in that matches the user's decision, a customer role with a fixed small
    permission set (view and file own requests, view own vouchers), `/api/me` for customers, the customer nav (Home, Orders, Requests, Vouchers)
    and phone bar with the **File** egg, the account menu. Customers never see BOS or ERP (`docs/rules.md`, Roles). Scoping: a customer sees only
    their own requests and vouchers, in the requests list, the request screen, and every endpoint (the staff scope is by AS, a customer's is by `customer_id`).
  - Staff and customers must not reach each other's routes. Tests for both. Budget watch: sign-in is the existing 3-query, 600 ms exception.
- [ ] 31. Customer Requests and the request screen (prototype `track()`, the customer branches of `request()`).
  - Requests list as rows: "N pcs, issue", VR number, filed how long ago, four mini progress dots, a status line ("Needs a fix from you", "Logistics is
    setting the amount", "₱X voucher ready", "Used on order ..."), newest first, search, and for a returned one the remarks with **Fix and resend**.
  - The request screen with the customer wording ("Delivery found", "Approved", not the BOS card, no staff panel), details, proof, history without staff
    notes, Previous / Next, and a note when we started it for them (RA). Reuses `request-body`; the server leaves out what a customer must not see.
- [ ] 32. Customer Home and Vouchers (the egg wallet; prototype `wallet()`, `copyTk`, `usedList`, `reveal`, `crack`).
  - Home: "N vouchers waiting in your egg" with the usable total, or "Your egg isn't ready yet" with Track, "Your egg is empty", "No vouchers yet";
    **Requests in progress** (returned first) and **Vouchers used**. Vouchers page: "₱X still usable out of ₱Y issued" with a bar, **Ready to use**
    tickets with **Copy code** and the order, **Used** list, search once there are more than 8.
  - The "crack the egg" reveal is a non-negotiable (`docs/design.md`): lazy-loaded, same pattern as the 3D login egg, reduced motion gets a still.
  - Routes: `GET /api/me/home`, `GET /api/me/vouchers` (3 queries each, scoped to the customer).
- [ ] 33. Customer filing (the File page for a customer; prototype `file()`, the 3-step phone wizard, `fix`). Closes the "4d" leftover.
  - Name and email come from the sign-in (not typed); DR number, delivery date, issue (only the issue types marked for customers), pieces,
    account specialist or sales contact, proof photos or PDF, notes. Desktop: one form with the egg tray beside it. Phone: three steps with progress
    eggs and a Back / Next dock, the bar hidden. Fix and resend for a returned request, with "What to fix" on top.
  - Reuses `POST /api/requests`, `/photos`, `/fix` with a customer scope and the "customer sees" column of issue types (waits for this slice, see
    `docs/design.md`, Reference data). A DR can still be filed once, ever. Needs the user's answer on what a customer may pick for the AS (see Open).
- [ ] 34. Customer Orders and "Report a problem" (prototype `ordPage`, `ordRow`, `orderCard`). **Blocked** by the Open items "BOS API" and the orders data.
  - A list of the customer's orders (All, On the way, Delivered) with a four-step progress and total, and an order card (timeline, items, subtotal,
    voucher used, total, DR number). **Report a problem** on a delivered order opens the filing form with the DR and delivery date filled in.
  - Shopify gives only recent orders to this app (no `read_all_orders`, `docs/shopify.md`) and DR numbers come from BOS. Needs: where orders are read
    from (a nightly job, never a page), what to keep (`orders`, `order_drs` in `docs/vouchify-phase1.md`), and the BOS endpoint. Until then the
    customer files with the DR typed (slice 33) and the Orders tab stays out.
- [ ] 35. Customer bell (the customer role's notifications; needs 27a and slice 30; prototype `notes()` customer branch): "We started VR-... for you", "needs a fix",
  "passed the first check", "Your ₱X voucher is ready (crack your egg)", "Voucher used on order ...". Same bell, phone bar and live count.
