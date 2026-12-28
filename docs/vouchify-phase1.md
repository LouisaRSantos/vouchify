# Vouchify Phase 1: data and ERD

Dec 20, 2026 · @Louisa

## What the sample data shows

The DR number is the key that ties everything together: the sheet, the ERP and the Shopify order all share it.

| Finding | Evidence in the sample | What it means for the design |
| --- | --- | --- |
| The sheet’s `si_number` is the ERP `dr_no` | `MADBDR0000004902` in both | Join the ERP on `dr_no`, never on `dr_cust_no` (it does not match Shopify) |
| The voucher code is built from the DR | DR `MADBDR0000004902` → code `MAD004902`; `VICBDR0000004363` → `VIC004363` | The code rule is in `docs/rules.md`, Vouchers. One DR can only ever make one code, which already enforces one voucher per DR |
| One DR has many ERP rows, one per SKU | `net_delivered` is per line item | Always group by `dr_no`; keep the per-SKU lines inside a request |
| `dr_unit_price` is per selling unit (pack or tray), not per egg | 3 qty = 30 pcs at ₱123.30; 17 qty = 102 pcs and `dr_ret_amount` ₱1,285.20 = 17 × ₱75.60 | Price per piece = unit price × qty ÷ pcs, worked out on each ERP line, so pack sizes never need to be known. Pieces × unit price would overpay by up to 30 times |
| Approved amounts match a per-egg price | ₱660 for 75 pcs = ₱8.80; ₱990 for 120 pcs = ₱8.25 | Amount = pieces × price per egg of that SKU, rounded to 2 decimals |
| `order_reference` is the Shopify order name | `CRS39175` | Store it; it is how staff find the order in Shopify |
| `customer_ID` is the Shopify customer ID, saved as a number | `917283645102` | Store Shopify IDs as text, never as a number, so long IDs are not rounded |
| Photos are Google Drive links | `DocId=1bEWXN9…` | Import them as links; new uploads go to the app’s own storage |
| No usage tracking today | Nothing in the sheet says a code was used | New in Vouchify: `used_at` and the order that used it, read from Shopify |

**Shopify voucher settings today** (from your screenshots), which Vouchify will copy when it creates codes:

- Fixed peso amount off, locked to one customer.
- No minimum purchase.
- Usable 1 time in total, and once per customer.
- Combines with order discounts.
- No end date.

## ERD

*Diagram: Every claim is one request on one DR, linked to both systems (Vouchify ERD · 17 tables in 4 groups, 2 outside systems)*

A request is one claim on one DR. Staff reach it through their role’s permissions, and the customer masterlist ties the Shopify email and ID to the ERP customer code. Its SKU lines are copied from the ERP when it is checked, and an approved request makes exactly one voucher, which Shopify turns into a code and later reports as used.

## Tables, column by column

Vouchify’s own database holds 17 tables in four groups: access, master data, requests and system. The ERP stays read-only through a second Laravel connection (`erp`), and Shopify keeps owning customers, orders and discounts; Vouchify stores only their IDs.

### users: staff who sign in

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| name | varchar(120) |  |
| email | varchar(190), unique | Company email, as in `account_specialist` and `approver_email` |
| password | varchar(255) | Hashed by Laravel |
| role\_id | FK roles | One role per person |
| is\_active | boolean | Turn off instead of deleting, so history keeps the name |
| last\_login\_at | timestamp, null |  |

### roles

| Column | Type | Note |
| --- | --- | --- |
| id | int, PK |  |
| code | varchar(40), unique | admin, account\_specialist, logistics, customer; a role made on the Roles screen gets a code from its name |
| name | varchar(60), unique | As shown on the Roles screen |
| description | varchar(200), null | One line about the role (slice 22a) |
| is\_system | boolean | Built-in roles cannot be deleted or turned off |
| is\_active | boolean, default 1 | A role can be turned off, never deleted; a turned-off role cannot be given to a person (slice 22b) |
| is\_staff | boolean, default 1 | 0 for the Customer role: customers are not users (`docs/rules.md`, Roles) |

### permissions

| Column | Type | Note |
| --- | --- | --- |
| id | int, PK |  |
| code | varchar(60), unique | `page.action`, e.g. requests.view, requests.add, requests.edit, requests.endorse, requests.approve, requests.every, requests.close, vouchers.view, customers.view, customers.edit, ras.view, items.view, items.sync, issues.add, settings.run, users.edit, roles.edit, settings.edit, dashboard.view, logs.view. The full list is `RoleAndPermissionSeeder::PERMISSIONS`; the rules are in `docs/rules.md`, Roles |
| name | varchar(100) |  |
| group | varchar(40) | Work, Reference data, System: groups the checkboxes on screen |

