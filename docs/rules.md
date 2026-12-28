# Rules

Business rules, one place each. Tables, columns, the stage table, background jobs and special cases are in `docs/vouchify-phase1.md`; they are not repeated here. Shopify rules are in `docs/shopify.md`.

## Roles
- Customer, Account Specialist (AS), Logistics, Admin. Staff and customers sign in with email + password, or with Google (`docs/design.md`, Login). Google never creates an account: only an existing active user, or an existing active customer with a Shopify ID, whose email Google has verified.
- Code checks permissions, never role names.
- Permission codes (slice 18a, user's decisions 2026-12-22): every code is `page.action` with the action `view`, `add` or `edit`, never
  `delete` (records are turned off or closed), plus a few extras that exist today: `requests.endorse` (endorse or return), `requests.approve`,
  `requests.every`, `requests.close` (reject and reopen). Pages: dashboard, requests, vouchers, customers, ras, items, issues, reasons, settings,
  users, roles, logs, api. The list is `RoleAndPermissionSeeder::PERMISSIONS`; a code is created only when its feature exists. Admin holds all of
  them. Built-in rules, enforced in the server (`App\Support\PermissionRules`, `TeamController::setPermission`), not switches: granting Add,
  Edit or an extra also grants the page's View; turning View off turns the page's other actions off; nobody loses `requests.view`; the Admin
  role keeps `users`, `roles` and `settings` (view and edit), so the system always has an admin; the endorser cannot approve (in code).
  `dashboard.view` makes Home the Dashboard and is Admin only today; "everyone keeps the dashboard" waits for a Dashboard for other roles.
- Who sees which requests (user's decision, 2026-12-21): `requests.view` opens the list; with `requests.every` (Admin, Logistics) a person
  sees every request, without it (Account Specialist) only requests whose `account_specialist_id` is them, and never an
  unassigned one, except an unassigned RA request, which every AS sees until customers are mapped to an AS (slice 10a; `VoucherRequest::mine`). A customer sees only their own (slice 31a, below). The list and the request screen both follow this.
- Customers never see the words BOS or ERP, anywhere (screens, emails). They see the system's result in general
  terms, like "Checked by the system" or "Auto validated". Staff screens may say BOS.
- Users (slice 14a, user's decisions 2026-12-21; screen `/users` since slice 21a): admins (`users.add`, `users.edit`) add staff with a name, email, role and an initial
  password they hand over, change a person's name, role or password (reissue), and turn people on or off. No delete. Nobody can switch
  themselves off or change their own role (so there is always an active admin). An imported inactive person is activated here and given a
  password. Changing a role does not move the requests an AS owns. Customers are not users. Every change is in `activity_logs`
  (`user.created`, `user.updated` with before and after; a password is logged only as changed). Role permissions (slices 14b and 22a, screen `/roles`): one box switches one permission for one role, at once, with a
  `role.permission_changed` log row (before and after, and `rows` when one box moved more than one; a box already in that state changes and logs nothing). `users.view` opens `/users` and `GET /api/users`; `users.add` and `users.edit` guard `POST /api/users` and `PATCH /api/users/{id}`; `roles.view` opens `/roles` and `GET /api/roles`, `roles.edit` guards `PUT /api/roles/{role}/permissions/{code}`. A person cannot
  switch off a code the rules above keep.
- The Customer role (slice 22a, user's decision 2026-12-22): customers are a role, not users. The login page is one for all roles and only the view differs (slice 30); a customer stays in `customers` with their own guard, so the `customer` role (`roles.is_staff = 0`) is never given to a `users` row: `POST` and `PATCH /api/users` refuse it ("Pick a role."), and `GET /api/users` lists only staff roles. The admin may switch only `requests.add`, `requests.edit` and `vouchers.view` for it (`requests.view` is locked on like everyone's); `PermissionRules::CUSTOMER` is the whole list, and the server writes nothing for any other code (`changed: false`). Its people count is the number of customers. Roles have a `description` (shown on the Roles screen and in the Users drawer's role cards) and `is_active`; the three staff roles and the Customer role are `is_system`.
- Creating and editing roles (user's decisions 2026-12-22, server side built in slice 22b-1, screens in 22b-2): `POST /api/roles` (`roles.add`, Admin only by default) makes a staff role from a name (up to 60 characters, a letter or a number in it, spaces tidied, unique: "A role with that name already exists.", whatever the capitals) and an optional description (up to 200). Its code comes from the name (`senior_specialist`) and never changes. It is on, not built in, and **holds nothing**: View on Requests is the usual first box, and an admin switches it on like any other (a role that does not hold `requests.view` shows that box unlocked). `PATCH /api/roles/{id}` (`roles.edit`) changes any of name, description and `is_active`; a built-in role can be renamed and redescribed but never turned off ("A built-in role stays on."), and a role an active person still has cannot be turned off ("N people still have this role. Move them to another role first."). A turned-off role cannot be given to a person (`POST` and `PATCH /api/users` say "Pick a role."); a person turned off does not hold it on. Roles are never deleted. Logged: `role.created`, `role.updated` (before and after; a refused change logs nothing). A person's role can still be turned back on while the role is off: that edge is left out. The account-specialist pickers list people by the `requests.endorse` permission, so a custom role that holds it appears there; only the sheet import and the RA endpoint use the `account_specialist` code (they make turned-off people). Select all (slice 22c, user's OK 2026-12-22): `PUT /api/roles/{role}/permissions` with `{allowed, codes}` switches many boxes at once under the same rules as one box, except that a locked code is skipped, not refused: a grant adds each page's View, a View in a revoke takes its page with it (a locked code stays), the Customer role only takes its four codes (the others are skipped), an unknown code is refused. One write statement and one `role.permission_changed` row (`meta.permission` is the list of codes, `rows` the count; nothing changed writes no row). The screen sends only the boxes on screen that are enabled and not locked, so a page the search hides is never touched; the group's Select all includes the More pills.
  "The endorser cannot approve" is a rule in code, not a switch.
- Invite by email and reset links (slice 21b-1 and 21b-2, user's decisions 2026-12-22; the Users screen sends them, the Settings screen sets how long they last): `POST /api/users` with `invite: true`
  saves a person with no password and queues a link; `PATCH /api/users/{id}` with `invite: true` queues a reset link or a re-send and replaces the old link
  at once, and the old password keeps working until a new one is set. Only the job `SendInvites` mails (every minute, 10 a run; a failure is tried again
  after 15 minutes, 5 attempts, then `user.invite_failed`): it makes the token when it sends, stores only its SHA-256 (`invite_token_hash`), and the link
  (`APP_URL` + `/invite/<64 hex>`) works once and until `invite_expires_at` = send time + the setting `invite_valid_days` (1 to 60, default 7; a link
  already sent keeps its expiry). The page `/invite/{token}` (public, shell) asks `GET /api/invite/{token}`, then `POST` sets the password (min 8,
  confirmed), clears the token, signs the person in and logs `user.password_set`. A used, expired, unknown or turned-off link all get the same 410
  message. 10 tries a minute per IP. Someone with no password cannot sign in with one; Continue with Google works for them. "Invited" = no password and
  never signed in. Logged: `user.created` / `user.updated` (with `invite`), `user.invite_sent`, `user.invite_failed`, `user.password_set`; never the token.
- Forgot password (slice 21c, user's decisions 2026-12-22; the server side is 21c-1, the screens 21c-2): for staff, public, nobody is created. `POST /api/forgot` with an email
  stores `reset_code_hash` (HMAC-SHA256 of `email|code`, never the code) with `reset_code_at` on an active user and mails a 6-digit code after the response
  (`defer`; a failed send logs `password.code_failed` with the cause only). The answer is the same for a known, an unknown and a turned-off email,
  and the limits count every email, so nothing shows whether an account exists. `POST /api/forgot/reset` (email, code, new password min 8, confirmed) is one
  guarded update: the right code, not older than the minutes, tries left; it sets the password, clears the code and any pending invite link, logs
  `password.reset` and sends the person back to sign in (`/login?e=password_changed`); nobody is signed in. A wrong code adds a try; a wrong, expired
  and locked code all get the same 422 message. A new code replaces the old one and resets the tries. Works for someone invited who has no password.
  Four Settings (General section): `reset_code_minutes` (1 to 60, default 10), `reset_code_tries` (1 to 10, default 5), `reset_resend_seconds`
  (0 to 600, default 60, 0 = no wait), `reset_codes_per_hour` (1 to 20, default 3, per email). Also 5 asks a minute per IP, 10 resets a minute per IP.
  Logged: `password.code_requested`, `password.code_failed`, `password.reset`; never the code or the password.
- Settings screen (slices 13 and 20, `settings.view` to open, `settings.edit` to change, Admin only by default; user's decisions 2026-12-22): six values
  (`invite_valid_days`, 1 to 60 days, default 7, the four `reset_*` values of Forgot password and `notifications_poll_seconds` (the bell, below) sit in the General section; slices 21b-2, 21c and 27a):
  `auto_approve_on` (on by default), `auto_approve_limit` (pesos, 0 = no cap), `max_voucher_amount`, `voucher_flag_amount` (Vouchers, Needs a look) and `max_claim_pcs` (QA-13, see Requests, Limits), `bos_price_check_on`, `bos_max_price_per_pc`, `bos_recheck_times` (1 to 6 `HH:MM`),
  `bos_recheck_days` (1 to 60), `sheet_sync_on` and `sheet_two_way_on` (turning either on asks to confirm). The screen keeps edits in the page until the save bar's Save,
  which sends one `PUT` per changed value; each change writes `setting.changed` with before and after; the same value writes nothing; a refused
  value stays in the bar with its message and the others are saved. Not on the screen, and not real yet: system or company name, voucher expiry,
  "combine with order discounts", the Email section (email on/off, sender, reply-to), "flag requests with no move after N days",
  `returned_reminder_days` (the Open item) and `shopify_customers_since`. Time zone, currency, code format, "never expires" and "combines" are shown
  read only. Jobs read the values on their next run. Connections and Background jobs (slice 20a) only show what the last `sync_runs` rows say
  (OK, Failed, Running; the error text never leaves the server); a page never calls Shopify or BOS. Jobs that write no `sync_runs` row
  (customer emails, Cover RA) say "Not recorded". **Test** (slice 20b-1, `settings.run`, Admin only by default): `POST /api/settings/connections/{name}/test`
  (`shopify` or `erp`) only logs `settings.test_requested` and queues `TestConnection`, which makes one harmless read (the shop's name; `select 1` on BOS) and writes a
  `sync_runs` row (`test_shopify`, `test_erp`). A card's chip follows the newest of its tests and the jobs that use it. A second click on the same connection within
  60 seconds is answered `queued: false`. The error text of a failed test stays in `sync_runs`. Needs the cron's `queue:work`. **Run now** (slice 20b-2, same permission): `POST /api/settings/jobs/{key}/run` for `usage` (voucher usage sync), `customers`
  (customer refresh), `items` (item sync) and `sheet` (old sheet copy, refused with 422 while `sheet_sync_on` is off) logs `settings.job_requested` and queues `RunJobNow`,
  which runs that job's own `handle` once; the job writes its own `sync_runs` row (one that finds nothing to do writes none, and the page says so after 2 minutes). Never
  offered for Check DR, Create Shopify voucher, customer emails or Cover RA: they run every minute, and creating vouchers writes to Shopify. A run by hand can overlap a
  scheduled one; those jobs are safe to run twice. A second click on the same job within 60 seconds is answered `queued: false`.
- **Keep me signed in** (user's request, 2026-12-27): a checkbox on the sign-in card, unchecked by default, for staff and customers, password and Google (`/auth/google?remember=1`, kept in the session until the callback). Ticked, a remember cookie lasts 30 days (`config/auth.php`); unticked, only the session (`SESSION_LIFETIME`). Sign-out removes the cookie on that device. A new password (Forgot password, Set up your account, or set by an admin) clears the remember token, which ends it on every device; a turned-off person is refused as before. No query is added: a first token is written with `last_login_at`.
- **Sign-in emails are plain letters only** (QA-29, user's OK 2026-12-24): sign-in, Forgot password and Set up your account refuse an email with an accented or other non-ASCII letter ("Enter a valid email.", no query), and Continue with Google treats one as an unknown account. MySQL compares emails without accents, so a look-alike address would otherwise find somebody else's account and be mailed its code. A new public form that takes an email needs the same `ascii` rule.
- **Sign-in limits and timing** (QA-08, user's OK 2026-12-24): 5 failed tries a minute for one email from one IP, and 20 failed tries in 10 minutes from one IP whatever the emails; then 429 with the wait, even for the right password. A sign-in clears the count of its email, never the IP's. People who share an IP share its count. Every wrong try does one password check, also when the email has no account or no password, so the time of the answer shows nothing; `auth.timebox_duration` must stay 0, because Laravel's own padding brings the difference back. An email that is both staff and customer is checked twice and stays slower (accepted). Behind a proxy or CDN everybody would share one IP: set trusted proxies before this goes live there.
- **Customer sign-in** (slice 30a, user's decisions 2026-12-22): the same sign-in as staff, one page for all roles (`POST /login`, then Google). A customer has their own guard (`customer`) and table; staff routes accept the `web` guard only, so a customer reaches none of them, and only Home, `/api/me` and sign-out accept both. Staff are tried first when an email is both. A customer may sign in only when they are active **and have a Shopify ID** (a row made by filing or RA, not yet matched by the nightly refresh, gets the same "Email or password is wrong." as an unknown email). Google never creates a customer. The first password is set on its own page, **Set up your account** (`/welcome`, linked "New here? Set up your account" under the sign-in card; not the staff Forgot password): an emailed 6-digit code (`CustomerCodeMail`) with the same four settings as Forgot password (`reset_code_*`), the same answer for a known, unknown, inactive, no-Shopify-ID and staff email, a code that works once, and a reset that does not sign anyone in. The same page replaces a forgotten customer password. No admin invite for customers (not asked). `customers.last_login_at` is written after the response. Logged as `login`, `login.failed`, `logout` (actor `customer`) and `password.*`. The Customer role's permissions are read from slice 31a on: `Gate::before` also knows a `Customer` (`Customer::hasPermission`, the role's cached list; its id is the cached `Role::customerId()`, filled by the cache warm-up), so `can:requests.view` works on the customer routes, which sit under `auth:customer`.
- **A customer's own requests** (slice 31a, `GET /api/my/requests`, user's OK 2026-12-22): the requests with their `customer_id` (customer-filed and RA ones, an RA request found the customer by email), never `source = import`, never deleted; another customer's id is simply not there. 10 a page, newest first, search over ticket, DR and order. Each row carries only: id, ticket, pieces, issue, stage, the lit dots (`at`, -1 for a closed request), a status line worded by the server, and `remarks`. **Remarks go out only for `returned` and `rejected`** (on a `filed` request they can be Logistics' note to the account specialist). The status line: filed "<AS first name> is checking it" ("We’re checking it" when none is assigned), returned "Needs a fix from you", endorsed "Logistics is setting the amount", approved "Approved. Your voucher is being made", issued "₱X voucher ready" (the approved amount, never the code), used "Used on order …" (else "Used on Dec 20", else "Used"), rejected "Closed", covered "Closed. Another request covers this delivery". No BOS, ERP, amount computed, notes or voucher code is ever sent (a test checks the JSON). Fix and resend is slice 33; no live refresh until the customer bell (35).
- **A customer's own request screen** (slice 31b, user's OK 2026-12-22): `/my-requests/{id}` (shell) reads `GET /api/my/requests/{id}` (the request; Previous / Next / "i of n" come in the same answer, inside their own requests, newest first), `/history`, `/photos` and `GET /api/my/photos/{id}` (the file, inline, `nosniff`). Same scope as the list; an id that is not theirs is a 404 from the request, an empty list from history and photos, and a 404 from the file. The request carries only what the list's rule allows, plus their own email and notes, the delivery fields, the approved amount once approved, the used order and date once used, and two flags that choose the egg labels (`auto`: the system approved it alone; `skipped`: an RA request its account specialist approved without Logistics). Never the voucher code, any BOS or ERP field, the BOS amount, a staff name beyond the specialist's first name, or a note staff wrote for each other. **History** shows only these events, worded by the server (`MyRequestDetailController::EVENTS`): filed ("You filed this request", or "We started this request for you" when staff or the RA did), confirmed ("You checked and confirmed this request"), photo asked ("Your account specialist asked you for a photo"), fixed, returned, endorsed ("Your account specialist checked this and sent it to Logistics"), approved ("We approved this"), code created, code used, rejected, covered and reopened. Every other event (BOS checks, a send-back between staff, code failures, email logs) stays hidden. A note comes with `returned` and `rejected` only. Photos: only their own uploads; an RA request does not borrow the paired claim's. No Fix and resend button yet (slice 33).
- **A customer's own vouchers** (slice 32a, `GET /api/my/vouchers`, `vouchers.view` of the Customer role, user's decisions 2026-12-22): the vouchers whose `customer_id` is theirs, only `active` (shown as ready) and `used` (a pending or failed one has no code to hand out), of requests that are not deleted. **Vouchers of imported (old sheet) requests are included**: the code works in Shopify, and the hourly usage sync marks the used ones over time, so until it does an old code that was already used can show as ready. The customer sees the code, amount, issued and used dates, the used order, and "N pcs, issue" of the request; never a BOS or ERP field, the approver, a staff name, a ticket number or a Shopify id (a test checks the JSON). The totals (ready, used, issued) count every voucher and ignore the search. The tickets are the newest 50 ready and 20 used; `?ready=` and `?used=` ask for more (**Show 50 more** / **Show 20 more**, up to 500), and `?q=` searches code and used order over all of them, so nothing is out of reach. The search box shows only once the customer holds more than 8 vouchers. Staff reach none of it (the `customer` guard only).
- **A customer's Home** (slice 32b, `GET /api/my/home`, any signed-in customer, user's decisions 2026-12-22): the egg wallet, with the same scope as the two pages above. `wallet` is the ready and used totals (exact strings); `progress` is the customer's open requests (`filed`, `returned`, `endorsed`, `approved`; never imported, deleted, issued, used or closed ones), returned first, then newest, at most 10, in the Requests list's row shape (the same status line and remarks rule); `used` is the latest 5 used vouchers (code, amount, date, order). **Each part is sent only if the Customer role holds its permission** (`requests.view` for `progress`, `vouchers.view` for `wallet` and `used`; `can` says which), so turning a box off on the Roles screen also hides it here. The hero's state is worked out in the browser from these (ready vouchers, else the newest open request that is not `returned`, else any used voucher, else nothing). No BOS, ERP, staff or Shopify field (a test checks the JSON).

## Browser safety (QA-20, user's OK 2026-12-24)
- Every answer (`SecurityHeaders`) tells the browser: never show Vouchify inside another site's page (`X-Frame-Options: DENY`), never guess a file's
  type, never tell another site which page a person came from. On the live site over HTTPS it also says "HTTPS only" for a year, for this address alone.
- The sign-in cookie goes over HTTPS only on the live site (`APP_ENV=production`), with nothing to set (QA-25, user's OK 2026-12-24); `SESSION_SECURE_COOKIE`
  still overrides it. So the live site must be HTTPS: over plain HTTP nobody can sign in.
- Every value in an address is plain text: one sent as a list (`?q[]=1`) is ignored (`PlainQuery`, QA-31, user's OK 2026-12-24).
- Not done: a full content policy (CSP). Alpine needs `unsafe-eval`, so it would protect little.

## Requests
- One voucher per DR number: unique index on `vouchers.dr_no`, not only a code check.
- **Who holds a delivery** (QA-07, user's decisions 2026-12-24): one request at a time holds a delivery, and nobody else can file it then.
  - `dr_key` is the delivery a claim names; `customer_dr` is the same value, set only while the claim **holds** it (unique). Both are empty on
    RA and imported requests, so an RA request and a claim can still share a DR.
  - A customer's claim holds the delivery at once when the DR, as written, is on one of **their own** orders (`order_drs`, `orders.shopify_customer_id`).
    Any other DR is **accepted**, but holds nothing, so it cannot lock the real owner out. It holds from the account specialist's endorsement, or
    from an auto-approval (BOS has the DR under their confirmed code).
  - A request staff file or fix holds at once.
  - **A reject lets go**: another customer may file the delivery. Return, send back and delete do not let go. A reopened claim holds again from
    its next endorsement, or from a fix by the rules above.
  - When another request already holds it, filing and Fix and resend are refused, and endorsing answers 409 "Another request already claims this
    delivery: RTV-...". An auto-approval is held for the AS instead, with a note in the history.
  - One customer names a delivery once, ever (unique `dr_key` + `customer_id`), even after a reject or a delete: a closed claim is reopened by
    an admin, never filed again. Staff read "Already filed, see RTV-...".
  - The account specialist is **warned, not blocked**: the BOS card's Order row says "On this customer's order", "On another customer's order"
    (the card turns amber) or "Not on their orders yet" (the remittance API is about a week behind).
- A delivery is `VoucherCode::key` (QA-04, 2026-12-24), the DR's voucher code, not the DR as typed: `MADBDR0000037690`, `MADBDR37690` and
  `MADDR37690` are one delivery; a DR with no code is itself, without spaces. `dr_no` keeps the DR as sent. A typed DR is letters and digits
  only, spaces dropped (QA-23, 2026-12-24): a hyphen or an accented letter would make another delivery of it.
- A delivery that already has a voucher, any status, is never filed or fixed onto (QA-03, 2026-12-24): filing and Fix and resend, by
  customers and staff, check `vouchers` by its DR or its code inside the write (old-sheet vouchers keep their own code, e.g. a DR
  `273638` with `SDQ273638`). Customers read "This delivery already has a voucher. See your Vouchers, or ask your account specialist."
  (no ticket); staff "This DR already has a voucher, see RTV-...".
- Approve is refused when the delivery already has another request's voucher (QA-05, 2026-12-24): 409 "This delivery already has a
  voucher, on RTV-...". Checked inside the guarded update against `vouchers` only (by the DR, or by `customer_dr` as the code), since MySQL
  refuses an UPDATE that reads its own table. An RA request has no `customer_dr`, so for it only the DR as written counts; the voucher job
  settles the rest (Vouchers).
- Staff file requests for a customer with `requests.add` (Admin and Account Specialist by default; code checks the permission, never the role).
- **Who may be the account specialist** (QA-10, QA-11, user's decision 2026-12-24): an active person who can endorse (`requests.endorse`), one rule,
  `User::ENDORSERS`, checked inside the write. Filing and Fix and resend must name one, by staff and customers alike: "Choose the account specialist
  from the list." The RA app's email assigns only such a person. An RA request is the only one that may have nobody. A returned request whose
  specialist has left opens with the choice empty.
- **A customer files their own** (slice 33, user's decisions 2026-12-23): `/file` (the Customer role's `requests.add`) posts to `POST /api/my/requests`.
  The customer is always the signed-in one (a `customer_id` in the body is ignored); name and email are shown, not typed. Required: order reference,
  DR number, delivery date, pcs, issue type and **account specialist**; notes only for "Others"; at least one photo or PDF (the form checks it, see
  Proof photos). The customer **picks the account specialist from a dropdown** of active people who can endorse (`requests.endorse`), shown with
  their full names; the one on the customer's newest request is preselected. The server writes only if the chosen person is such a person
  ("Choose your account specialist from the list."). Customers see **every issue type that is on** (no "customer sees" flag). The request is
  `source = customer`, `filed`, its event `filed` by `customer`, and it takes the same AS > Logistics path. A delivery that is held, or that they
  filed before, answers "This delivery was already filed. See your Requests, or ask your account specialist." without the ticket (it may be another customer's). 10 filings
  and fixes a minute per customer, 30 photo uploads a minute. `/api/me` carries `file` (the page's address, or null without `requests.add`): the
  phone egg and the File a request buttons follow it.
  A delivery is **at most 180 days old** (`MyFileController::MAX_DAYS`, QA-24, user's OK 2026-12-24): "This delivery is over 180 days old. Ask your account
  specialist."; the list below shows an older one as "Over 180 days old" and it cannot be picked. It goes by the date they give; BOS's date is checked before an auto-approval (below). Staff may file an
  older one for them, and a returned request can always be fixed.
  **Which delivery?** (slice 34d, user's decisions 2026-12-23): 0.4 s after the order reference changes, the form asks
  `GET /api/my/orders/{name}/drs` (`requests.form`; a leading # and any letter case are fine). It lists the DRs `SyncOrderDrs` found for **their
  own** order (another customer's or an unknown order is an empty list, never a 404), dated first, oldest first, each marked **already filed** when
  a request holds that DR as written, the customer filed it before (deleted ones too, as the unique indexes do) or it has a voucher (no ticket is sent). Picking one fills the DR and the BOS
  received date; the date stays editable. One DR still free is picked by itself. "Another DR" types one, since the API is about a week behind.
  On Fix and resend the request's own DR is not "already filed". A typed DR is accepted; Who holds a delivery says what it is worth.
  The staff File a request form has no list.
- Ticket number: `RTV-` + the order reference's digits + `-` + the DR's last digits without leading zeros
  (`CRS45500` + `MADBDR0000037690` = `RTV-45500-37690`). Built when the request is filed and stored in `ticket_no`.
  The order reference is required when filing. A second customer's claim on the same order and DR gets their customer id behind it
  (`RTV-45500-37690-21`, QA-07); its `filed` event is written after the response.
- Whoever endorses a request cannot approve it.
- **Imported requests are view only while the sheet switches are off** (QA-09, user's decision 2026-12-24): the old sheet says where they stand. No
  review action, Fix and resend, photo added or removed, for anyone (409 "This request came from the old sheet, so it is view only here."). Only its
  voucher email can be sent again (Resend, Vouchers). It needs nobody, and the Dashboard leaves it out of what is open and what waits longest; the
  lists, their chips and the Dashboard's totals keep it.
- **Google Form requests** (pilot part 3a, user's OK 2026-12-27; `source = import`): while `sheet_sync_on` and `sheet_two_way_on` are both on
  (`SettingRules::sheetOpen`, from the cache, so a cold cache reads as off) they are reviewed here with the same actions and permissions as other
  requests, count in "Needs you" and on the Dashboard, and each action marks the row to be written back (Old data import, Write back). They are
  still never fixed here or added to: a returned one is closed, and the customer is mailed to file it again through the form (`VOUCHIFY_GOOGLE_FORM_URL`,
  the link in that mail). A return made in the old app mails nobody.
  - **BOS** (pilot part 3b, user's OK 2026-12-27): checked like other requests, but never approved by the system.
  - **Voucher:** one approved here gets it from `CreateShopifyVoucher` with the code already in its sheet row (`sheet_code`; else from
    the DR), and the customer is mailed the code. One the old app approved is that app's to make; if its code arrives while ours is still
    pending or failed, theirs is the voucher.
  - **Filed twice:** Vouchify refuses a new claim (staff or customer) on a delivery with an open form request of the same customer, or
    one an account specialist passed. Still To verify, a form request whose delivery already has a voucher, or a Vouchify claim that
    holds it or is the same customer's, is returned as "Duplicate SI Number" by the sheet job (up to 50 a run) and the customer is told it
    was already filed. Any other live request on the same DR, RA included, is only shown on the request screen.
- **Needs you** (slice 25, one rule, `VoucherRequest::needsYou`): a *filed* request needs anyone who can endorse (`requests.endorse`); an *endorsed*
  one needs Logistics (`User::approvesClaims`) other than its endorser. Only requests the person may see count (the scope above), an imported one only while the sheet switches are on. Someone who can
  do neither has no "Needs you". It drives the staff Home (heading, chip, list `?stage=me`, the **Up next** card = the oldest such request by filing
  date) and the phone's Home badge (`counts.home` in `/api/me`; the admin's Home is the Dashboard, so no badge). The Dashboard's "need you" is the same rule.
  Not applied: the prototype hides an RA request while a customer claim on the same DR is open (`CoverRaRequests` already closes one of such a pair).
- **Find** (slice 29, `GET /api/requests/find?q=`, `requests.view`): up to 8 requests whose ticket (the "VR number"), DR, order, RA number, customer
  name or customer email contains `q` (60 characters at most; `%`, `_` and `!` are literal). An empty `q` gives the newest. Those that **need this person**
  (the rule above) come first, then newest. Scoped exactly as the list is (without `requests.every` only `VoucherRequest::mine`); deleted requests are
  never found; rejected and covered ones are. The answer carries no BOS field. The recent searches the Find sheet shows are kept in the browser only
  (`localStorage`, the last 5), never on the server.
- Stages: filed (To verify) -> returned or endorsed -> approved -> issued (Ready) -> used.
  Side exits: covered, rejected. RA requests go straight to approved.
- Fix and resend (slice 6d): a returned request is corrected by staff for the customer (`requests.edit`; an AS only their own)
  in the filing form, filled with what was entered. A customer fixes their own (slice 33, the Customer role's `requests.edit`):
  `/my-requests/{id}/fix` with "What to fix" (the remarks) on top, `POST /api/my/requests/{id}/fix`, the same required fields as filing, an
  event `fixed` by `customer`; they may add photos while fixing (optional). It goes back to filed, the BOS check starts again, and the earlier
  endorsement and the return remarks are cleared. **The ticket number never changes**, even if the DR or order is corrected.
  The history keeps the new values, not the old ones.
- Reject and reopen (slice 6d, permission `requests.close`, Admin only by default): a request that is filed, returned or
  endorsed can be rejected with a reason (required). An approved one only while its voucher has failed (QA-18, user's OK 2026-12-24): the job marks
  the voucher `pending` before it asks Shopify, so a code is never made for a rejected request (409 "being made right now"). Its approval (who, when, amount) is
  cleared so the Dashboard's totals leave it out, the failed voucher is deleted after the response, and the history keeps both. With a voucher that is ready
  or used, never: the code exists. A rejected request is reopened to filed (BOS result kept). A reject frees the delivery for other customers (Who holds a delivery); for this
  one, reopening is the only way back. The customer is emailed for a reject (Customer emails).
- RA (user's decisions, 2026-12-21, slice 10): RA is a separate app that posts to Vouchify. `POST /api/ra/requests` with
  `Authorization: Bearer <RA_API_KEY>` (`config/ra.php`, empty key = endpoint off, 503) and `{ra_no, order_reference, dr_no, delivery_date
  (Y-m-d or m/d/Y), qty, email, account_specialist_email?, customer_no?}`. The issue type is always Returned breakages (RA cannot send
  another). The customer is the row with that email (the Shopify list, slice 11), or a new row named by the email until the nightly
  refresh. The email of somebody who may be the account specialist (above) assigns it; none or any other leaves it unassigned and every AS sees it. `customer_no` is only kept in the
  event until slice 15 maps BOS codes. Stage `filed`, `source = ra`, ticket `RTV-<order>-<DR>-RA` (so a customer's claim on the same DR keeps
  its own ticket). The same `ra_no`, or the same order and DR, again changes nothing and answers 200 with the ticket. 3 queries, no session.
  BOS checks it, but it is **never auto-approved** (until its customer confirms it unchanged, below): its AS or an admin approves it alone (from `filed`, amount prefilled from BOS; needs `requests.approve`
  and `requests.endorse`, so never Logistics: 403, no button; QA-12, user's OK 2026-12-24) and never endorses it; Logistics is skipped. Everything after approval is the same (voucher, email).
  An RA request is **never returned to the customer** and never changed by Fix and resend, by the customer or staff (QA-06, user's OK
  2026-12-24): the customer did not file it. A wrong one is approved with a corrected amount, covered, or rejected by an admin.
- **The customer confirms an RA request** (pilot part 7, user's OK 2026-12-27; `POST /api/my/requests/{id}/confirm`, `requests.edit`): once,
  while it is still filed (button on their request screen; a customer filing that DR is sent there, and the insert refuses). They may change
  the order number, pieces, concern type and account specialist, never the DR or its date.
  - Order number and pieces unchanged: it stays `source = ra`, BOS is asked again and it is auto-approved on the usual conditions
    (never "Others": the AS approves it). A photo is optional.
  - Either one changed: it becomes their claim (`source = customer`, `ra_no` kept): the AS endorses, Logistics approves, never
    auto-approved. A photo is required (by the form, as when filing).
  - The ticket number stays. RA records list every request with an `ra_no`. The RA "filed" event is never mailed as the customer's.
  - A request on the same DR under another customer's email says so on both request screens (staff).
- **Ask for photo** (pilot part 8, user's OK 2026-12-27; `POST /api/requests/{id}/ask-photo`, `requests.endorse`): an RA request is
  approved with or without a photo. While it is still filed, its AS (any AS for an unassigned one) or an admin may ask the customer
  for one, at most once a day: a `photo_asked` event, which mails them and rings their bell. They add it on their request screen
  (`requests.add`). Adding a photo writes no event, so the AS is not told when it arrives.
- Covered (slice 10b): one delivery gets one voucher. Job `CoverRaRequests` (scheduler, every minute) pairs an RA request with a customer
  claim on the same DR: the RA request is covered when the claim holds the delivery (QA-07) and has the same pieces or already has its voucher (approved or later); the
  claim is covered when the RA request is already approved or later. Open on both sides with different pieces: nothing happens and the AS
  chooses with "Keep this, cover the other" (`POST /api/requests/{id}/cover {other}`, `requests.endorse`): `other` closes as covered by this
  request. Only an open request (filed, returned, endorsed) is closed here; both events say who or what covered it. One more cover, in the
  voucher job (QA-05, user's OK 2026-12-24): an `approved` request whose delivery already has another request's voucher is covered by that
  request (see Vouchers). The claim is not marked
  auto-validated by a match with RA (the BOS check does that). The customer is not emailed.
- RA records screen (slice 28, `ras.view`, read only; user's decision 2026-12-22): `/ras` lists the requests with an `ra_no` (also one its customer changed), one row per request, so it has
  no table of its own. A return the RA app sent for a DR that already had a request is answered 200 and **not stored**, so it is not listed (no "Already
  filed" rows). Who sees which row is the Requests list's rule (`VoucherRequest::mine`: an AS their own and the unassigned ones, `requests.every` all). `ras.edit` has
  nothing to do yet. Search: customer name, RA number, DR or request number. The BOS amount is `amount_computed`.
- Review actions (user's decisions, 2026-12-21). A customer request goes customer > account specialist > Logistics:
  - The AS (`requests.endorse`) endorses it to Logistics, or returns it to the customer (pilot part 4, user's OK 2026-12-27) for
    one of two reasons only, "Duplicate SI Number" or "Incorrect Attachments" (the old app's words), with an optional note after it.
    A wrong detail is not a reason to return: the AS corrects it.
  - **AS edit** (pilot part 5, user's OK 2026-12-27; `POST /api/requests/{id}/edit`, `requests.endorse`): while a claim is *filed* (also sent
    back by Logistics) its concern type, order number, delivery date and pieces can be changed, never its DR or ticket number; RA requests
    are not edited. The history keeps the new values (staff only). BOS is asked again, also if it was endorsed meanwhile, and an edited
    claim is **never auto-approved**: a count changed to match BOS would skip Logistics.
  - Logistics (`requests.approve` **and** `requests.every`, `User::approvesClaims`; an AS never) approves it with an amount above 0 (the BOS amount is prefilled, any amount may be
    typed, both are in the history), sends it back to the AS with remarks (required), or disapproves it with a reason (`reject` from
    `endorsed`, pilot part 4: `rejected`; the customer is emailed, a Google Form request's too (user's OK 2026-12-27), and its row reads "Disapproved").
  - An AS acts only on requests assigned to them; the endorser cannot approve. A request an AS approves alone is an RA
    request (slice 10): the AS holds `requests.approve` for those.
  - Remarks are free text; the ready-made return reasons only fill Logistics' box when sending back, and can be edited.
- **Limits on typed amounts and pieces** (QA-13, user's OK 2026-12-24):
  - Highest voucher amount (`max_voucher_amount`, pesos above 0, default 20,000.00): nobody approves above it, for a claim or an RA request, also
    when they confirm, and neither does auto-approve.
  - Above **double the BOS amount** the person is asked first ("BOS says ₱600.00 and you typed ₱6,000.00. Approve it anyway?"); with no BOS
    amount, above the pieces × `bos_max_price_per_pc`. The server asks (422 with `confirm: true`) and takes the same call with `confirmed: true`;
    the approval's history line then says "Asked about this amount, and confirmed it." (staff only). It asks last: a yes skips no other rule.
  - Most pieces in one request (`max_claim_pcs`, 1 to 100,000, default 3,000 = 100 trays): filing and Fix and resend, customers and staff. The RA
    app may send any number (its amount is still limited).
  - A new limit counts from the next action; what is already filed or approved stays.
- Auto-approve (the system, in `CheckDrInErp`): a claim whose pieces match BOS (`erp_status = ok`) is approved with the BOS
  amount and no one needs to act, unless someone has already endorsed it or the amount is over the `auto_approve_limit`
  setting. That setting is an optional cap: 0.00 (the start) means no cap of its own (the highest voucher amount above still counts). The customer's BOS code must also be **confirmed**
  (slice 15b: `bos_code_status = confirmed`, see Customers); until an admin confirms codes (15c) nothing is auto-approved. Nor is a delivery that was over 180 days old
  by BOS's date on the day it was filed, whatever date was typed and whoever filed it (QA-24, user's OK 2026-12-24): the history says why.
  With `auto_approve_on` off (pilot part 6, user's OK 2026-12-27) nothing is auto-approved; turning it on again approves nothing that was
  already waiting with a match, so no batch of vouchers is made at once. A claim over the cap, or at `price_check`, takes the normal path.
  A person's action wins (QA-02, 2026-12-24): the job writes a claim's BOS result only if the claim is still `filed` and unchanged since
  the job read it. A reject, return or endorse made while BOS is read stays as the person left it, with no BOS result or history line; a
  claim still waiting is read again on the next run.

## Proof photos (slice 4d-1, user's decisions 2026-12-22)
- A new request needs at least one photo or PDF as proof. Only the filing form checks it: each file is its own call after the request is
  saved (`POST /api/requests/{id}/photos`, one file a call), so the server cannot refuse a request that has none. The AS sees "no photos"
  and can return it. This applies to customer filing too (slice 33). Fix and resend needs one file left, kept or new (slice 4d-3, user's OK 2026-12-23).
- Files: JPEG, PNG, WebP or PDF, at most 6 per request, 2 MB each (the PHP upload limit; the hosting's is unknown). The browser scales a photo
  to 1600 px on its long side and saves it as a JPEG (0.8), because GD is off locally and the server does not resize. The server checks what
  is inside the file, not its name.
- Stored in `storage/app/private/proofs/{request_id}/`, never public; they are served only through a signed-in route. `request_photos`
  keeps the path, the file's name, its type and who added it. A photo writes no `request_events` row (user's decision).
- Who may add: only to a request that is filed or returned, and only `requests.every`, the assigned AS (or any AS for an unassigned RA
  request), or whoever filed it (an AS can file for another AS's customer). The route needs `requests.add`. A customer adds only to their
  own request (`POST /api/my/requests/{id}/photos`, slice 33); `uploaded_by` stays empty, because it points at staff.
- The file is written only after that check, in the same transaction as its row (QA-26): a refusal writes nothing, and a file that cannot be saved leaves no row.
  A staff member adds or removes at most 60 files a minute.
- If some uploads fail after the request is saved, the filing modal offers "Try again" (only the failed ones) or "Carry on without". Skipped
  photos can be added on Fix and resend once the request is returned.
- Removing (slice 4d-3, user's OK 2026-12-23): only while the request is `returned`, by whoever may add to it (the same rule, one method
  `RequestPhotoController::who`), any of its uploaded files. `DELETE /api/requests/{id}/photos/{photo}` (`requests.edit`) or
  `/api/my/requests/{id}/photos/{photo}` for the customer. The form only marks a file; the removals are sent when the fix is sent, before
  the fix itself (leaving the page keeps every file). The row and the file are deleted for good, with no history line (as for adding).
- Seeing them (slice 4d-2, `requests.view`): the Proof section of the request screen lists the files (`GET /api/requests/{id}/photos`) and
  `GET /api/photos/{id}` sends one, inline and with `nosniff`. Same visibility as the request itself: `requests.every` sees all, otherwise
  only the requests assigned to the person (`VoucherRequest::mine`); a hidden one is an empty list, or a 404 for the file. Not cached by the
  browser (user's decision: the app-wide `no-store` stays, so a photo is fetched again on every open). The list also gives `source = drive`
  rows with `drive: true` (slice 12c: an old form photo still in Google Drive, `path` = its Drive file id; never removable). The file route sends a `drive` row as
  Drive's 1,600 px JPEG, kept at `proofs/{request}/drive-{file id}.jpg` from its first open: until then it answers 202 "Loading photo…" and
  fetches it **after the response** (`defer`; user's OK 2026-12-23 that this keeps the no-outside-call rule), one fetch per file at a time
  (file-cache lock); a failed fetch answers 404 "Photo unavailable" for 10 minutes. The screen asks again every 1.5 s, up to 5 times. Only
  opened photos are kept; the rest stay only in Drive. Customers never see imported requests, so their routes are unchanged.
- Left out: thumbnails, arrows between photos in the viewer, the 3-step wizard for staff (a customer has it on a phone since slice 33).

## Vouchers (slice 7, user's decisions 2026-12-21)
- One voucher per DR, one DR per voucher. The code is built from the DR: the site letters before `BDR` or `DR`, then the
  DR's number padded with zeros to 6 digits (`MADBDR0000004902` -> `MAD004902`, `DDSDR0000024662` -> `DDS024662`,
  `DR0000004280` -> `DR004280`). This is the form the old codes already use in Shopify (checked live). BOS has no
  duplicates under it: all 94,722 DRs give distinct codes. A DR with no number (empty, `VICBDR`) gets no code: the voucher
  is `failed` and is not retried. Trim spaces first (some BOS DRs end with one).
- Job `CreateShopifyVoucher` (scheduler, every minute) turns each `approved` request into `issued`: it asks Shopify for the
  code first and creates it when there is none (amount = `amount_approved`). A code that already exists is never created twice. It is linked only
  when it is for this customer alone, for the same amount, unused and active (QA-19, user's OK 2026-12-24: a code made by hand for somebody else must
  never be mailed to this customer). Anything else, or what Shopify does not say, is a failure that says why ("The code MAD004902 is already in Shopify,
  but for another customer. Check it in Shopify."); once staff put it right in Shopify, the next try links it.
- A customer with no Shopify ID is matched by email in Shopify (a read) and the ID is saved on the customer. No match =
  the voucher fails with "not found in Shopify" and is retried, so adding them in Shopify fixes it.
- Failure (Shopify refuses, times out, customer missing): voucher `failed` with the error, request stays `approved`,
  event `code_failed`, written again only when the reason changes. Tried again after 15 minutes, and after 5 tries every hour until it works
  (QA-18, user's OK 2026-12-24); new requests go before retries. A DR with no number is not tried again: an admin rejects the request.
- Staff see it (QA-18): the Dashboard says how many approved requests have had no voucher for 30 minutes or more, and how many mails keep failing (5 tries
  or more, 7 days); Requests has a **No voucher** choice while there are some (approved, not imported); the request itself says why. No button to retry by hand.
- A DR or code that is already another request's voucher (QA-01, QA-05, user's OK 2026-12-24): the voucher cannot be saved, so the
  request is **covered** by the request holding it (`approved` -> `covered`, event `covered` by the system: "Covered by RTV-...: this
  delivery already has its voucher.", the ticket, never the code). Two approvals of one delivery in the same minute end this way: the
  earlier approval (`approved_at`, then id) gets the voucher. It never holds up the requests behind it. A run is `failed` only when nothing
  in it succeeded (user's choice); otherwise `done`. Its counts: created, adopted, covered, failed.
- Looped Shopify writes are allowed here only up to 10 codes a run (user's OK, 2026-12-21). Nothing else is bulk.
- Customers never see the code in Vouchify until the voucher is `active` (the email, slice 8).
- Usage (slice 9, user's decisions 2026-12-21): job `SyncVoucherUsage` (scheduler, every hour, reads only) asks Shopify for the
  usage of **every** `active` voucher, oldest `checked_at` first, 100 codes a call, 2 seconds apart (QA-16, user's OK 2026-12-24). It starts
  no new call after 5 minutes (45 seconds when an admin pressed Run now: a queue worker stops a job after 60); the rest go first next hour.
  Orders of used codes are looked up 25 at a time. A code with
  `asyncUsageCount` of 1 or more makes the voucher `used` (`used_at`, and `used_order_name` when the newest order that used
  the code is found; best effort, Shopify only shows recent orders) and the request `issued` -> `used`, with a `code_used`
  event. A code Shopify no longer knows stays `active` with the error saved. A Shopify failure changes nothing; the next hour
  retries. Once used, a voucher never goes back. Customers are not emailed about it.
- Vouchers screen (slices 26a and 26b, `vouchers.view`, user's decisions 2026-12-22): `GET /api/vouchers` lists only `active` (shown as Ready) and `used` vouchers of
  requests that are not deleted; a pending or failed one has no code to hand out. Who sees which: `requests.every` (Admin, Logistics) sees all, anyone
  else only the vouchers of requests they may see (`VoucherRequest::mine`, as the request list); the status totals are scoped the same way. The three
  totals (All issued, Ready to use, Used: amount and count) follow the search, so they always match the list. Search covers code, customer name, email and
  the order that used it. A used voucher whose order Shopify no longer shows (`used_order_name` is best effort) shows "Used" with the date and no order.
  The code is shown to staff only, here and in the drawer; **Copy code** is always there, **Resend email** only for a Ready voucher on an `issued` request
  to someone with `vouchers.resend` (the route of slice 18b decides the rest). The page never calls Shopify.
  **Needs a look** (user's OK 2026-12-25; by amount only, not per piece, which would join every row): a Ready voucher at or above the `voucher_flag_amount` setting
  (pesos above 0, default 20,000.00, Settings, Approvals) that nobody has marked yet. `GET /api/vouchers` counts them in its totals query (`counts.flag`, 0 extra queries),
  `?status=flag` lists them, each row has `flag` and `looked`, and the answer says `flag_from` and what this person `can` do. Everyone who sees Vouchers sees the flag;
  only `vouchers.check` (Admin) marks one, with `POST /api/vouchers/{id}/check`: it writes `looked_by` and `looked_at` on the voucher (not `checked_at`, which is the usage
  sync's) and the audit line `voucher.checked`. The voucher stays Ready and usable, nothing goes to Shopify; it only stops counting. A used, pending or failed voucher, one
  below the amount (also after the limit is raised) or one already marked answers 409. Vouchers from the old sheet import are included: nothing is blocked or turned off here.
  Filters (26b): `?customers=` (up to 50 ids; the rest are ignored, junk is dropped), `?days=7|30|90` ("the last 7 days" is today and the 6 days before, in
  `Asia/Manila`; any other number means any time); they join the search in narrowing the three totals. The Customer picker (`GET /api/vouchers/customers`)
  lists the customers that have a voucher the person may see, by name, 30 at most, with what each can still use (`active` amounts) and how many vouchers; typing
  narrows it by name or email. By customer (`?view=customers`) gives one row per customer, with their vouchers under the status and filters in force: how many,
  the total, what is usable and what is used; biggest usable first, then biggest total, 10 a page. Opening a group reads that customer's tickets
  (`?customers=ID&per=50`), the newest 50: a customer with more says so and points to the List view, where more can be read page by page.

## Customer emails (slice 8, user's decisions 2026-12-21)
- Job `SendRequestEmails` (scheduler, every minute, at most 10 a run) reads `request_events` and mails the customer: `filed` -> received
  (customer-filed only), `returned` -> returned (the remarks, and a button to the request screen for Fix and resend; a Google Form request is told to file again), `rejected` -> rejected (the reason), `code_created` -> voucher (code and
  amount), `photo_asked` -> photo (only while still filed; a button to the request screen, or reply with the photo). Approval alone sends nothing: the voucher email follows within a minute. Endorse, send back, fix, reopen send nothing.
- No controller sends mail. `request_emails` (unique `event_id`) means an event is mailed once. A failure keeps the error and is tried again after
  15 minutes, and after 5 tries every hour until the event is 7 days old, so a mail outage loses nothing (QA-17, user's OK 2026-12-24).
  An event never tried is not mailed after 2 days, and `source = import` requests are never mailed by the sheet copy, only for a person's Resend, or a return, disapproval or voucher made here (Requests, Google Form requests).
- Voucher mails go first, then what was never tried. A late mail that is no longer true is not sent: a returned or rejected request that has moved
  on since, a voucher already used. At most 200 an hour: InMotion's shared plans refuse mail above 250 an hour, and password codes and invites,
  which this count leaves out, need room too.
  The voucher mail sets `vouchers.emailed_at`; every send writes an `emailed` event.
- From `MAIL_FROM_ADDRESS` (cPanel mailbox). Short and direct: instructions only where needed (reply to this email). Never says BOS or ERP.
  The hero image per kind (`resources/mail/hero-*.png`, source `hero-source.html`) is embedded in the message, so no public address is needed.
- Resend (slice 18b, `vouchers.resend`, Admin and Account Specialist; user's decision 2026-12-22: imported requests are allowed): the button
  **Resend email** sits on the request screen and in the Vouchers page's drawer (slice 26a). `POST /api/requests/{id}/resend` sends nothing: it writes one
  `email_resent` event, and `SendRequestEmails` mails the voucher (same code and amount) within a minute. Allowed only for a request the
  person may see that is `issued` with an `active` voucher and has no earlier resend still waiting (a resend that kept failing stops
  blocking after its 5 attempts or 2 days). A used or failed code is never sent again. The sheet import's own rule is unchanged: imported
  requests are never mailed on their own, only when a person clicks Resend, or returns or disapproves one here.
- Left out: the "Shop now" button (no public store address yet), an animated egg, Filipino copy.

## Test email (user's OK 2026-12-27)
- Settings, General: `test_mail_on` (off by default) and `test_mail_to`. While on, **every** email Vouchify sends (customer mails,
  invites, password and sign-in codes) goes to that one address only, with the subject "[TEST, for <real address>] …". It works on
  every server, the live one too. One listener on Laravel's `MessageSending` does it (`AppServiceProvider`), so a new mail is covered.
- The switch opens a popup that asks for the address and lists what to remember; it starts on Save. It cannot be on without an
  address (422), and if it somehow is, sending fails and nothing goes out.
- A redirected email counts as sent: it is not sent again after the switch goes off, and History and the API log still name the
  customer. Shopify codes and sheet writes are not affected.

## Notifications: the bell (slice 27a, user's decisions 2026-12-22)
- A notification is never stored as its own row: it is a `request_events` row, read through the person's own view of requests (`VoucherRequest::mine`, so an
  Account Specialist hears only their own requests and the unassigned RA ones). Never one about the person's own action (`actor_type = staff` and `actor_id` = them),
  newest 20, from the last 6 days (`App\Support\Notifications`). Who hears what is decided there by permission, never by role name: the **Account Specialist list**
  is for someone who holds `requests.view` and `requests.endorse` but not `requests.every`; the **Logistics list** (27b) is for `requests.view`, `requests.approve` and `requests.every` but not
  `requests.endorse`; the **Admin list** (27c) is for `endorse` and `every`; the **customer list** (35) is for a signed-in customer while the Customer role holds `requests.view`. `/api/me` `bell` says whether a person has one.
  Someone who holds `requests.every` hears every request; anyone else only their own.
- The Account Specialist hears: `filed` ("New request from NAME", or "New from RA: NAME" for an RA request), `fixed` ("NAME fixed RTV-..."), `sent_back` ("Logistics
  returned RTV-...", with the remarks), `approved` by a person ("RTV-... was approved", with the amount) and `approved` by the system ("was auto validated"). Not endorsements,
  covers, voucher codes, emails or imports.
- Logistics (27b, user's decisions 2026-12-22) hears only `endorsed`, and the words follow where the request is now: still `endorsed` = **Ready for a DR check**; `approved`, `issued` or `used` = "RTV-... is approved";
  `filed` (sent back) or `returned` = "RTV-... went back for a fix"; `rejected` or `covered` = not shown (nothing is left to do). Only the latest endorsement of a request counts, so a request sent back and
  endorsed again is one notice. It does not hear filings, RA starts, fixes or approvals.
- The Admin (27c, user's decisions 2026-12-22) hears the union of the two lists over every request: `filed` (not RA), `fixed`, `sent_back`, and `endorsed` while the request is still endorsed ("Ready for a DR check") or was sent back ("went back for a fix"). Not RA starts, not `approved` (a person's or the system's), not an endorsement approved since (the Dashboard shows approvals), not a closed request, not its own actions; latest endorsement per request. The first build is as `progress.md` proposed; if real traffic makes it too noisy, ask the user before narrowing it.
- A customer (35, user's decisions 2026-12-23) hears only their own requests (not deleted, not `source = import`), never their own action (`actor_type = customer`):
  `filed` by staff or RA "We started RTV-... for you" ("Please check the details and confirm." while an RA request can still be confirmed, else "Nothing for you to do."); `returned` "needs a fix" (the remarks) while still returned, else "was returned to you"; `endorsed`, latest per request,
  "passed the first check" (the detail follows the stage); `code_created` "Your ₱X voucher is ready" with the **crack** action while the voucher is not used; `code_used`
  "Voucher used on order ..." (amount and code); `rejected` "was closed" (the reason) and `covered` "was closed" ("Another request covers this delivery.": a cover sends no email,
  and its note, which names the other request, never leaves); `photo_asked` "needs a photo" while still filed, else "We asked for a photo". Not `approved` (the code follows), fixes, send-backs, BOS checks, emails, code failures, imports.
  The two routes are shared by staff and customers (`auth:web,customer`); who hears what is still decided only in `Notifications`.
- Stored: only what a person has read, on their `users` row (a customer: their `customers` row, the same two columns) (`notes_read_at`: everything up to then; `notes_read_ids`: single ones opened, the newest 50). A person who
  never read anything has the last 6 days unread. `POST /api/notifications/read` takes `{all: true}` or `{id}`; the id is only an event number in that person's own marker,
  so it is not checked against the events (it costs nothing and can only change their own bell).
- **Live updates by polling** (no push: the hosting has no daemon). `bell.js` calls `GET /api/notifications` when the shell starts and then every `notifications_poll_seconds`
  (Settings, General; 15 to 600, default **30**; the server sends it with every answer, so a change reaches open screens on their next check). It runs on every staff screen,
  survives in-place page swaps, and runs only while the tab is visible and the person active (10 minutes idle pauses it, so it never keeps a session alive); a failed
  poll doubles the wait up to 5 minutes. A new unread notification since the last answer makes a toast and one chime; the first answer after a page load only fills the count.
  The pulse (`/api/pulse`) is not used: it stops on screens with no requests and would cost a third query.

## Logging
- Every request state change writes a `request_events` row: who, what, when, from and to stage.
- Everything outside a request (users, roles, permissions, settings, logins) writes `activity_logs`
  with before and after values in `meta`.
- Log rows are never updated or deleted.
- The Guide's seen mark and language are not logged (like the bell's read marker): a person's own view setting.
- **Audit logs screen (slice 23a, user's decisions 2026-12-22).** `/logs` (`logs.view`) lists `activity_logs` and `request_events` together, newest first;
  an entry is `A-<id>` or `R-<id>` (the two tables' ids overlap). `sync_runs` is not listed (Settings, Background jobs shows it). Kind, worked out in SQL from the
  action (`config/audit.php`): `activity_logs` `login*`, `logout`, `user.*`, `password.*` are Users, `role.*` Roles, `setting.*` and `settings.*` Settings, anything else
  (customers, items, issue types, return reasons) System; `request_events` `code_created`, `code_failed`, `code_used`, `emailed`, `email_resent` are Voucher, the rest Request.
  Sign-ins are listed but are not changes, so the four totals leave them out. The sentence of an action is in `config/audit.php`; an action not listed there is shown from
  its name. The Before / After table is read from `meta.before` and `meta.after` (a value, or a list of values) and a request event's stage move. **Never put a secret,
  token or password in `meta`**: it is shown to every admin. The list has no write route: no edit and no delete, for anyone.
- **API log (slice 24a, user's decisions 2026-12-22; the screen is 24b; no Retry, removed by the user 2026-12-23).** `api_logs` holds one row per call Vouchify makes to Shopify, the ERP, email or Google Drive (`google`, slice 12c: one row per photo fetch, after the response),
  written by `App\Support\ApiLog` from the code that makes the call, in jobs only (a page never calls out, so it never writes one). Never updated or deleted, **not even
  after 90 days** (user's decision: it is history). Shopify: `Shopify::graphql()` writes a row per HTTP attempt (a 401 retry is two rows), the token fetch writes
  "Get access key"; each Shopify method names its call, and a job that knows the request calls `$shopify->about($requestId)`. A 200 whose answer holds `userErrors`
  is `ok = 0`. ERP: one row per BOS read, not per request (`CheckDrInErp` per chunk of up to 200 DRs: the count and the first 5 DRs, `request_id` empty; `SyncItems`;
  Settings, Test), not the cosmetic item-name read nor the console commands. Email: one row per mail of `SendRequestEmails` (with its request) and `SendInvites`; the
  recipient's address is stored, the body, the link and the token never. The forgot-password code mail is not logged (it is sent inside a request). What is kept of an
  answer is a summary (status, errors, userErrors, "N rows"), never the rows. Keys, secrets, tokens (`secret`, `token`, `password`, `authorization`, `client_id`,
  `api_key` keys, `shpat_…`) and a customer's Shopify id digits are masked (`•••`) before saving, and each side is cut at 4 KB. A failure outside Shopify keeps only the
  exception's class (a message can carry a host). `status_code` is the HTTP status, null for the ERP and email. A row that cannot be written is dropped: logging never
  fails the call.
- **API logs screen (slice 24b, `api.view`, Admin only by default, user's decisions 2026-12-22).** `/api-logs` lists `api_logs`, newest first; `GET /api/api-logs` takes `?period=1|7|30|all` (24 hours, 7 or 30
  days, everything; default 7), `?system=shopify|erp|email|err` (`err` = `ok = 0`), `?q=` (call, endpoint, request number, and the JSON that was sent, so a voucher code finds its calls) and `?per=` (100, then
  50 more at a time, 500 at most). The four totals look back 24 hours whatever the period is; the chip counts follow the search and the period. `GET /api/api-logs/{id}` gives Sent and Received (as saved: already
  masked) and `user_errors` (a failed 200 whose answer holds `userErrors`). No write route: nobody edits or removes a call, and nothing is pruned. The page only reads; it never calls Shopify or BOS.

## BOS, the company ERP (read-only, connection `erp`)
- Never write to BOS. Item names come from the BVAP view `vw_items_dbase` (connection `bvap`, read-only),
  matched on `i_bositemcode` = `dr_item_code`, field `i_ebtitemdesc`.
- Table `net_delivered`: one row per SKU line of a DR (a SKU can repeat). Key `dr_no`. One DR = one customer in
  practice (2 exceptions exist). BOS holds yesterday's data: today's DRs are missing until its next sync.
- Join on `dr_no`. Never match `dr_cust_no` to Shopify.
- **The check** (job `CheckDrInErp`, never moves a stage). The customer does not name a SKU. A claim **matches** when its
  pieces equal the sum of `dr_ret_pcs` of the DR and that sum is above 0. Result in `erp_status`:
  `ok` (match: auto-validated), `no_match` (DR found, pieces differ or no returns), `no_data` (DR not in BOS: wrong
  DR or not synced yet), `price_check` (match, but a line's amount per returned piece is over the limit).
  Only `ok` is auto-validated; the others wait for the AS, who returns it or endorses it to Logistics, who set the amount.
- The claim's amount hint is the sum of `dr_ret_amount` (= `dr_ret_qty` x `dr_unit_price`); only the lines with
  returns are copied into `request_lines`. `dr_ret_amount` on a per-piece item can carry a tray price (BOS data error),
  hence the price limit.
- Customer code and a delivery date that differs from BOS are recorded in the event only; they never block.
- Settings (`settings` table; the Settings screen, or `php artisan vouchify:set-setting`; one rule list, `SettingRules`):
  `bos_price_check_on` (default on), `bos_max_price_per_pc` (default 50.00), `bos_recheck_times` (default 08:00 and
  13:00), `bos_recheck_days` (default 7). New claims are checked within a minute; `no_data` and `no_match` claims
  that are still filed and younger than `bos_recheck_days` are rechecked once a recheck time has passed.
- A DR is found from the Shopify order reference (CRS number) through the BOS remittance API (slice 34c, see Orders, Deliveries).
  One CRS order can have several DRs.

## Items (slice 19, user's decisions 2026-12-22)
- Items are a **read-only** copy of the BOS item master (view `vw_items_dbase`, connection `bvap`): no Active or Inactive, no edit code, no
  edit route. `items.view` (Admin only by default) is the only code. The key is the BOS item code (`i_bositemcode`), the code that
  `request_lines.item_code` holds; the readable EBT code is not stored. 699 items on 2026-12-22, all active in BOS.
- Job `SyncItems` (scheduler, nightly 02:30; by hand `php artisan vouchify:sync-items`) reads the view once and upserts `items` (`name` =
  `i_ebtitemdesc`, `type` = `i_class` without `TE_` in words, `unit` = `i_uom`, `pcs_per_unit` = `i_pcsperuom`, `synced_at`). It keeps an
  item that left the view and writes a `sync_runs` row (`items`). The screen (19b) never reads BOS.
- The screen (slice 19b, `GET /api/items`, `items.view`): the claim numbers per item come from `request_lines` of requests that are not rejected,
  not covered and not deleted, counting only lines with returned pieces (as the Dashboard's "Which eggs"). **Claims** is the number of such
  requests with a line for the item, **Pieces** the sum of those lines, **Last claimed** the newest such request's filed date. **Amount** adds the BOS
  `request_lines.amount` of those requests that are `issued` or `used` (a voucher covers a whole request that can hold several items, so BOS's per-line
  amount is the only split; an amount Logistics typed differently is not reflected). The Claims total counts a request once, even with several
  items; the Items, Pieces and Amount totals are sums over the items. The numbers are system-wide: only whoever holds `items.view` sees them.
- Sync from BOS (slice 19c, permission `items.sync`, an extra of the Items page, Admin only by default; user's decision 2026-12-22): the button
  in the page header. `POST /api/items/sync` reads nothing: it writes an `item.sync_requested` log row (who) and puts `SyncItems` on the queue
  (the cron's `queue:work --stop-when-empty` runs it, so within about a minute; the nightly 02:30 run is on the queue too). A second click within
  60 seconds (a file-cache lock) answers 202 `queued: false` and writes nothing. The page then looks at `GET /api/items` every 10 s, for 2 minutes
  at most, until a newer run has finished: "Items are up to date" or "The sync failed". `GET /api/items` carries `run` (`status` and `at` of the
  last `items` run in `sync_runs`) and `can.sync`. A failed last run shows in the footer: "The last sync failed. Try again." The job tries once.
- Latest claims (`GET /api/items/{code}/claims`, `items.view`): the newest 5 requests that count for the item (same rule as the numbers), each with
  its ticket (a link to the request), customer, pieces and stage chip. A request that holds the item on two lines is one row.

## Money
- DECIMAL in the database, never float. No float arithmetic in PHP either.
- Price per piece = `dr_unit_price` x `dr_net_qty` / `dr_net_pcs`, per ERP line.
  Never assume pack sizes.
- Voucher amount = claimed pieces x price per piece, rounded to 2 decimals.
- Returns already in the ERP: use `dr_ret_amount`.
- Time zone `Asia/Manila`.

## Customers
- One customer row per mother branch, keyed by email. Shopify customer IDs are stored as text.
- Customer names (`name`, `first_name`, `last_name`) are stored in capitals by every writer (filing, RA, Shopify refresh, import).
- Filing creates a customer from the typed name and email when none matches. That row has no Shopify ID yet: the
  Shopify customer list is the real masterlist, and the sync (slice 11) matches it by email and fills the ID.
  BOS codes are mapped after that.
- Customer list (slice 11a, user's decisions 2026-12-21): job `RefreshShopifyCustomers` (scheduler, nightly 02:00; by hand:
  `php artisan vouchify:refresh-customers`) copies Shopify customers changed since the `shopify_customers_since` setting, 10 pages
  of 250 a run at most. Match by Shopify ID, then by email (links a customer staff filed earlier and keeps the typed name), else
  adds a row. `first_name`, `last_name`, `name` (first + last, else the email) and `store_code` (the default address's company, null
  when there is none) come from Shopify and replace what staff typed. No email = skipped; a clash (the email belongs to a
  row with another ID) leaves both rows alone; nothing is ever deleted. Phone is not read: the app is not approved for it.
  Loaded 2026-12-21: 1,961 customers (about 2k in the store).
- BOS codes (slice 15a, `customer_bos_codes`, columns in `docs/vouchify-phase1.md`): `php artisan vouchify:backfill-bos-codes` reads BOS
  (one query per 200 DRs) for the DRs of `source = import` requests and adds the DR's `dr_cust_no` to that request's customer as an
  unconfirmed `history` code. Re-runnable (a code already there is kept). A code seen under two customers, or a DR with two codes, is
  reported and not written. Nothing checks or blocks on these codes yet (15b). Loaded locally 2026-12-21: 228 codes for 206 customers
  from 5,552 DRs (1,819 not in BOS: mostly SI numbers); 4 clashes left for an admin.
- Code check (slice 15b, in `CheckDrInErp`, never blocks): the DR's `dr_cust_no` against the customer's codes gives
  `voucher_requests.bos_code_status`: `confirmed` (one of the customer's codes, confirmed by an admin), `unconfirmed`, `unmapped` (the
  customer has no codes), `mismatch` (the customer has codes, not this one), or null (no BOS row, or no code on it). Only `confirmed` can
  be auto-approved; the others take the AS then Logistics path. Filing is never blocked because BOS is read by a job, not a page. A claim
  already held is picked up again by `CheckDrInErp` once its code is confirmed (15c, below). The request screen notes the code next to the BOS code.
- Managing codes (slice 15c, `customers.edit`, user's OK 2026-12-22): on the Customers screen a row opens a drawer with the customer's codes.
  An admin adds a code by hand (`source = manual`, starts unconfirmed), confirms or unconfirms it, or removes it (two clicks). A code belongs to
  one customer: adding one that another customer holds is refused naming that customer, so a clash is settled by removing it there and adding
  it to the right one. Every change is in `activity_logs` (`customer.code_added`, `code_confirmed`, `code_unconfirmed`, `code_updated`,
  `code_removed`, before and after). `CheckDrInErp` also re-checks an `ok` claim that is still filed, not endorsed, and whose BOS code is now
  confirmed for its customer (so the cap and "never RA" still apply); an endorsed claim is left to Logistics. Removing a code does not change
  claims already marked `confirmed`. The routes can also set `branch_name` and `is_mother`; the screen does not yet.
- BOS codes start empty and are mapped later. Unconfirmed code: accept the request, flag it,
  never auto-approve.

## Old data import (later)
- Google Sheet, ~6.6k rows since Nov 2024.
- Re-runnable: upsert on `ticket_no`, no duplicates. Keep `customer_ID` as text.
- Column mapping and the data checks it must report are in `docs/vouchify-phase1.md`.
- Source (user's decisions, 2026-12-21): the live Google Sheet, tab `Form Responses`, read only through the service account
  (`config/sheets.php`, `VOUCHIFY_GOOGLE_SHEET_ID` in `.env`, the sheet shared with the key's `client_email`). The old form keeps
  running beside Vouchify, so 12b syncs on a schedule (switch `sheet_sync_on`), only touching `source = import` requests.
- A DR's expected pieces and amount are the sums of `dr_ret_pcs` and `dr_ret_amount` over all its SKU lines.
- Dry run (slice 12a, `php artisan vouchify:import-sheet --dry-run [--file=export.csv]`): writes nothing; prints the distinct
  values and the problems, and the problem rows go to `storage/app/private/import-dry-run.csv`.
- Import (slice 12b-1, `php artisan vouchify:import-sheet`, user's decisions 2026-12-21): `SheetImporter` upserts on `ticket_no`;
  `voucher_requests.row_hash` (the sheet row without `sync_status` and `last_sync_check`) skips unchanged rows. A Vouchify request
  with the same ticket is never touched; the sheet wins over `source = import` requests. Stage: approval "Disapproved" -> `rejected`;
  approval starting "Approved" (never merely containing it) -> `issued` when the old Shopify
  code is linked (a voucher row), else `approved`; checker "Return To Maker" -> `returned`; approval "Return to Maker" with the checker
  not returning -> `filed` (Logistics sent it back to the AS); checker Endorse -> `endorsed`; else `filed`. A voucher is made only when the
  row has a Shopify discount id and a code, one per code, per DR and per request (a repeat stays a request with the flag
  `voucher_not_created`).
- **The sheet never takes a request backwards** (pilot part 1, user's OK 2026-12-27): a request with a voucher (`issued`, `used`) keeps
  its stage, an approval is never undone (a later "Disapproved" or Pending is ignored), and Pending never moves one back to To verify;
  only Logistics' "Return to Maker" does. A refused move brings none of its endorsement, approval or remarks with it, the other cells
  still copy, and the history says "(it says ...; kept as ...)". A blank cell never empties an approved or voucher amount, and once BOS
  was asked its figure (`amount_computed`) stays. `sheet_code` keeps the row's `voucher_code` (rows copied earlier get it on the next
  run, with no history line). `row_hash` is set only by the sheet copy, so it marks a request as from the Google Form.
  While the sheet switches are off, imported requests are never BOS-checked, never given a new code and never mailed (Requests, Google
  Form requests, says what changes while they are on). Unknown customers are created (Shopify ID as text, left empty when
  another customer has it); unknown AS and approver emails become inactive users (roles Account Specialist and Logistics, activated
  in slice 14). A row with no ticket or a bad email is skipped and counted. The old photo links stay in the `imported` event; slice 12c-1
  links each `DocId` as a `drive` photo (new rows on import, older ones once with `php artisan vouchify:link-drive-photos`, no Google call). Issue types are the sheet's: Returned breakages, Un-served, Wrong SKU delivered, Underweight, Others
  (`breakages` switched off, not deleted).
- Sync (slice 12b-2, user's decisions 2026-12-21): job `SyncSheetRequests`, scheduler every 5 minutes, runs the same importer. Off until
  `php artisan vouchify:set-setting sheet_sync_on on` (default off; 1 query and no Google call while off). A run that created or
  updated nothing writes no `sync_runs` row; a Google failure is one failed row and the next run retries. A request already `used`
  never goes back to `issued` when its sheet row is edited. Rows removed from the sheet leave their request in place.
- **Write back** (pilot part 2, user's OK 2026-12-27; `SheetWriter`): with `sheet_two_way_on` (off by default) and `sheet_sync_on`,
  the same job then writes what Vouchify did to the request's row. Only requests with `sheet_state = due` (`sent` once written, null
  when the old app moved it last), only rows already there, only status cells: `checker_status`, `approval_status`, `rtm_remarks` (why it was
  returned), `remarks` (Logistics' reason when sent back or disapproved; it stays after that, and is cleared when the request is reopened),
  an empty `endorsement_date`, the four edited values (`type_of_concern`, `order_reference`, `si_date`, `qty` and `total_egg_in_pcs`;
  `sheet_edited` until written, and the copy does not take them back meanwhile), and on an approval its date, approver, amount, code, discount id and the two activation times. To
  verify = Pending/Pending (with a reason: Logistics' "Return to Maker"), returned or covered = "Return To Maker", endorsed =
  "Endorse", rejected = "Disapproved". "Approved" is written only once the voucher exists, and never taken back. Text is written raw,
  never as a formula. A row that changed and was not copied yet waits for the next run. Both sides moved it: Vouchify wins and is
  written again (also over a stale copy AppSheet saved), except that an approval the old app made wins. A failed write is a failed
  `sheet_write` row and is tried again. `php artisan vouchify:preview-sheet-writes` lists the changes and writes nothing.
  The service account needs edit access.
- Values in the sheet (2026-12-21, 5,563 rows): `type_of_concern` RETURNED BREAKAGES 5,523, UN-SERVED 20, WRONG SKU DELIVERED 15,
  UNDERWEIGHT 5; `checker_status` Endorse, Return To Maker, Pending; `approval_status` Approved, Pending, Return to Maker; `unit` PC only.
  Old rows hold a plain SI number (e.g. `273638`) in `si_number`, not a DR: 1,769 rows.

## Orders (slice 34, user's decisions 2026-12-23)
- The Orders page is for customers only, each seeing their own orders (matched on `shopify_customer_id`). Staff and admins get no
  Orders page and no Roles box for it: they have the Shopify admin.
- Orders come from Shopify, copied by the job `SyncShopifyOrders` (34a, read only), never read inside a page. Copies are never deleted.
- How far back (slice 34h, user's decisions 2026-12-23): `orders_history_months` (2 to 36, default 3) or `orders_history_all` (every order
  since 2021; the months are ignored), on Settings, Background jobs. The job fills older orders over its runs and every 15 minutes until done;
  a new reach starts the fill again; lowering it hides nothing. Past 60 days needs `read_all_orders` (granted 2026-12-23, docs/shopify.md);
  Settings shows what the latest Shopify Test reported. The Orders page shows a customer's newest 200 kept orders; the browser gets no SKU.
- Search (slice 34s): `?q=` over every kept order of the customer (or the previewed one): order number (a leading # is dropped), an item name,
  or a Vouchify code used on it; any letter case; % and _ are literal. The box shows once the customer has more than 8 orders.
- Settings: `orders_sync_on` (default on; off: no Shopify call) and `orders_sync_minutes` (15 to 1440, default 60: the wait between runs;
  the scheduler wakes the job every 15 minutes).
  Both are on Settings, Background jobs (34a-2); its **Run now** skips the wait, never the switch, and is refused while the sync is off.
- Steps (34b): Placed, Packed (paid), On the way (fulfilled), Delivered (the **first** DR BOS received, slice 34c: an order often arrives
  in parts, each its own DR, and the first is when eggs arrived). Shopify has no delivery event. **Report a problem** shows once an order is fulfilled.
- Report window (34b, counted from delivery since 34c, user's decision 2026-12-23): settings `report_window_on` (default on) and
  `report_window_days` (default 7, 1 to 365), on Settings, General. The button shows until the **latest** DR's received date + the days (a later
  part can have broken eggs too); while no DR date is known and the order is still being looked for (under 60 days since shipping) it shows; an
  order BOS never had counts from the shipping. Off = no time limit. The button also needs the Customer role's `requests.add` and no open
  request on the order. The window only hides the shortcut: the File egg still files at any time.
- Deliveries (slice 34c, user's decisions 2026-12-23): job `SyncOrderDrs`, hourly, only reads. The BOS remittance API (Azure API Management,
  `services.azure_ra`: `AZURE_RA_BASE_URL`, header `Ocp-Apim-Subscription-Key` from `AZURE_SUBSCRIPTION_KEY`) needs `$filter`:
  `po_no in ('CRS…',…)` (`eq` for one; `$select` breaks `in`); it answers a plain JSON array, one row per sales invoice with `pO_No` and
  `dR_Number` (`uuid` changes every call). 25 orders a call (50 has hit its 30 s timeout), 200 a run; a failed call is left for the next run.
  It is about a week behind the shipping (a DR appears once invoiced). Then one `net_delivered` read gives each DR's received date and
  delivered value (`dr_unit_price` × (`dr_net_qty` + `dr_ret_qty`)); a date after today is not a delivery yet.
  An order is asked from 3 days after shipping, every 6 hours, until **complete** (delivered value ≥ 99.5% of the Shopify subtotal; quantities
  cannot be compared: BOS counts pieces) or 60 days after shipping; an order never asked is asked once, however old. Setting `drs_sync_on`
  (default on) on Settings, Background jobs; **Run now** skips the 3-day and 6-hour waits, never the switch. Settings, Connections has a
  **BOS order API** card with Test (one order that does not exist).
- Quantities show as Shopify units ("Medium 30s × 25"), never as pieces: Shopify SKUs are not BOS item codes.
- Cancelled orders are kept in `orders` and hidden on the page.
- Report a problem fills in the order number ("We fill in the order number for you"); the form then lists the order's DRs (Requests,
  "Which delivery?", slice 34d).

## Customer preview (user's decisions 2026-12-23)
- One tester customer account (setting `preview_tester`, default `systembfpartner@bvapcloud.com`) can switch to see one real customer's
  Orders, Vouchers and Requests (list, request screen, history, photos, Home), to check how the customer pages look with real data.
  The admin sets it on Settings: `preview_on` (default off) and `preview_customer` (an email, or empty). No terminal is needed (cPanel).
- Read only: every write (filing, Fix, photo upload) still acts as the tester's own account, so the previewed data cannot change.
  While previewing there is no Report a problem and no Fix; the File egg still files for the tester's own account.
- The switch lives in the tester's session. Turning `preview_on` off or changing either email in Settings drops it on the next page.
- Each switch on and off is logged (`customer.preview_on`, `customer.preview_off`, with the previewed customer).
- Nobody else, staff included, can switch.

## Open: do not decide these silently
When a task touches one, stop and ask. Once answered, move the rule into a section above and delete it here.
- **AS per customer.** Is each customer assigned one fixed AS?
- **Returned-request reminder.** 14 days is a suggested default, kept as a setting. Confirm.
- **System modules (slices 18 to 24, asked 2026-12-22).** Answer the one that touches the slice you start:
  - *Settings (20), answered 2026-12-22:* none of the extra fields are real yet (see Roles, Settings screen); the save bar replaces save on blur;
    Test and Run now queue a job (slice 20b, built). Still open: the returned-request reminder (item above).
  - *Users (21), answered 2026-12-22:* both ways. 21a keeps the admin typing the initial password. 21b adds "Email an invite" and
    "Send a password reset link" (token table or columns, public set-password page, mail job) and needs its own plan. Link lifetime
    (user's decision, 2026-12-22): 7 days by default, an admin setting `invite_valid_days` in Settings. Still to confirm: the old
    password is kept until a new one is set.
  - *Audit logs (23), answered 2026-12-22:* merged list, sign-ins under Users, kinds as in Logging above, `sync_runs` left out. No export (23b removed by the user, 2026-12-23).
  - *API logs (24), answered 2026-12-22:* never deleted (no prune job); ERP: one row per BOS read; the recipient address is stored. Built as 24a (the table and the
    writers, see Logging), 24b (the screen, `api.view`). No Retry: 24c was removed by the user (2026-12-23); the API logs are a log only.
- **Role views (slices 25 to 35, asked 2026-12-22).** Answer the one that touches the slice you start:
  - *RA records (28):* list only RA requests Vouchify made, or also RA returns that made no request (needs RA to send them)?
  - *Customer sign-in (30):* answered 2026-12-22, see Roles. The Customer role exists (slice 22a) and its three boxes are editable on the Roles screen.
  - *Customer filing (33):* answered 2026-12-23, see Requests ("A customer files their own").
  - *Orders (34):* answered 2026-12-23, see Orders. The BOS API was answered 2026-12-23 (slice 34c, Orders, Deliveries).
