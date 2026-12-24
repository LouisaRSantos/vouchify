# Vouchify QA report: end to end, security and stress

2026-12-24 · branch `dev` at `96fec11` · no app code changed

**Update, same day:** all 32 findings are closed (30 here, 2 found by the re-check) and the re-check is done. Sections 1 to 8 are the first pass, as written. The result now is in section 9.

## 1. Is it ready to launch?

**Not yet.** Customer data isolation, sign-in basics and the review steps hold up well. But two critical defects can
approve a request a person just rejected, and can stop vouchers being made for everyone, with nothing on screen to say
so. Five high-severity paths let one delivery be claimed twice or rewritten. Fix items 1 to 6 of the fix plan (section 8)
and re-run `tests/Qa`. After that I would be comfortable with a soft launch with daily checks of the voucher queue.

**Top risks, in order**

1. **QA-02 (Critical).** The BOS auto-approval can overwrite a reject or return that a person made while the job was running. The voucher is then created and emailed automatically.
2. **QA-01 (Critical).** Ten approvals that can never get a voucher block the voucher job for every later approval. Settings still shows the job as "done".
3. **QA-03, QA-04, QA-05 (High).** The same delivery can be approved twice: a DR that already has an old-sheet or RA voucher, or the same DR typed with fewer zeros. The loser of each pair feeds risk 2.
4. **QA-06 (High).** Staff can "return" an RA request to the customer, who can then rewrite it (6 pcs became 60, with another DR).
5. **QA-07 (High).** A customer can file any DR. Whoever files first locks the real owner out for good, even when staff try to file it for them.
6. **QA-08 (High).** Sign-in has no per-IP limit, so one machine can try a password on every account. Response time also reveals which emails exist.
7. **QA-14 (Medium, grows to High).** The staff Vouchers, Dashboard, Audit logs and Requests screens slow down as data grows. At about 5× today's data they take 1 to 6 s.

## 2. What was tested, and how

**Safety.** Everything ran against a separate sandbox:

- **Databases:** MySQL `vouchify_qa`, plus mock BOS `qa_bos` and mock BVAP `qa_bvap`, all on local XAMPP.
- **Storage:** its own `storage/` folder in the scratchpad, and its own app key.
- **Mocks:** Shopify was a stateful fake (`Http::fake` with `preventStrayRequests`), mail went to the sandbox log, and Google was blanked.
- **Network:** all outbound HTTPS went to a dead proxy. Before any test I checked that HTTPS to the internet failed.
- **Live config:** I did not read `.env`. No config pointed anywhere live once the overrides were in place.
- **Your real files:** your `storage/` was untouched (cache 22 files, sessions 3, `budget.log` 787 lines, the same before and after). Your server on 8765 was not touched. Mine ran on 8771 to 8775 and are stopped.

**Data.**

- **Launch volume:** 2,002 customers, 9,966 requests (6,600 imported, 3,000 customer, 300 RA), 7,705 vouchers, 26k events, 1,852 orders, 30k API logs and 15k audit rows. This mirrors the numbers in the docs: 1,961 Shopify customers, about 6.6k sheet rows and 699 items.
- **Stress volume:** the same data grown 5× (section 6).

**What ran.**

| Area | How | Count |
| --- | --- | --- |
| Existing suite | `php artisan test` with live endpoints blanked | 756 passed |
| Access matrix | every GET route as guest, Admin, AS, Logistics and Customer; status, queries, ms | 345 calls |
| Flows between roles | real HTTP and real job runs with fake Shopify | 48 checks |
| Simultaneous actions | 4 separate server processes, same DB and sessions | 5 checks |
| Security | outsider and each role, OWASP-style | 45 checks |
| Browser | headless Edge, desktop 1366 px and phone 390 px, each role; console errors, sideways scroll, planted XSS, screenshots | 78 page loads |
| Outages | Shopify 500 and timeout, mail server down, BOS down | 5 checks |
| Stress | latency at 1× and 5× data; 1 to 64 simultaneous users | 2 benchmark runs, 6 load steps |
| Repeatable tests | `tests/Qa/QaFindingsTest.php` (PHPUnit, SQLite, Shopify faked) | 11 fail (one per confirmed bug), 6 pass |

`tests/Qa` was outside the suites in `phpunit.xml` until every finding it tests was fixed (2026-12-24); it is now part of `php artisan test`.
Each failing test describes the correct behaviour and passes once its bug is fixed. The HTTP harness, scripts and
screenshots are in the session scratchpad (`qa/`). Say if you want them moved into the repo.

## 3. Results by role

PASS and FAIL mean the item was run. NOT TESTED gives the reason.

### Customer