### role\_permissions: which role can do what

| Column | Type | Note |
| --- | --- | --- |
| role\_id | FK roles | Primary key together with permission\_id |
| permission\_id | FK permissions |  |

The code checks permissions, never role names, so a new role needs no code change. Customers are not in `users`: they sign in on their own guard and only ever see their own data.

### items: the BOS item master (slice 19a, read only)

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| code | varchar(30), unique | BOS item code (`i_bositemcode`); `request_lines.item_code` holds the same |
| name | varchar(255) | `i_ebtitemdesc` |
| type | varchar(40), null | `i_class` without `TE_`, in words (White, Brown, Quail, Salted, Liquid Eggs, White Brown) |
| unit | varchar(20), null | `i_uom` (PC, TRA, CAS, DOZ, PAC, BDL, KG, TRY) |
| pcs\_per\_unit | decimal(12,3), null | `i_pcsperuom`, from BOS, never assumed |
| synced\_at | timestamp, null | Last time `SyncItems` saw it |

### customers: the customer masterlist

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| email | varchar(190), unique | Sign-in and the Shopify match. One Shopify account per mother branch |
| shopify\_customer\_id | varchar(32), unique, null | Text, not a number |
| name | varchar(150) | Full name: first + last name from Shopify, else the email (staff-typed until the sync links the row) |
| first\_name, last\_name | varchar(100), null | From Shopify (slice 11a) |
| store\_code | varchar(100), null | Shopify's default address company (e.g. `CRS-L1629`), null when empty |
| phone | varchar(30), null |  |
| account\_specialist\_id | FK users, null | Only if each customer has a fixed AS (question 3) |
| is\_active | boolean |  |
| last\_login\_at | timestamp, null |  |
| synced\_at | timestamp, null | Last refresh from Shopify |

### customer\_bos\_codes: the ERP codes under each customer

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| customer\_id | FK customers |  |
| bos\_cust\_no | varchar(50), unique | `dr_cust_no` in `net_delivered` |
| branch\_name | varchar(150), null |  |
| is\_mother | boolean | The branch that owns the Shopify account |
| source | enum: history, manual, sync | How the code was found |
| confirmed\_at | timestamp, null | Set when an admin checks it; codes from history start unconfirmed |

Together these two tables are the customer masterlist: Shopify knows the mother branch by email and ID, the ERP knows each branch by its code.

The codes are filled in three steps. First, every Shopify customer is imported with no code. Next, the old sheet fills most of them (`source = history`): each row has an email and a DR, and that DR’s `dr_cust_no` in the ERP is the customer’s code. Last, an admin maps the rest by hand. Until a customer has a code, a new request is still accepted but flagged for the AS to check the DR by eye; once codes exist, a DR whose `dr_cust_no` is not one of the customer’s codes is blocked.

### orders: a copy of the Shopify orders (slice 34a)

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| shopify\_order\_id | varchar(30), unique | Digits as text |
| name | varchar(20), index | `CRS45524` |
| shopify\_customer\_id | varchar(30), null | Digits as text; indexed with `placed_at`. Null for a guest order |
| placed\_at | datetime | Manila time, like every time here |
| financial\_status, fulfillment\_status | varchar(30), null | Shopify's display statuses (`PAID`, `FULFILLED`, ...) |
| fulfilled\_at | timestamp, null | The first successful fulfillment |
| cancelled\_at | timestamp, null | Kept, hidden on the page |
| subtotal, discounts, total | decimal(12,2) | Shopify's current amounts |
| items | json | `[{title, sku, qty, price}]`, display only (15 lines an order at most are read) |
| shopify\_updated\_at, synced\_at | datetime |  |
| delivered\_on | date, null | The first DR BOS received: "Delivered" (slice 34c) |
| last\_delivered\_on | date, null | The latest DR BOS received: the report window counts from it |
| drs\_complete | boolean | Delivered value reached the subtotal: never asked again |
| drs\_checked\_at | datetime, null | When SyncOrderDrs last asked |

### order\_drs: which DRs belong to a Shopify order

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| shopify\_order\_name | varchar(20), index | e.g. `CRS39175` |
| dr\_no | varchar(50) | One order can have several DRs |
| received\_on | date, null | BOS `dr_received_date`; null until BOS has the DR, or while its date is after today |
| delivered\_value | decimal(14,2) | price × (net + returned qty) over the DR's lines |
| fetched\_at | datetime |  |