| Item | Result | Evidence |
| --- | --- | --- |
| Sign in, case-insensitive email; no Shopify ID or inactive is refused | PASS | S18, P6 |
| File a request with a photo (3 queries) | PASS | F1.1, F1.2 |
| Double-click Send from 4 servers at once: one request | PASS | R1 |
| Extra fields (`customer_id`, `stage`, `amount_approved`, `source`) ignored | PASS | S12 |
| Inactive AS or non-AS as account specialist refused | PASS | S13 |
| See another customer's request, history, photos or file | PASS (404 or empty) | S10 |
| Add or remove another customer's photos, or fix their request | PASS (refused) | S11 |
| Another customer's order DRs | PASS (empty list) | S16 |
| Fix and resend: ticket kept, a second fix refused | PASS | F4.3 to F4.5 |
| Voucher shown after approval; JSON has no BOS, ERP, code or staff-note keys | PASS | F1.8, F1.9 |
| Emails never say BOS or ERP | PASS | sandbox mail log |
| 8 uploads at once never exceed the 6-file limit | PASS | R3 |
| PHP, SVG, HTML and oversize uploads refused; polyglot stored under a random name | PASS | S34 to S36 |
| File a DR that already has a voucher | **FAIL** (accepted) | F9.1, QA-03 |
| File the same DR with fewer leading zeros | **FAIL** (accepted) | F8.1, QA-04 |
| File another customer's DR, locking the owner out | **FAIL** | F10.1 to F10.3, QA-07 |
| Rewrite an RA request after staff "returned" it | **FAIL** (6 to 60 pcs) | F13, QA-06 |
| Non-tester switches the customer preview on | PASS (403) | S15 |
| Pages on phone and desktop: no sideways scroll, no console errors, planted XSS inert | PASS | UI run |
| Data on screen under 1 s | **FAIL** on 4 of 16 loads (Requests list desktop 1.4 s, Fix 1.3 to 1.4 s) | UI run, section 6 |
| Customer preview as the tester; crack reveal; PWA install | NOT TESTED | time; only the refusal was tested |
| iPhone Safari | NOT TESTED | only Chromium is available on this machine |

### Account Specialist (AS)

| Item | Result | Evidence |
| --- | --- | --- |
| Endorse, return with remarks; return without remarks refused | PASS | F1.4, F4.1, F4.2 |
| Cannot reject (no `requests.close`) | PASS | F5.1 |
| Another AS's request: view, history, photos, act, upload, search | PASS (hidden or refused) | S19, S20 |
| Cannot reach settings, users, roles, codes or job runs | PASS (403) | S26 |
| RA request cannot be endorsed | PASS | F6.3 |
| Approve an RA request alone, for any amount up to ₱9,999,999,999.99 | **FAIL / question** | F6.5, QA-13 |
| Approve an unassigned RA request (any AS can) | Question | F6.6 |
| Return an RA request to the customer | **FAIL** | F6.8, QA-06 |
| File for a customer with a Logistics user, or nobody, as the AS | **FAIL** (accepted) | S24, S25, QA-10 |
| AS files for another AS, then cannot see the request | Question | S23 |
| Look up any customer's name, email and store code in the filing picker | Note (by design) | S22 |
| Switched off mid-session: signed out on the next call | PASS | P1 |
| Permission revoked: takes effect on the next request | PASS | P2 |

### Logistics

| Item | Result | Evidence |
| --- | --- | --- |
| Approve with an amount; send back | PASS | F1.5, R2 |
| Approve, send back and reject at the same moment: one wins, one event | PASS | R2 |
| Bad amounts (`-5`, `0`, `1e3`, `12.345`, `0x10`, `NaN`, too big) refused | PASS | S28 |
| Cannot file; no admin APIs | PASS | S26, S27 |
| Approve an RA request straight from filed, skipping its AS | **Question** (it works) | F6.4, QA-12 |
| Approve a claim while the RA request on the same DR is approved | **FAIL** | F7.3, F7.5, QA-05 |

### Admin

| Item | Result | Evidence |
| --- | --- | --- |
| The endorser cannot approve | PASS | F3.1 |
| Two approvals at once: one 200, one 409, one event | PASS | F3.2, F3.3 |
| Reject, the DR stays used, reopen | PASS | F5.2 to F5.4 |
| An approved request cannot be rejected | PASS | F5.5 |
| Cannot demote or switch off self; cannot strip Admin of users or roles edit | PASS | P3 |
| Bad settings values refused (8 cases) | PASS | P4 |
| Fix and approve an imported request | **FAIL** (it never gets a voucher) | F12, QA-09 |
| Issue types and Return reasons pages | **FAIL** (console error on every load) | QA-21 |
| Every screen on desktop and phone, no sideways scroll | PASS | UI run |
| Google sign-in, invite email, forgot-password code end to end | NOT TESTED | needs Google or mail; only the responses were checked (S5, S7) |

### Outsider and RA app

| Item | Result | Evidence |
| --- | --- | --- |
| CSRF token required | PASS (419) | S1 |
| 5 wrong tries on one account, then 429 | PASS | S3 |
| One IP sprays 20 accounts | **FAIL** (never throttled) | S2, QA-08 |
| Sign-in time reveals whether an email exists | **FAIL** (about 1.2 s known, 0.5 s unknown) | S4, QA-08 |
| Forgot password answers the same for known and unknown emails | PASS | S5 |
| Made-up invite token | PASS (410) | S7 |
| Junk query parameters, SQL-like input | PASS (no 500) | S29 |
| Debug off: errors carry no trace or path | PASS | S9 |
| Anti-framing, CSP and HSTS headers | **FAIL** (none) | S8, QA-20 |
| RA: wrong or no key 401; repeat is idempotent | PASS | S6, F6.2 |
| RA `account_specialist_email` of a Logistics user is assigned | **FAIL** | F6.7, QA-11 |

### Background jobs and connected systems