Unique on `shopify_order_name` + `dr_no` (slice 34c); index on `dr_no` (QA-07, whose order a DR is on). Filled by SyncOrderDrs from the BOS remittance API; never deleted. The claim form will list an order's DRs from here (slice 34d).

### issue\_types: reference list

| Column | Type | Note |
| --- | --- | --- |
| id | int, PK |  |
| code | varchar(30), unique | returned\_breakages, breakages, underserved, others |
| name | varchar(60) | As shown to customers |
| is\_active | boolean |  |

### return\_reasons

| Column | Type | Note |
| --- | --- | --- |
| id | int, PK |  |
| code | varchar(30), unique | For RA-created requests |
| name | varchar(60) |  |
| is\_active | boolean |  |

### voucher\_requests: one claim on one DR

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| ra\_no | varchar(50), null, unique | The RA app's number for an RA request |
| ticket\_no | varchar(30), unique | Keeps the old `RTV…` numbers. New ones are `RTV-<order digits>-<DR digits without leading zeros>` (`RTV-45500-37690`), made when the request is filed |
| customer\_id | FK customers |  |
| dr\_no | varchar(50), index | Looked up in BOS from the Shopify order (CRS), e.g. `MADBDR0000004902` |
| shopify\_order\_name | varchar(20), null | e.g. `CRS39175` |
| dr\_date | date | `si_date` in the sheet |
| issue\_type\_id | FK issue\_types |  |
| pcs\_claimed | int | What the customer says |
| pcs\_erp | int, null | What the ERP shows, copied at check time |
| amount\_computed | decimal(12,2) | Sum of the request’s lines |
| amount\_approved | decimal(12,2), null | What Logistics or the AS approves |
| source | enum: customer, ra, import |  |
| stage | enum: filed, returned, endorsed, approved, issued, rejected, covered |  |
| auto\_validated | boolean | ERP pieces matched the claim |
| erp\_status | enum: pending, ok, no\_match, no\_data, price\_check | Where the claim stands against BOS (`docs/rules.md`, BOS) |
| erp\_checked\_at | timestamp, null | Last BOS check |
| account\_specialist\_id | FK users, null | Who should verify |
| endorsed\_by, endorsed\_at | FK users, timestamp | The app checks that endorser and approver differ |
| approved\_by, approved\_at | FK users, timestamp |  |
| covered\_by\_id | FK voucher\_requests, null | Closed as “Covered by” another request |
| remarks | text, null | Staff remarks shown to the customer |
| notes | text, null | The customer's own words: what went wrong, anything else (the "Others" description too) |
| dr\_key | varchar(50), null | The delivery a claim names, empty on RA and imported ones. Unique with `customer_id`: one claim per customer on a delivery (`docs/rules.md`, Who holds a delivery) |
| customer\_dr | varchar(50), null, unique | The same value, only while the claim holds the delivery. Its unique index is what keeps a delivery to one request |
| legacy\_form\_id | varchar(100), null | `google_forms_id`, for tracing imports |
| row\_hash | char(32), null | Set only by the sheet copy: the request came from the Google Form |
| sheet\_code | varchar(20), null | The voucher code the old app put in the sheet row (`docs/pilot.md`) |
| sheet\_edited | bool, default 0 | The AS edited a Google Form request's details and the sheet does not show them yet |
| sheet\_state | varchar(4), null | Who moved a Google Form request last: null the old app, `due` Vouchify and not yet written to the sheet, `sent` written (`docs/rules.md`, Write back) |
| created\_at, updated\_at, deleted\_at | timestamps | Soft delete only |

### request\_lines: the ERP SKU lines behind the amount

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| request\_id | FK voucher\_requests |  |
| item\_code | varchar(50) | `dr_item_code` |
| pcs | int | Pieces returned on this SKU (`dr_ret_pcs`) |
| item\_desc | varchar(255), null | The item's name from the BVAP view, copied at check time |
| price\_per\_pc | decimal(12,4) | `dr_ret_amount ÷ dr_ret_pcs` of the BOS line |
| amount | decimal(12,2) | pcs × price\_per\_pc, rounded |

The lines are copied from the ERP when the request is checked, so a later ERP change never changes an approved amount.

### request\_photos

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| request\_id | FK voucher\_requests |  |
| source | enum: upload, drive | Drive for imported rows |
| path | varchar(255) | Storage path or Drive file ID |
| name | varchar(120), null | The file's own name, shown as its caption |
| mime | varchar(50), null | image/jpeg, image/png, image/webp or application/pdf |
| uploaded\_by | FK users, null | Who added it |
| created\_at | timestamp | |

### vouchers: one per approved DR

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| request\_id | FK voucher\_requests, unique |  |
| customer\_id | FK customers |  |
| dr\_no | varchar(50), unique | The database itself blocks a second voucher on a DR |
| code | varchar(20), unique | e.g. `MAD004902` |
| amount | decimal(12,2) |  |
| shopify\_discount\_id | varchar(64), unique, null | `gid://shopify/DiscountCodeNode/…` |
| status | enum: pending, active, used, failed | pending until Shopify confirms; failed keeps the error for a retry |
| issued\_at, emailed\_at | timestamps, null |  |
| used\_at | timestamp, null | New: from Shopify |
| used\_order\_name | varchar(20), null | The order that used it |
| checked\_at | timestamp, null | Last usage check |

### request\_events: the activity log

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| request\_id | FK voucher\_requests, index |  |
| actor\_type | enum: customer, staff, system | system = ERP check, Shopify, import |
| actor\_id | bigint, null | users.id or customers.id |
| action | varchar(40) | filed, returned, endorsed, approved, code\_created, emailed, used… |
| from\_stage, to\_stage | varchar(20), null |  |
| note | text, null |  |
| meta | json, null | e.g. the ERP pieces seen |
| created\_at | timestamp | Never updated |

### activity\_logs: everything outside a request

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| actor\_type, actor\_id | varchar(20), bigint, null | Who did it |
| action | varchar(60) | e.g. user.created, role.permissions\_changed, setting.changed, login |
| subject\_type, subject\_id | varchar(60), bigint, null | What it was done to |
| meta | json, null | Before and after values |
| ip | varchar(45), null |  |
| created\_at | timestamp | Never updated |

### api\_logs: calls to Shopify, the ERP and email (slice 24a)

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| system | varchar(10) | shopify, erp, email |
| call | varchar(60) | e.g. Create voucher, Check DR, Send voucher email |
| endpoint | varchar(255) | e.g. POST /admin/api/2026-10/graphql.json · Create voucher |
| status\_code | smallint, null | HTTP status; null for the ERP and email |
| duration\_ms | int |  |
| ok | boolean | A Shopify 200 with `userErrors` is 0 |
| request\_id | bigint, null | The voucher request, when the call is about one |
| request, response | text, null | Masked JSON, 4 KB at most; the answer is a summary, never rows |
| created\_at | timestamp | Never updated or deleted. Indexes: `created_at`, `(system, created_at)` |

### sync\_runs: background jobs

| Column | Type | Note |
| --- | --- | --- |
| id | bigint, PK |  |
| type | varchar(40) | erp\_check, erp\_recheck, shopify\_customers, shopify\_usage, sheet\_import, sheet\_write |
| status | enum: running, done, failed |  |
| started\_at, finished\_at | timestamps |  |
| counts | json, null | e.g. rows read, created, skipped |
| error | text, null |  |

### settings: values admins change without code

| Column | Type | Note |
| --- | --- | --- |
| key | varchar(60), PK | e.g. auto\_approve\_limit, store\_url |
| value | json |  |
| updated\_by | FK users, null |  |
| updated\_at | timestamp |  |

Laravel’s own tables (sessions, jobs, failed\_jobs, notifications, cache) come with the framework.

## Import mapping from the Google Sheet

About 6,600 rows since November 2024 import as requests with `source = import`; approved rows also make a voucher. The import must be safe to re-run: it matches on `ticket_no` and updates instead of duplicating.