| Item | Result | Evidence |
| --- | --- | --- |
| BOS check: `no_match`, `mismatch` held; confirmed match auto-approved | PASS | F1.3, F2.1 to F2.3 |
| Three voucher runs at once: one Shopify create | PASS | R5 |
| Shopify 500 or timeout: failed with reason, retried, recovers | PASS | O1, O2 |
| After 5 failures: waits for staff; customer sees "Approved" for ever | Known gap, risk at launch | O3, QA-18 |
| Mail server down: kept with its error for retry | PASS | O4 |
| BOS down: run marked failed, no secrets in the error | PASS | O5 |
| Cover job: same pieces covers the RA request | PASS | F7.2 |
| Approvals that can never get a voucher | **FAIL** (blocks the queue, silent) | F11, QA-01 |
| Reject made during the BOS read | **FAIL** (becomes approved) | `qa02` test, QA-02 |
| Sheet sync, orders sync, order DRs, customer refresh, items sync, Drive photos | NOT TESTED | need Google or Shopify read paths; the existing suite covers them with fakes |

## 4. Findings, Critical to Low

Each finding gives the evidence ID or test name.

### Confirmed bugs

**QA-01 · Critical · Unvoucherable approvals block every later voucher, silently**
- **Steps:**
  1. Approve 10 requests whose DR already has a voucher (QA-03, QA-04, QA-05 or QA-09 all make these).
  2. Approve a normal claim.
  3. Run `CreateShopifyVoucher` three times.
- **Expected:** the normal claim is issued. The 10 are marked failed with a `code_failed` event, and the run shows as failed.
- **Actual:** the normal claim stays Approved with no voucher. The job picks the same 10 oldest every run: `Voucher::create` hits the unique `dr_no` or `code`, and `failed()` returns early because there is no voucher id. No event is written. `sync_runs` says `done` with `{"failed":10}`, so Settings shows OK.
- **Evidence:** F11.1 (16 stuck after the run; normal claim "approved/no voucher"), F11.2, test `qa01_*` (2 tests).
- **Fix:**
  - When the insert fails on a unique key, write one `code_failed` event and leave the request out of later runs. For example, add `whereNotExists` on `vouchers.dr_no` and on `code` to the work query.
  - Mark the run `failed` when anything failed.
  - Then remove the causes (QA-03, QA-04, QA-05, QA-09).

**QA-02 · Critical · BOS auto-approve overwrites a person's action made during the run**
- **Steps:** a claim matches BOS with a confirmed code. While `CheckDrInErp` reads BOS, an admin rejects it (or an AS returns or endorses it).
- **Expected:** it stays rejected.
- **Actual:** it becomes `approved` with the BOS amount. The voucher is then created and emailed. The update in `CheckDrInErp::check` is `whereKey($id)` only, with no stage guard. The window is the BOS read (about 1.3 s over the network) plus the writes for earlier claims in the chunk (up to 200).
- **Evidence:** test `qa02_auto_approve_does_not_overwrite_a_reject_made_during_the_bos_read` (expected `rejected`, got `approved`).
- **Fix:** add `where('stage','filed')->whereNull('endorsed_by')` (and `erp_status` as read) to that update. Write the events only when it changed a row. This costs no extra query.