| Sheet column | Goes to | Rule |
| --- | --- | --- |
| submission\_date | voucher\_requests.created\_at | in GMT; kept in Manila time |
| endorsement\_date | voucher\_requests.endorsed\_at |  |
| account\_specialist | endorsed\_by, account\_specialist\_id | Matched to users by email; unknown emails create an inactive user |
| name, email, customer\_ID | customers | Matched on email; `customer_ID` saved as text |
| ticket\_number | ticket\_no | The re-run key |
| google\_forms\_id | legacy\_form\_id |  |
| type\_of\_concern | issue\_type\_id | Matched by name, e.g. RETURNED BREAKAGES → returned\_breakages |
| order\_reference | shopify\_order\_name |  |
| si\_number | dr\_no |  |
| si\_date | dr\_date |  |
| checker\_status | stage | Endorse → endorsed (then raised by approval\_status) |
| qty, unit, total\_egg\_in\_pcs | pcs\_claimed | Uses `total_egg_in_pcs`, so units other than PC still give pieces |
| images | request\_photos | `source = drive`, one row per DocId |
| approval\_status, approver\_email, approval\_date | stage, approved\_by, approved\_at | Approved → issued when a code exists |
| approved\_amount | amount\_approved, vouchers.amount |  |
| voucher\_code | vouchers.code |  |
| discount\_codeID, discount\_created\_at | vouchers.shopify\_discount\_id, issued\_at |  |
| remarks, rtm\_remarks, concern\_details | remarks, request\_events | Kept as one “imported” event so nothing is lost |
| account\_details, activation\_date, priceruleID, auto\_voucher\_apply, auto\_approved, auto\_approved\_at, sync\_status, last\_sync\_check | request\_events.meta | Old Apps Script fields; kept for tracing, not used by the new system |

After the import, one background job asks Shopify for each imported code’s usage, so old vouchers show used or unused from day one.

**Data checks the import must report, not guess:** a DR that appears on two rows, an email not found in Shopify, an amount that does not match pieces × price per egg, and a `si_number` missing from the ERP.

## Questions to answer before Phase 2

1. **BOS API:** answered 2026-12-23 (slice 34c): the remittance API, `docs/rules.md`, Orders, Deliveries.
2. **Which SKU broke?** When a DR has several SKUs, does the customer say which item, or does staff split the pieces? This decides whether the claim form asks for the item.
3. **Account specialist:** is each customer assigned to one fixed AS? If yes, `customers.account_specialist_id` fills it automatically.
4. **RA:** are the ERP’s `dr_ret_*` columns the RA (returns encoded at the warehouse)? If yes, “auto-create from RA” means: a DR with `dr_ret_pcs > 0` and no request yet.
5. **All the values in use:** the distinct values of `type_of_concern`, `checker_status`, `approval_status` and `unit` across the 6,600 rows, so the import maps every one.
6. **Customer sign-in:** answered 2026-12-22 (`docs/rules.md`, Roles): the same email + password or Google as staff, for customers with a Shopify ID.
7. **Roles:** any staff role besides admin, account specialist and logistics, such as finance or a read-only viewer?

Settled: amounts are computed per piece; one DR belongs to one customer; one Shopify order can have several DRs, found through the BOS API by CRS number for now; customer BOS codes start empty and are mapped later, first from the old sheet.

# Phase 2: process flow

*Diagram: Matching claims under the limit skip straight to approval (Request flow · 3 people, 4 automatic steps)*

Every claim passes the same automatic ERP check; only claims that do not match, or are over the limit, need the AS and Logistics. RA requests enter at the AS and skip Logistics.

## Stages: who moves a request, and what runs on its own

A request moves through 5 working stages and ends issued, covered or rejected. People make the decisions; the system does every lookup, calculation, code and email.

| Stage (shown as) | Who acts | Can move to | Runs on its own |
| --- | --- | --- | --- |
| filed (To verify) | Account specialist | returned, endorsed; approved for RA requests | On entry: order → DRs from BOS, ERP lines and amount, customer-code check, one-open-request-per-DR check |
| returned (Needs a fix) | Customer | filed | Email to the customer with the AS’s remarks |
| endorsed (Logistics) | Logistics | approved; back to filed with remarks | Logistics is notified |
| approved | System | issued | Shopify code created; retried if Shopify fails |
| issued (Ready) | Customer, at checkout | none; the voucher becomes used | Code emailed; usage checked every hour |
| covered | Nobody | none | Closed because another request on the same DR was chosen |
| rejected | Admin | filed (reopened by an admin) | Only for spam or a DR that is not the customer’s, and only before approval; the customer is emailed |

**Auto-approval:** the system approves a claim that matches BOS by itself, right after the ERP check; the conditions are in `docs/rules.md`, Requests. Anything else takes the normal path, still marked “Auto validated” when the pieces matched, so the AS and Logistics only need to look.

**Rules the code enforces:** the person who endorses cannot approve; RA requests skip Logistics (the AS approves alone); every move writes a `request_events` row.

## Background jobs: seven Laravel jobs do the system’s work

Each job runs on Laravel’s queue or scheduler, writes a `sync_runs` row, and alerts the admins when it fails. All are safe to run twice.

| Job | When it runs | What it does | Writes |
| --- | --- | --- | --- |
| CheckDrInErp | Every minute for new or resent claims; waiting claims at the admin’s recheck times | Reads the DR’s BOS rows, compares returned pieces with the claim (rules: `docs/rules.md`, BOS) | `request_lines`, `pcs_erp`, `amount_computed`, `auto_validated`, `erp_status` |
| CreateShopifyVoucher | A request is approved | Checks Shopify for the DR’s code first, then creates it: fixed amount, this customer only, 1 use, combines with order discounts, no end date | `vouchers` (pending → active, or failed) |
| SendVoucherEmail | The code is active | Emails the code and amount to the customer | `vouchers.emailed_at` |
| SyncVoucherUsage | Every hour | Asks Shopify which active codes were used, and on which order | `vouchers.used_at`, `used_order_name` |
| SyncShopifyOrders | Wakes every 15 minutes; runs once `orders_sync_minutes` have passed (default 60), never while `orders_sync_on` is off | Reads the Shopify orders changed since the last run (a first run: 60 days back), then fills older orders newest first back to `orders_history_months` or every order (`orders_history_all`); every 15 minutes until the fill is done (slice 34h). Only reads | `orders`, `shopify_orders_since`, `shopify_orders_backfill` |
| SyncOrderDrs | Every hour, and Run now; never while `drs_sync_on` is off or the API is not configured | Asks the BOS remittance API for the DRs of shipped orders (25 a call, 200 a run), then `net_delivered` for their dates and value (rules: `docs/rules.md`, Orders). Only reads | `order_drs`, `orders.delivered_on`, `last_delivered_on`, `drs_complete`, `drs_checked_at` |
| CoverRaRequests | Every minute | Closes an RA request or a claim that the other one covers (replaces ScanErpReturns: RA posts its own requests, `docs/rules.md`, RA) | `voucher_requests` (`stage`, `covered_by_id`) |
| RefreshShopifyCustomers | Every night | Adds new Shopify customers and updates names and emails | `customers` |
| RunJobNow | When an admin presses Run now on Settings, Background jobs (queued; `queue:work` runs it) | Runs one of SyncVoucherUsage, RefreshShopifyCustomers, SyncItems, SyncSheetRequests, SyncShopifyOrders, SyncOrderDrs once | what the wrapped job writes |
| TestConnection | When an admin presses Test on Settings, Connections (queued; `queue:work` runs it) | One harmless read of Shopify (shop name), BOS (`select 1`) or the BOS remittance API (one order that does not exist) | `sync_runs` (`test_shopify`, `test_erp`, `test_bos_api`) |
| SyncItems | Every night (02:30), and when an admin presses Sync from BOS (queued; `queue:work` runs it) | Copies the BOS item master (read only) | `items` |

Because the voucher code comes from the DR (`MAD004902`), a retry can never create a second code: the job finds the first one and carries on.

## Special cases: what happens when the normal path breaks

| Case | What Vouchify does |
| --- | --- |
| A DR already has a voucher | Filing is blocked: “This DR already has a voucher.” The unique index on `vouchers.dr_no` backs this up |
| Another request holds the delivery | Filing is blocked: “Already filed, see RTV-…” (staff) or “This delivery was already filed” (customers) |
| A customer files a DR that is not on their own orders | Accepted, but it holds nothing until the AS endorses it; the AS sees a warning (`docs/rules.md`, Who holds a delivery) |
| An RA request is open and the customer files the same DR, same pieces | The customer’s request is auto-validated; the RA request closes as covered by it |
| Same, but different pieces | Both stay open on one DR; the AS picks the right one, and the other closes as covered by it |
| The customer has no BOS code yet | The request is accepted and flagged “Customer code not mapped”; it cannot be auto-approved |
| The DR’s `dr_cust_no` is not one of the customer’s codes | The request is accepted and flagged `mismatch` (BOS is read by a job, so filing cannot be blocked); it cannot be auto-approved |
| The BOS API or the ERP has no data for the order yet | The request stays filed as `no_data`; the job rechecks at the admin’s recheck times, and the AS can still continue by hand |
| Shopify refuses or times out | The voucher is marked failed with the error, the request stays approved, the job retries, and admins see it on the dashboard |
| A returned request is never fixed | After 14 days the customer gets a reminder; the request stays returned until they act or an admin rejects it |

The 14-day reminder is a suggested default, kept as a setting.