**QA-03 · High · A DR that already has a voucher can be filed and approved again**
- **Steps:** a customer files the DR of an old-sheet request that already has an active code. The AS endorses and Logistics approves.
- **Expected:** refused at filing ("This DR already has a voucher", as in the phase 1 doc's Special cases).
- **Actual:** 201, approve 200, then stuck in Approved for ever (and it feeds QA-01). `customer_dr` is empty on imported and RA requests, so the unique index does not catch it.
- **Evidence:** F9.1, F9.2, test `qa03`.
- **Fix:** add `and not exists (select 1 from vouchers where dr_no = ?)` to the filing `INSERT ... SELECT`, and to the staff filing and both fix routes. No extra query.

**QA-04 · High · The same DR with other zero padding is a second claim**
- **Steps:** file `QAFJBDR0000260454` on CRS42001, then `QAFJBDR0000260454` with 3 fewer zeros on CRS42002.
- **Expected:** "already filed". Both give voucher code `QAFJ260454`.
- **Actual:** both are 201 (tickets `RTV-42001-260454` and `RTV-42002-260454`). Both were approved: the first was issued, the second stuck in Approved.
- **Evidence:** F8.1, F8.3, test `qa04`. Lower case and spaces are handled correctly (F8.2).
- **Fix:** keep a canonical DR (letters, then the number without leading zeros, or simply the voucher code) in a unique column and use it for `customer_dr`.

**QA-05 · High · A claim can be approved while the RA request on its DR is already approved**
- **Steps:** RA sends 6 pcs and the customer files 9 pcs on the same DR. The AS approves the RA request. The AS endorses the claim and Logistics approves it.
- **Expected:** the second approval is refused, or the cover job closes it.
- **Actual:** both are approved. The cover job does nothing when neither side is open. One voucher is made, and the other request is stuck in Approved with no event.
- **Evidence:** F7.3, F7.5 (`9923:issued 9924:approved, code_failed=0`), test `qa05`.
- **Fix:** add `not exists (another request on the same dr_no in approved, issued, used)` to the approve guard. No extra query. Also handle "both approved" in `CoverRaRequests`.

**QA-06 · High · An RA request can be "returned" to the customer, who can then rewrite it**
- **Steps:** an AS or admin returns an RA request. The customer opens it and posts a fix with 60 pcs and another DR.
- **Expected:** an RA request is never returned to the customer, since the customer did not file it.
- **Actual:** the return is 200 and the customer is emailed "returned". The customer sees the request, and their fix is 200. The row now reads `ra pcs=60 dr=<new DR> customer_dr=<new DR>`. It then goes to its AS, who approves alone.
- **Evidence:** F13, F6.8, test `qa06`.
- **Fix:** add `source <> 'ra'` to the `return` action, and the same to the customer fix (and the staff fix, if RA should not be fixable).

**QA-07 · High · DR squatting: one customer can lock another out of their delivery**
- **Steps:** customer A files customer B's DR (any typed DR is accepted). B then files it.
- **Expected:** B can claim their own delivery.
- **Actual:**
  - B gets "This delivery was already filed... ask your account specialist."
  - After A's request is rejected, B is still refused, because a reject keeps the DR used.
  - Staff filing for B is refused too ("Already filed, see RTV-...").
  - The only way back is reopen, then return, then a staff fix that changes the customer.
  - The BOS check marks A's claim `mismatch`, but nothing blocks it.
- **Evidence:** F10.1 to F10.3.
- **Fix (needs your decision, Q1):** accept a customer's DR only if it is in `order_drs` for one of their own orders, or when BOS is unknown yet. Alternatively, add a "reassign to the right customer" action for staff.

**QA-08 · High · Sign-in: no per-IP limit, and timing reveals accounts**
- **Steps:**
  1. From one IP, try `Winter2026!` on 20 different emails.
  2. Time a wrong password for a real email against an unknown email.
- **Expected:** a 429 after a sensible number of tries. The same time for both emails.
- **Actual:**
  - All 20 tries got 422; the limiter key is email plus IP only.
  - A real email takes a median of 1,224 ms; an unknown one 486 ms (bcrypt runs only for real accounts).
- **Evidence:** S2, S4, test `qa09`.
- **Fix:** add a per-IP limiter (for example 20 a minute) beside the per-email one. For an unknown email, run a dummy `Hash::check`, so both paths cost the same. (Measured later: the dummy check alone is not enough; Laravel's 200 ms padding has to go too, and an account with no password needs the dummy check as well.)

**QA-09 · Medium · An imported request can be fixed and approved, but never gets a voucher**
- **Steps:** an imported request at Returned ("Return To Maker"): staff Fix and resend, the AS endorses, Logistics approves.
- **Expected:** refused, or a voucher is made.
- **Actual:** `approved/import/pending` for ever. Both `CheckDrInErp` and `CreateShopifyVoucher` skip `source = import`, and it feeds QA-01's backlog.
- **Evidence:** F12.1, F12.2, test `qa07`.
- **Fix:** refuse Fix on `source = import` (Q5).

**QA-10 · Medium · Staff filing accepts any person, or nobody, as the account specialist**
- **Steps:**
  1. An AS files for a customer with `account_specialist_id` set to a Logistics user's id.
  2. The AS files again with it set to null.
- **Expected:** "Choose your account specialist from the list", as on customer filing.
- **Actual:** both are 201. The first is assigned to Logistics. The second is unassigned, so no AS ever sees it (only Admin and Logistics do).
- **Evidence:** S24, S25, test `qa08`.
- **Fix:** reuse `MyFileController::ENDORSER` in `RequestController::store` and `RequestFixController`.

**QA-11 · Medium · RA assigns any active person as the AS**
- **Actual:** `account_specialist_email` of a Logistics user is assigned (`assigned=3`).
- **Evidence:** F6.7.
- **Fix:** in the `INSERT ... SELECT`, join the `requests.endorse` permission, as `ENDORSER` does.

**QA-12 · Medium (question) · Logistics can approve an RA request straight from Filed**
- **Actual:** Logistics' approve with `from: filed` on an RA request is 200, so its AS is skipped.
- **Evidence:** F6.4.
- **Why it is here:** it follows from permissions. `rules.md` says the AS approves an RA request alone. See Q2.

**QA-14 · Medium · Staff modules slow down as data grows; Audit logs is over budget at launch**
- **Actual:** see section 6. Audit logs is 221 ms at 1×. At 5×, Dashboard, Vouchers and Audit logs are 1.1 to 1.5 s server time and API logs is about 0.7 s. Every route stays at 3 queries or fewer.
- **Fix:** indexes and query reshapes per section 6, "Why it slows".

**QA-15 · Medium · Module on screen takes 1 s or more; sign-in takes 1.0 to 1.25 s**
- **Actual:**
  - Half of the staff page loads took 1 s or more at launch volume (section 6).
  - A correct sign-in took 1,004 to 1,246 ms of server time against the 600 ms allowance (S38, S39).
- **Note:** measured on single-threaded local servers. Re-measure on staging before acting.

**QA-13 · Medium · No limit on hand-typed amounts or pieces**
- **Actual:**
  - One AS alone approved an RA request for ₱9,999,999,999.99 (F6.5).
  - Any AS can approve an unassigned RA request alone (F6.6).
  - Logistics may type any amount on a claim.
  - A customer may claim 100,000 pcs (S32).
- **Fix:** your decision (Q3). For example, cap a manual amount at a multiple of the BOS amount, or require a second person above a setting.

**QA-20 · Low · No anti-clickjacking or other security headers**
- **Actual:** no `X-Frame-Options`, CSP `frame-ancestors`, `Strict-Transport-Security` or `Referrer-Policy`.
- **Evidence:** S8, test `qa10`.
- **Fix:** a small middleware with `X-Frame-Options: DENY`, `Referrer-Policy: same-origin`, and HSTS on production.

**QA-21 · Low · Console error on Issue types and Return reasons**
- **Actual:** every load logs `Alpine Expression Error: Cannot read properties of null (reading 'name')` for `form.name` on `input#ref-name` (4 of 4 loads, desktop and phone). The page still works.
- **Fix:** wrap the drawer input in `x-if`, or bind with `form?.name`.

**QA-22 · Low · Long unbroken names clip on the phone's request header**
- **Actual:** a customer name with no spaces runs off the right edge (screenshot `as-phone-_requests_9973.png`).
- **Fix:** `overflow-wrap: anywhere` on the title. This changes the look, so it needs your OK.

**QA-30 · Low · Big totals and counts run into each other on the phone** (found after this report, while fixing QA-14)
- **Actual:** on a phone (390 px) the three totals of the Vouchers page overlap from seven digits on (₱3,888,645.30 runs about 20 px into the next one, and
  that is today's real total). The chips of API logs overlap once the counts have four digits. The desktop is fine.
- **Fix:** a smaller number, or totals without centavos on the phone, and chips that scroll sideways as in Audit logs. Needs your OK on the look.

**QA-23 · Low · DR accepts any characters**
- **Actual:** `<img src=x onerror=alert(1)>12` was saved as a DR (S33). The only rule is "ends in digits". It is shown safely (no XSS anywhere, UI run), but junk reaches BOS and voucher-code logic.
- **Fix:** `regex:/^[A-Za-z0-9 ]+$/`.

**QA-24 · Low · Delivery dates years in the past are accepted**
- **Actual:** 1999-01-01 was accepted (S31). Question Q7.

**QA-29 · Critical · A look-alike email takes over an account** (found after this report, while planning QA-08)
- **Steps:** on Forgot password (staff) or Set up your account (customers), type `as4@qâ.test`, an accented look-alike of the real `as4@qa.test`. Use the code that is mailed.
- **Expected:** no such account, no mail.
- **Actual:** MySQL compares emails without accents, so the look-alike finds the real account. The code goes to the address typed, and the reset sets the real account's password. Needs a look-alike domain that can receive mail. Google sign-in looks emails up the same way (read in code, not run).
- **Evidence:** run on the sandbox for one staff and one customer account, mail captured in memory, CSRF check off in the script.
- **Fix:** refuse an email that is not plain ASCII on every public form and from Google.

**QA-31 · Low · A hand-edited address gives a server error on the lists** (found by the re-check, fixed 2026-12-24)
- **Steps:** signed in, open `/api/requests?q[]=1` (the search sent as a list, not as text).
- **Expected:** the list, or a clear refusal.
- **Actual:** 500, "Array to string conversion". Same on 13 addresses: `/api/requests` (also `stage`), `/api/requests/find`, `/api/requests/customers`, `/api/vouchers` (also `sort`), `/api/vouchers/customers`, `/api/items` (also `sort`), `/api/ras`, `/api/customers`, `/api/logs` (also `kind`, `who`), `/api/api-logs`, `/api/my/requests`, `/api/my/orders`, `/api/my/vouchers`.
- **Impact:** only a signed-in person who edits the address sees it. No screen sends this. Nothing leaks: with live settings the answer is only "Server Error".
- **Fix:** a value sent as a list is ignored, in one shared place (`PlainQuery`; test `qa31`, on every list address).

**QA-32 · Low · The customer's File a request page has no title on the phone** (found by the re-check, missed by the first pass, fixed 2026-12-24)
- **Actual:** the top bar shows only the bell and the avatar. Staff see "File a request" there.
- **Cause:** the bar looks the title up in the person's menu, and File is not in the customer's menu (it is the egg button).
- **Fix:** the bar now says "File a request" there (`shell.js`). Home keeps the logo.

### Suspicions (seen in code or numbers, not proven at runtime)

- **QA-16 · Usage sync lags behind.** The job checks 500 codes an hour. The sandbox at launch volume has 4,867 active codes, so each code is rechecked about every 10 hours. A used code can show as Ready, and the Home wallet overstates, for that long. This grows with every voucher. Suggest more per run, or checking recently issued codes first.
- **QA-17 · Emails can be lost quietly.** 10 emails a minute: in F1 a voucher email waited behind 65 others (about 7 minutes). Events older than 2 days are never mailed, so a mail outage longer than 2 days drops customer emails with no alert.
- **QA-18 · A voucher that failed 5 times waits for staff.** The customer sees "Approved" indefinitely (O3). You accepted this gap ("no alert, no retry button"), but at launch nobody will notice it. A Dashboard count of failed vouchers would close it.
- **QA-19 · Adopting an existing code checks nothing.** When `findCode` finds a code of the same name, the job adopts it without checking that code's customer, amount or usage. An old code for the same DR that belongs to another customer, or is already used, would be emailed as this customer's voucher. Seen in `CreateShopifyVoucher::handle` and `Shopify::findCode`; not run against a fake with a mismatched code.
- **QA-25 · Session cookie flag unconfirmed.** The session cookie has no `secure` flag in this config. Production depends on `SESSION_SECURE_COOKIE`, which I could not check (`.env`). See Q9.
- **QA-26 · Files land before the permission check.** A proof file is written to disk before the permission check, then deleted on refusal. Staff uploads have no rate limit. Low risk.
- **QA-27 · Tests could reach the live store.** `phpunit.xml` does not blank `SHOPIFY_*`, `AZURE_*` or `GOOGLE_*`, and `TestCase` has no global `Http::preventStrayRequests()`. A future test that forgets `Http::fake` would call the live store with the real credentials from `.env`. Fix: add both. This is test setup, not app code.
- **QA-28 · Old approvals may clutter the Dashboard.** Imported requests left at Approved with no code (5% of the seeded import, as the sheet's "approved, no code" rows) never move. The Dashboard's "waited longest" list includes the `approved` stage, so they may sit there for ever. Not checked on screen.

## 5. Gaps, UX problems, improvement ideas

**Contradictions and unfinished items in the docs** (please say which version is right):

- **Already-vouchered DR.** The phase 1 doc's Special cases say "A DR already has a voucher: filing is blocked". It is not built (QA-03).
- **RA and claim on the same DR, same pieces.** The phase 1 doc says "the customer's request is auto-validated". `rules.md`, Covered says it is not.
- **Customer code mismatch.** The phase 1 doc says both "a DR whose `dr_cust_no` is not one of the customer's codes is blocked" (customer_bos_codes section) and "accepted and flagged `mismatch`" (Special cases). The code does the second.
- **Failure alerts.** The phase 1 doc's Shopify failure case says "admins see it on the dashboard", and its jobs section says each job "alerts the admins when it fails". Neither exists; `rules.md` records the dashboard gap as accepted.
- **Job name.** The phase 1 jobs table lists `SendVoucherEmail`; the job is `SendRequestEmails`.
- **Who approves RA.** `rules.md` says RA requests are approved by the AS alone. In code, anyone with `requests.approve` who can see the request (Logistics, Admin) can approve one from Filed (QA-12, Q2).
- **Sign-in budget.** `docs/optimization.md` allows 600 ms. I measured 1.0 to 1.25 s server time on this machine: the bcrypt check alone is 320 to 400 ms, plus the Laravel timebox and the rest of the request. Please re-measure on your normal setup.
- **Still open.** The Open items are not decided: AS per customer, the returned-request reminder, and the RA records question.

**UX.**

- A long name with no spaces clips on the phone (QA-22).
- On the customer phone Home, the install sheet covers the wallet right after sign-in, on every fresh session.
- An AS who files for another AS's customer loses the request from their own list.
- Nothing tells staff a voucher has failed for good (QA-18).

**Ideas.**

- A "Stuck" chip on the Dashboard: Approved with no voucher for more than 30 minutes. It would have exposed QA-01 at once.
- Canonical DR storage (QA-04).
- A per-IP sign-in limit (QA-08).
- Security headers (QA-20).
- Test-safety defaults (QA-27).
- Indexes and query reshapes for the four slow staff lists (section 6).

## 6. Stress and performance

**Choice of volumes.**

- **1× (launch):** today's real scale from the docs.
- **5×:** 49,966 requests, 38,903 vouchers, 146k events, 10k customers, 150k API logs and 75k audit rows. That is about 5 to 7 years at the old sheet's rate of about 5.5k claims a year, or 1 to 2 years if volume triples once customers file for themselves.
- **Users:** 1 to 64 simultaneous, non-stop clients (no think time). Staff loops are the real polling mix (pulse and bell), opening "Needs you" and a request. Customers open Home, Vouchers and Requests.

**Caveats.**

- The local MariaDB is 10.4 with a 16 MB InnoDB buffer pool (the XAMPP default).
- PHP's built-in server handles one request at a time, so 4 processes stood in for 4 PHP workers.
- Absolute numbers are pessimistic. The trend and the query shapes are the finding. Please re-measure on staging.

**Server time per endpoint** (median of 7, `Server-Timing`, warm; every route stayed at 3 queries or fewer):

| Endpoint | 1× | 5× |
| --- | ---: | ---: |
| Dashboard `GET /api/dashboard` | 101 ms | **1,299 ms** |
| Vouchers `GET /api/vouchers` (admin / AS / Logistics) | 159 / 101 / 149 | **1,143 / 1,548 / 1,359** |
| Vouchers by customer, customer picker | 156, 101 | **1,133, 721** |
| Audit logs `GET /api/logs` | **221** | **1,298** |
| API logs `GET /api/api-logs` | 77 | **696** |
| Requests list (admin / Logistics) | 126 / 122 | **460 / 588** |
| Find | 103 | **330** |
| Bell `GET /api/notifications` (admin / Logistics) | 88 / 85 | **327 / 291** |
| RA records | 100 | **310** |
| AS's own Requests list, pulse, `/api/me` | 60 to 84 | 71 to 134 |
| Every customer endpoint | 57 to 80 | 62 to 89 |

**Module on screen** (headless Edge, navigation start to the last `/api/` answer, launch volume):

- The median is 1.0 s and p90 is 1.5 s. 36 of 72 loads took 1 s or more.
- Over 1 s on both phone and desktop:
  - Admin: Home (Dashboard), Requests, a request, Audit logs.
  - AS: Home, a request, Fix.
  - Logistics: Home, Requests, a request, Vouchers.
- Customer screens were 0.7 to 0.9 s, except the Requests list on desktop (1.4 s) and Fix (1.3 to 1.4 s).
- Part of this is the single-threaded local server running the page's 3 to 6 API calls one after another.
- At 5×, the admin Dashboard took 3.6 to 5.7 s warm: its three calls are 2.1 s, 2.3 s and 3.4 s.
- One cold first load of the admin Dashboard took 20.9 s and did not repeat.

**Why it slows** (captured SQL):

- **Vouchers:** the count and the page join vouchers, requests and customers, driven by a full scan of `customers`, then sort on `CASE status`. Both queries are about the same cost, so the list costs twice a full scan.
- **Dashboard:** the "20 waited longest" query runs a correlated `max(created_at)` over `request_events` for every open request.
- **Audit logs:** a `UNION` of `activity_logs` and `request_events` is aggregated and sorted on every call.
- **Requests (every):** `group by stage` over all requests, and MariaDB picks `customers` as the driving table for `order by id desc limit 10`.

**Breaking points.**

- **Data:**
  - Audit logs is over 200 ms already at launch volume.
  - By straight-line estimate, Vouchers and the Dashboard pass 200 ms at about 10k vouchers or 13k requests. That is roughly 30% more data than launch, so within the first months.
  - At 5×, five staff modules take over 1 s.
  - Customer screens do not degrade.
- **Users** (with 5× data):

  | Simultaneous users | Requests a second | p50 | p95 | Errors |
  | ---: | ---: | ---: | ---: | ---: |
  | 1 | 4.7 | 154 ms | 484 ms | 0 |
  | 4 | 23.4 | 83 ms | 415 ms | 0 |
  | 8 | 19.6 | 305 ms | **1,415 ms** | 0 |
  | 16 | 21.3 | 596 ms | 1,908 ms | 0 |
  | 32 | 21.4 | 1,442 ms | 2,674 ms | 0 |
  | 64 | 25.1 | 2,588 ms | 4,349 ms | 0 |

  - Capacity is about 21 to 25 requests a second on 4 workers. Past 8 non-stop users the wait grows in line with the queue. Nothing failed, and no request went over 3 queries.
  - Each open staff tab polls twice every 30 s, so 4 workers carry about 300 idle tabs. Realistic launch traffic (about 15 staff and a few dozen customers at once) is well inside this.
- **Duplicates:** none under simultaneous actions (R1 to R5). The duplicate risks are logical (QA-03, QA-04, QA-05), not races.

## 7. Cases I added beyond your examples

- **Reject during the BOS read:** a person rejects while the auto-approval job is mid-run (QA-02).
- **Queue blocking:** stuck approvals starving the voucher queue (QA-01).
- **Same DR, other padding:** one DR with other zero padding, so one voucher code but two claims (QA-04).
- **Old-sheet DR:** a DR already paid through the old sheet, filed again (QA-03).
- **RA rewritten:** an RA request returned to and rewritten by the customer (QA-06).
- **DR squatting:** one customer files another's DR, and even a reject does not free it (QA-07).
- **Imported dead end:** an imported request fixed into an approval that never ends (QA-09).
- **Password spraying** and **account discovery by timing** (QA-08).
- **Wrong AS:** staff filing with a Logistics user or nobody as the AS (QA-10); RA naming a Logistics user (QA-11).
- **Huge amounts:** ₱9,999,999,999.99 approved by one person (QA-13).
- **Simultaneous uploads:** 8 at once against the 6-file limit (R3).
- **Simultaneous fixes:** 3 at once by staff and the customer (R4).
- **Overlapping voucher runs:** 3 at once (R5).
- **Mid-session changes:** a person switched off mid-session (P1); a permission revoked mid-session (P2).
- **Admin lock-out:** attempts to demote self or strip Admin's edit rights (P3).
- **Planted XSS:** payloads in the customer name, notes, remarks, RA number, event note and a return reason, rendered on 78 page loads (none fired).
- **Hostile uploads:** PHP, SVG and HTML files, a JPEG-headed polyglot, `../` in the file name.
- **Outages:** Shopify 500, then timeout, then recovery; 5 failures in a row; mail server down; BOS database gone.
- **Production error pages:** errors with debug off (S9).

## 8. Questions for you, and the fix plan

**Questions**

1. **DR squatting (QA-07).** Should a customer be able to file only DRs that belong to their own orders (`order_drs`), with "Another DR" sent to the AS for a check? Or stay open, with a staff "reassign customer" action?
2. **RA approval (QA-12).** May Logistics or Admin approve an RA request directly from Filed, or only its AS?
3. **Amount limits (QA-13).** Should there be a cap or a second approver for hand-typed amounts (for example, over 2× the BOS amount, or over a peso setting)? And a maximum number of pieces a customer may claim?
4. **RA returns (QA-06).** Should an RA request ever be returned? I propose no: only endorse-free approve, or reject.
5. **Imported requests (QA-09, QA-28).** May an imported request be fixed or approved in Vouchify? What should happen to imported "approved, no code" requests: close them, or hide them from the Dashboard?
6. **Staff filing (QA-10).** Must staff always name an AS? Should an AS who files for another AS's customer keep sight of it?
7. **Old deliveries (QA-24).** How old may a delivery date be?
8. **Doc contradictions (section 5).** Which version is right for each?
9. **Production settings.** Please confirm:
   - `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true` and HTTPS.
   - The MySQL or MariaDB version and buffer pool size on InMotion.
   - How many PHP workers (entry processes) the plan allows.
10. **Sandbox clean-up.** Keep or drop the sandbox databases `vouchify_qa`, `qa_bos` and `qa_bvap`? Move the Node harness (`qa/*.mjs`) into the repo?
11. **QA tests.** Once fixed, should `tests/Qa` join the normal suite (add it to `phpunit.xml`)?

**Fix plan, in order** (each one a slice: plan, your OK, build; the `tests/Qa` test named turns green):

1. **QA-02:** guard the auto-approve update (`qa02`).
2. **QA-01:** voucher job: record and skip unvoucherable requests, failed run status, no starvation. Then clean up the stuck rows (`qa01` ×2).
3. **QA-03, QA-04, QA-05:** one delivery, one claim: refuse a vouchered DR at filing; canonical DR; approve guard on a sibling approval (`qa03`, `qa04`, `qa05`).
4. **QA-06:** no return or fix of RA requests (`qa06`, after Q4).
5. **QA-29:** plain-letter emails only (tests in `SignInTest`, `GoogleSignInTest`). Then **QA-08:** per-IP sign-in limit and equal timing (`qa09`).
6. **QA-07:** DR ownership check (after Q1).
7. **QA-09, QA-10, QA-11:** imported fix block, staff and RA AS checks (`qa07`, `qa08`).
8. **QA-13:** amount and piece limits (after Q3).
9. **QA-14, QA-15:** speed:
   - indexes and query reshapes for Vouchers, Dashboard, Audit logs, Requests (every) and the bell;
   - a re-measure of sign-in;
   - a re-measure of module load on staging.
10. **Low items:**
    - security headers (QA-20, test `qa10`);
    - the Issue types and Return reasons console error (QA-21);
    - phone name wrapping (QA-22) and overlapping totals and chips (QA-30), both need your OK on the look;
    - DR characters (QA-23);
    - test safety (QA-27);
    - the "Stuck" Dashboard chip and failed-voucher visibility (QA-18).
11. **Close-out:** re-run the whole `tests/Qa` folder, the full suite and this report's HTTP and browser passes.

## 9. Final re-check (2026-12-24)

Run on commit `72114d1` plus the auto-approve hold below, in the same sandbox, with Shopify, BOS and mail faked. The data was the stress volume: about 51,000 requests and 39,000 vouchers, 5 times launch.

**Verdict: ready for a soft launch once the checks under "Before launch" are done.** No finding is open. The re-check found two new Low ones (QA-31, QA-32), and both are fixed.

| Check | First pass | Now |
| --- | --- | --- |
| Full test suite | 756 passed, `tests/Qa` apart | 860 passed, `tests/Qa` included |
| `tests/Qa` | 11 of 17 failed | all pass |
| Flows between roles | 48 checks, bugs QA-01 to QA-11 | 42 of 42 |
| Security | 45 checks | 29 of 29, after the QA-31 fix |
| Simultaneous actions and outages | 10 checks | 15 of 15; one stopped on my fake Shopify first, and passed once the fake was corrected |
| Access matrix | no route over 3 queries | the same, and no server error |
| Browser, phone and desktop | 78 page loads, console errors on 2 screens, clipped names | 80 page loads: no console error, nothing too wide, no planted script ran |
| Sign-in time, known or unknown email | told them apart | 323 to 329 ms for all, no difference to measure |

**The auto-approve hold.** The 180-day limit (QA-24) went by the date the customer types. Auto-approve now also checks BOS's date, and holds a delivery that was over 180 days old when it was filed. A person can still approve it. The rule is in `docs/rules.md`.

**Speed at the stress volume** (best of three runs, on a computer that was also doing other work):

| Endpoint | First pass | Now |
| --- | ---: | ---: |
| Dashboard | 1,299 ms | 146 ms |
| Vouchers (admin / AS / Logistics) | 1,143 / 1,548 / 1,359 | 225 / 182 / 239 |
| Vouchers by customer | 1,133 | 300 |
| Audit logs | 1,298 | 91 |
| API logs | 696 | 42 |
| Requests (admin / Logistics) | 460 / 588 | 100 / 97 |
| Bell (admin) | 327 | 21 |
| Search in API logs | 734 | 649 |

- **Still over 200 ms at this volume:** 6 of 52 addresses. They are Vouchers for admin and for Logistics, Vouchers by customer, and the searches in Requests (257), Vouchers (271) and API logs (649).
- **On screen:** data shows in 351 to 715 ms (median by role). 5 of 72 signed-in page loads took over 1 s, the slowest 1.5 s. The first pass was 36 of 72, at one fifth of the data.
- **Many users at once:** 1 to 64 non-stop users, no error. Capacity is about 70 requests a second, up from about 21 to 25. With 8 users, 95% of answers come within 282 ms (was 1,415).

**After the two fixes** the tests, the security checks and every screen were run again, this time with the 3D egg change (Speed fix 2) in. The speed figures above are from before it.

**Not tested:** Safari on an iPhone, Google sign-in on the live address, and real mail.

**Before launch**

1. Live settings: `APP_ENV=production`, `APP_DEBUG=false`, HTTPS forced in cPanel.
2. Look by hand at three old approvals that have no voucher: `RTV004DF4B9` (₱1,050.00), `RTVD9E128DF` (₱1,442.00), `RTV4542212334` (₱324.00).
3. Look up the old voucher `RTV3573B228` in Shopify and turn it off if it is live at that amount. The old sheet has ₱285,950.00 for 11 pieces: the DR number, typed as the amount. The other one like it, `RTV69DED169` (₱287,208.00 in the sheet), is really ₱29.32 and already used. It was not checked, so it may be a real mistake in Shopify too. Until both amounts are corrected here, the voucher totals read up to ₱573,000 too high.
4. Let the first used-voucher check finish before customers sign in.
5. Measure speed again on staging.
