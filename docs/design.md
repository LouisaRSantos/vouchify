# Design

The source is `docs/design/prototype.html`, a clickable demo with sample data. Its CSS and markup are the
visual spec. Its JS logic is not: the app uses Blade shells, Alpine and `fetch` to JSON endpoints.

`docs/design/prototype-v2.html` (added 2026-12-22) is the same prototype plus six system modules: Items, Settings, Users, Roles,
Audit logs and API logs (slices 18 to 24 in `docs/progress.md`). For those six screens, and the sidebar and role permissions that
go with them, v2 is the spec; everywhere else the two files are the same. The sections People and roles and Settings below describe
what is built today and are rewritten in the slice that replaces them.

## The rule
The built app must look and behave like the prototype. Any visual or UX difference needs the user's OK
first. "Simpler" or "lighter" is not a reason to change the look. When this doc and the prototype
disagree on a detail, the prototype wins, and this doc gets fixed in the same slice.

**Read the final cascade, not the first rule.** The prototype's CSS is layered: later rules override earlier
ones. Before porting a component, check `<style id="v2">` (titles in Anybody, the phone nav, admin lists)
and the `@media (min-width: 821px)` density block, which also changes base sizes (headings, inputs, buttons).
Then compare a screenshot of the built screen with one of the prototype, at desktop and phone width.

## Non-negotiables
- The 3D egg on the login page (loaded lazily, see Heavy visuals).
- The "crack the egg" voucher reveal (built, slice 32c): ported from the prototype as is; do not change its look or timing without the user's OK.
- The phone nav: the egg dock with the round centre button. **File** for customers, **Find** for staff and admin.
- Admin stays neat but on-theme, with the clean phone lists for vouchers and customers.
- UX is never sacrificed for looks. If a prototype detail hurts usability (contrast, tap size, readability),
  raise it with the user. Do not copy it silently and do not drop it silently.

## Colours (light / dark, via `light-dark()`; a theme toggle sets `data-theme`)
| Use | Value |
| --- | --- |
| Yolk: actions, eggs, active nav | `#ff9a00` (shadow `#e98300`, glint `#ffc877`) |
| Coral: vouchers | `#ff8391` |
| Ink | `#2b1a0d` / `#f8f1ea` |
| Page | `#f6f3ef` / `#1b1410` |
| Card | `#fff` / `#2a2019` |
| Soft panel | `#fbf2e5` / `#3a2c21` |
| Muted text | `#6f5d50` / `#cbbbad` |
| Sidebar tray (final cascade: cream porcelain, not brown) | grain over `#efe8df` to `#e8dfd4` / `#251c16` to `#1e1611` |
| Error | `#b3261e` / `#ff9c8d` |

Admin surfaces: compact, bordered, quiet. In light mode they use near-neutral greys, so colour is left to
status and actions. Copy the exact admin values from the prototype CSS.

## Fonts
Anybody for the logo and headings (weight 900, width 140%). Plus Jakarta Sans for everything else.
Self-hosted, Latin only, preloaded. No Google Fonts request. Base size `clamp(16px, 11px + .33vw, 26px)`.

## Layout and navigation
- A role's pages come from its permissions, never from its name. The list lives in `config/pages.php`; a page
  shows in the nav only once its route exists. `GET /api/me` returns the nav and the account; the Blade shell has no data.
- The account menu (avatar button) follows `docs/design/account-menu.html` (`.acct`, user's request 2026-12-27; it replaces the prototype's pop-up):
  one header row (avatar, name with a role tag, email under it), **Theme** (three icon buttons: Light, Dark, Auto; Auto follows the device and is the default),
  **Sound** (a switch), **Install Vouchify** (a "New" tag), a divider, **Guide**, **Privacy policy**, a divider, **Log out** in red. 256 px wide with 36 px rows,
  sizes in px as in the mockup; at 820 px and under a full-width bottom sheet with 44 px rows. Colours come from the theme tokens. The theme choice is
  kept in the browser (`localStorage` `vouchify-theme`, no query) and applied by a head script before first paint.
  The login page stays light in every case, as in the prototype. The store link and Language rows come with later slices. Prototype pages: Home (Dashboard for admin),
  Orders, Requests, Vouchers, Customers, RA records, File a request, Items, Issue types, Return reasons, Settings, Users, Roles,
  Audit logs, API logs (v2; People and roles and Activity of the first prototype are replaced).
- **In-place navigation (slice 16):** a click on a link inside the app marks its tab at once, then swaps only `<main>` for that page
  (**a transition stays under 100 ms**, user's decision 2026-12-24: 80 ms fade-in, none with reduced motion). The page comes from memory when it was fetched ahead
  (`pages.js`, `docs/optimization.md`, Page pattern); one that takes longer than 60 ms shows an outline meanwhile (`#page-sk`: heading, search box, rows; no heading on a phone). Sidebar, bar,
  top bar and menus stay; the address, title, nav highlight and Back / Forward follow. Not swapped (normal load): Ctrl, Cmd, Shift or
  middle click, `target`, `/login`, `/logout`, `/auth/*`, `/api/*`, `/privacy`. Anything unexpected (not 200, a redirect, no `<main id="main">`,
  a failed asset) falls back to a normal load. A screen that goes away must clean up in `destroy()` (listeners, observers; it runs just after the next screen is drawn, so it never resets something the next one uses) and a
  screen that shows requests calls `startPulse()` in `init()` (the router calls `stopPulse()` first). In-app jumps from a script
  use `dispatchEvent(new CustomEvent('go', { detail: url }))`, never `location.assign`. A new shell keeps `<main id="main">`,
  `data-k` and `<title>` (`ShellTest` checks it).
  **Back and Forward** bring back a screen's search, filters, page and scroll; a click on its tab starts it plain. A list screen calls `comeBack(this, ['q', 'page'])` first thing in
  `init()`, before any `await` (`back.js`). Kept in memory only, never in the address or `history.state`: a search can be a customer's name.
  **A screen seen before shows its last data at once** (no skeleton), then the fresh data takes its place (`read`, `docs/optimization.md`, Page pattern); what the person typed meanwhile stays.
- **Desktop (over 820 px):** 5 or more pages gives a collapsible cream sidebar with groups Work, Reference data
  and System (the prototype says more than 5; user's choice, 2026-12-21, so the admin gets it with the pages built so far).
  The active item is a yolk tab with a notch. Four or fewer stay on a top bar. The group headings never shrink (on a short window
  the nav scrolls instead) and sit closer than the prototype's: 0.55 rem above, 0.2 rem below (user's OK, 2026-12-23).
  With the sidebar, a pill sits above the page (`#hub`): the path ("Dashboard / Requests"), which slides up to
  "Search pages" on hover. It opens page search (also `/` or Ctrl+K): the pages by group, arrow keys and Enter.
  The bell sits at the row's right end (slice 27a, see The bell). **More room than the prototype (user's OK, 2026-12-23):**
  1 rem above the pill (prototype 0.6) and 1.25 rem between the pill and the page title (prototype 0.5), so the title does not look cramped under it.
  **Find requests (slice 29):** the page search also finds requests: once something is typed, a "Requests" group lists up to 5 under the pages
  (customer, ticket, status; 200 ms after typing). Arrow keys run through pages then requests; Enter or a click opens `/requests/{id}` (the full page,
  not the popup, which only some screens carry). The placeholder reads "Search pages and requests". A list that marks the current row uses
  `aria-selected="true"` / `"false"` and the CSS matches `[aria-selected='true']`: Alpine leaves the string `"null"` on an attribute that was set and
  then cleared, so a bare `[aria-selected]` would mark every row that was ever selected.
- **Phone (820 px and under):** a top bar (logo, page title, back, bell, avatar) and one full-width bar at the bottom.
  - Customer tabs: Home, Orders, Requests, Vouchers. Staff tabs: Requests, Vouchers, Alerts, Me.
    A role with more than 3 pages gets its first 3 plus More, so the bar never has more than 4 tabs beside the egg
    (with the egg and up to 4 tabs, longer page names such as "Return reasons" still fit on one line).
  - **More** opens a bottom sheet (user's OK on the demo, 2026-12-28; it replaces the prototype's plain list): title "More" and a close button, then
    the other pages as icon tiles under the sidebar's group names (Work, Reference data, System). Three tiles to a row and the last row fills the width.
    The current page's tile is orange, and the More tab is marked while one of its pages is open. A **Search** pill between the title and the close button (no extra
    height; the user's ask, 2026-12-28) opens page search, which also finds requests. On a phone that pop-up sits at the top, so the keyboard
    does not cover the results, with a close button in place of "Esc".
  - Tabs are flat. The current tab is bold, with an orange tick above it and an orange icon.
    Count badges sit on Requests. The bell is in the top bar beside the avatar, not a tab (the bar is full at 4 tabs and the egg).
  - **Egg dock:** the bar is cut with a round notch in the middle and the tabs split around it. An orange egg
    sits in the notch with an icon inside it and a bold label under it, and it hops when it appears.
    **File** for customers who can file, **Find** (find a request by DR, VR or name) for staff and admin. The egg hops, then opens the prototype's
    "Find a request" sheet (`find.js`, `finder`; a bottom sheet at 600 px and under, a centred dialog above): the input "DR, VR number or name", the
    last 5 searches as chips while it is empty, up to 8 rows (arrow icon when it waits for you, else the file icon; customer, `VR · DR`, status chip, pcs),
    the heading "Waiting for you, then recent" (or "Recent"), "No request matches that." Waiting first, then newest. A row opens the request page.
  - The bar hides while the keyboard is open and during the file wizard, which has its own Back / Next dock.
- Admin lists on a phone: tables turn into clean two-line rows. Vouchers has status counts, search, pickers and
  filter chips. Customers has expandable rows with the usable vouchers inside.
- Dialogs and menus become bottom sheets at 600 px and under.

## Reference data screens
Issue types and Return reasons (`resources/views/reference.blade.php`, `reference.js`, `lists.css`): header,
a card with search, an All / In use / Off filter and a sortable list, a switch per row, and an add/edit drawer
(a bottom sheet on a phone). Rows open the drawer; a type is switched off, never deleted. Differences from the
prototype, until the slice that needs them:
- No "Customer sees" column on issue types: customers see every type that is on (user's decision 2026-12-23, slice 33).
- No "Requests" count and no Delete: there is no requests table yet. Slice 4.
- No "Sent to" on return reasons: what a return reason is for is an Open item in `docs/rules.md`. Reasons are a
  plain name and an on/off switch until it is answered.
- At least one issue type stays on, so customers always have a choice. Return reasons may all be off.

## File a request and Requests
`file.blade.php` and `requests.blade.php`, with `file.js`, `requests.js`, `file.css`, `requests.css` and the shared
`lists.css`. For staff (the prototype's File page, filed for a customer) and, since slice 33, for a customer filing their own (below).
- **File a request:** a form sheet with order reference, DR number, delivery date, pieces (stepper), customer and
  email, issue type (tappable blocks), account specialist, notes. Notes are required for "Others", where they are
  "Describe the issue". Sending opens a modal (user's request, 2026-12-21): an egg hops inside a
  spinning ring while it sends (at least 0.7 s, so it reads), then either pops with a green check and the ticket
  ("See requests", "File another") or shakes with a red cross and the reason ("Fix it" back to the form, the
  message stays under the form too). It can't be closed while sending. Reduced motion: no animation. Differences from the prototype for now: one scrolling form on a phone (no
  3-step wizard, so no egg tray on a phone), and the order reference field. **Egg tray** (slice 4f, desktop: content 861 px and wider): the
  prototype's `#ptray` beside the form. Tapping eggs sets the pcs and typing marks them (pcs = full trays x 30 + eggs marked); "Next tray"
  once all 30 are marked. Its word comes from `tray` on each issue type in `/api/requests/options`: `returned_breakages` broken (cracked),
  `un_served` missing (the egg goes), every other code affected (cracked). The eggs are not in the Tab order: type the number instead. **Proof** (slice 4d-1, the prototype's drop area and picture
  grid, 2 columns on a phone): a dashed "Add photos or a PDF" area (tap or drag), a card per file with a round ✕, at least one required; a
  PDF shows a "PDF" tile. While sending, the modal says "Sending photo 2 of 3". If some photos fail: "Filed, but not all photos went" with
  "Try again" and "Carry on without". On Fix and resend (slice 4d-3) the files already sent come first as the same cards; their ✕ hides
  the card, and the removal is sent with the fix. Rules in `docs/rules.md`, Proof photos.
  **The customer (slice 4e, user's request, 2026-12-22, redesigned the same day as the "picked card"; the prototype types name and email):** one full-width
  **Customer** field with a search icon and a clear ✕ (2 characters or more of a name, email or store code, 250 ms after typing). Up to 8 matches, best
  first (name starts with it, then a word in the name does, then email or store code starts with it), the typed letters marked; a row is initials avatar,
  name, email and the store code as a chip (under the email on a phone). Arrow keys, Enter, Esc; "No customer matches “…”". The list's last row is
  **+ Add a new customer** (the Shopify list is read nightly): typed name and email fields (two columns, one on a phone), the search text prefilled into
  the name (or the email if it has an @), and "Back to the customer list". Picking shows a card: avatar, name, email, store code and **Change** (full
  width on a phone); there is no separate email field. Sending needs a pick or a new customer. Fix and resend opens with the request's customer picked.
- **A customer files their own** (slice 33; the same `file.blade.php` and `file.js` with `mine`; rules in `docs/rules.md`, Requests): no customer
  picker; a "Filing as" card (avatar, name, email) on top. Order reference ("Your order number, like CRS45500."), DR, date, then **What went
  wrong?** before **How many pcs?** (the prototype's order), then "Account specialist or sales contact" ("Choose a name", the last one
  preselected), Proof, Notes. The desktop keeps the one form with the egg tray beside it. The result modal says "Your account specialist checks it
  next. We email you if it needs a fix, and when your voucher is ready." with **Track it** and **File another**. **Phone (820 px and under): the
  prototype's 3-step wizard**: "Step n of 3: your delivery / what went wrong / contact and proof" with three bars (orange up to the step), one
  step's fields at a time (`.s1` to `.s3`, `data-step` on the form; the notes join step 2 for "Others"), the egg tray under the form on step 2 only,
  and a dock fixed at the bottom (Back from step 2, then Next, "Send request" or "Send again" on step 3) while the phone bar steps aside (`wizard`
  in `shell.js`). Next checks the step first (the prototype's messages) and an error on Send goes back to its step. **Fix and resend**
  (`/my-requests/{id}/fix`, the request screen's "Fix and resend" button): "What to fix" (the remarks, `.say2`) on top, the form filled, Proof
  optional with "(optional, N files already sent)". **Check and confirm** (`/my-requests/{id}/confirm`, pilot part 7) is the same form for an
  RA request: DR and date read-only, proof optional until the order number or pieces change. The filing form shows a green note with that
  button under "Filing as" once the typed DR is such a request, and Next or Send goes there. The phone egg is **File** for a customer who may file (`me.file`); desktop has no nav entry
  (the prototype's customer nav): Home's hero and the Requests header carry **File a request**. The staff form keeps one scrolling form on a phone.
  **Which delivery?** (slice 34d, user's OK 2026-12-23, not in the prototype): under Order reference, once the order's DRs are known, one
  full-width block per DR in the issue type's `.seg` style (one column, left aligned): the DR in bold, "Received Dec 18, 2026" or "Date not in BOS
  yet" under it; a filed one is faded with "Already filed" and cannot be picked; the last block is "Another DR / Type it below", which shows the DR
  field, with "Not on your order yet? Your account specialist will check it." under it (QA-07). A pick is yolk like a picked issue type. No list: the DR field as before.
- **Requests** (the prototype's admin list): title and subtitle, search, stage chips with counts (All, To verify,
  Logistics, Returned, Ready, Used, Auto validated (it overlaps the others, and is not in the Home's chip row); a select instead with the top-bar layout; **No voucher** beside All only while an approved request has none, QA-18), sortable headers (Request, Issue, Filed,
  Amount, Status), an avatar per row, "Auto validated" under what was claimed, "Today / 1 day ago" for the age, "Not set"
  for an amount, 10 rows a page with "Showing 1–10 of 18" and a pager. Phone: the chip row scrolls sideways and a row
  is avatar, name, status and age on one grid. A row (or the customer name) opens the request screen.
  **Logistics tab (user's request, 2026-12-21):** lists every request that was ever endorsed (not rejected or covered), Pending first,
  with a "Logistics" column (Pending blue, Approved green, Sent back red, the existing chip colours). The chip's number counts only
  what waits for Logistics. On a phone the decision chip sits under the status chip. Other tabs are unchanged.
  The stage select also has "Needs you" for someone who can act (`/requests?stage=me`; slice 25). Differences for now: "Used" shows 0 until vouchers exist, no "From RA" filter until RA, the header keeps a
  "File a request" button (the prototype's admin has none), and the chip counts do not change with the search (the
  footer total does).

## The request screen
`request.blade.php` with `request.js` and `request.css` (the prototype's `request()` screen and its final cascade). A shell
with no data: `/api/requests/{id}` and `/history` fill it. Crumb row with Back and Previous / "i of n" / Next (newest
first, within what the person may see; on a phone only a slim Back link). Header, 4 progress eggs (same labels for
everyone; approved and issued sit at egg 3), remarks, Proof, the BOS card, details, History, and a side panel.
The BOS card is green only when the pieces match, the delivery dates agree and the DR is not on another customer's order; otherwise amber,
with a tick or cross per row. Its last row, **Order** (QA-07, user's OK 2026-12-24, not in the prototype), says whose order the DR is on, also
before BOS has answered. An imported request has no BOS card: it is never checked. Staff see the word BOS; customers never will. **Proof** (slice 4d-2): the prototype's picture grid (2 columns on a phone), a card per file
with its name; a photo opens in a full-screen lightbox (2026-12-23, the user's request after trying it; not in the prototype): opaque near-black brown
(`#1c1108`, nothing of the screen behind shows), the whole photo fitted to the screen, the name and "1 of 3" top left, a round ✕ top right,
‹ › arrows (and the arrow keys) through the request's photos when there are two or more (beside the photo on a desktop, at the bottom on a phone).
Tools (2026-12-23, the user's request): − 100% + (steps 100, 150, 200, 300, 400 %; the % resets zoom and rotation), mouse wheel, double-click
100 % ↔ 200 %, two-finger pinch, drag to move a zoomed photo; ↻ turns 90° and a turned photo is scaled to fill the screen as an upright one would;
⬇ downloads (an upload keeps its name, an old Drive photo is `<ticket>-photo-<n>.jpg`). Keys + − 0 R. On a desktop the tools sit top right
before the ✕; on a phone in a row at the bottom between the arrows, and the photo stops above them. Stepping to another photo resets zoom and
rotation. A turn is only the view, the file is never changed. Esc, the ✕ or a click on the dark (not on the photo, not at the end of a drag)
closes only the lightbox, never the request popup under it.
On a phone it is full screen and fades in (not the bottom sheet other dialogs are). A PDF opens in a new tab; filled in after the
rest of the screen, never holding it up. An old form photo from Google Drive (slice 12c) is captioned "Old form photo" and reads "Loading photo…"
until it arrives (about 1 to 2 s the first time), or "Photo unavailable"; it has no ✕ on the Fix page. Empty: "No photos yet." (an RA request says it came from the RA, an imported one from the old sheet). The grid
(`.proofs`, `.pf`) is in `base.css`, shared with the filing form. Differences from the prototype for now: the Customer row shows the BOS code
because BOS has no email (no tick; a note after the code says when it is not confirmed, the customer has no code yet, or it is not one of theirs). Phone: the panel sits above History.

**As a popup (user's request, 2026-12-21):** with the sidebar layout (the prototype's admin) a row on the Requests list opens the same body in a
dialog (`dialog.rqm`, 72 rem by 48 rem, a full-width 94% sheet on a phone) instead of the page. Its sticky top row has the
request number, Previous / "i of n" / Next (they swap the content in place; the eggs play again) and a round X. Esc, the X and a
click on the backdrop close it. The address does not change, as in the prototype. Ctrl, Cmd, Shift or a middle click on the name
still opens `/requests/{id}` as a page, which is also what other roles get. The body is one partial
(`partials/request-body`) used by both.

**Resend email (slice 18b).** An issued request with a live code shows, for people with `vouchers.resend`, a block under the panel text: "Customer didn’t get it?", the customer's email and an outline **Resend email** button. After a click it says "Queued. The email goes out within a minute." and the button stays off; the History line reads "<name> sent the voucher email again". The server decides when the button shows (`resend` in `actions`).

**The side panel (review actions, slice 6c).** What the person may do comes from `actions` in the request JSON (the server decides; no role names).
Account specialist: "Verify this request" with one **Endorse to Logistics** button, then "Something wrong?": a reason (required: Duplicate SI Number
or Incorrect Attachments), an optional note for the customer and **Return to customer**. Between the two, **Edit details** opens a form in the
panel (type of concern, order reference, delivery date, pieces; **Save changes** and **Cancel**), which hides the other buttons while open. On an RA request still filed, an outline **Ask for a photo** (pilot part 8) under Approve; after a click it says "Asked. We email them within a minute." and stays off. A customer who was asked sees **Add a photo** (then "Add another photo"), which opens the file picker; photos are shrunk in the browser as when filing (`photo.js`). Logistics: "Approve the voucher" with the amount (BOS amount prefilled, editable) and
**Approve ₱X voucher** (an unusual amount opens the browser's own "Approve it anyway?" question, QA-13), then "Doesn't match?" with remarks and **Return to account specialist**, then "Not to be paid?" with a reason and **Disapprove**. The endorser sees "You endorsed this one, so someone
else in Logistics must approve it". No tick boxes and no "Check the DR" box (a page never calls BOS; the check already ran). After an action the
screen reads again, the progress eggs move on from where they were, and the list and the Dashboard behind it reload. A refused action's message is
under the panel and scrolls into view. An approved request whose voucher could not be made shows a red "No voucher yet" note (`.say2`) with the reason above the
proof, and an admin gets "Close this request" (QA-18). An imported request that is
still open while the sheet switches are off has no buttons (QA-09): "From the old sheet / View only here. Its status follows the sheet." A returned or sent-back
request shows its remarks in a note above the details.

**Fix, reject, reopen (slice 6d).** A returned request's panel says "Fix and send again" with a **Fix and resend** button that opens
`/requests/{id}/fix`: the filing form (same fields and look, `file.blade.php` with `fix` set), already filled in, with **Resend request**; its
result says "Request sent again" and goes back to the request. Admins also see "Close this request" (a reason, then **Reject request**) on a
filed, returned or endorsed request, and a rejected request shows its reason in a note and an admin-only **Reopen request** button. The
prototype has no screen for reject or reopen: this placement is the user's approved proposal.

## Customers
`customers.blade.php` + `customers.js` + `customers.css` (the prototype's `custPage()`), a shell with no data: `GET /api/customers` fills it
(`customers.view`; changing codes needs `customers.edit`). The Requests list's look: title, search (name, email, store code or Shopify ID), a card with sortable headers
(Customer, Store code, Customer ID), an avatar per row with the name and email, 25 a page and "Showing 1–25 of 1,966. Last synced from Shopify
Dec 21, 2:00 AM." with a pager. "None" for an empty store code, "Not in Shopify" for a customer staff typed in. On a phone a row is avatar, name
and email, then "Store code ..." and "ID ..." (the headers are hidden, as on Requests, so sorting is a desktop thing).
Differences from the prototype for now: no City, Orders, Spent, Claims or Usable vouchers columns and no "Sync now" button
(the sync is nightly and Shopify never runs from a page).
BOS codes (slice 15c, the prototype has no screen for it, so it follows this list and the People drawer): a fourth column with a chip
(green "1 code" / "3 codes", amber "N not confirmed", grey "No code"), chips beside the search (All, Not confirmed, No code, with counts) and a
row that opens a drawer (a bottom sheet on a phone): the customer, each code with where it came from, a Confirmed or Not confirmed chip,
Confirm / Unconfirm and Remove (the first click asks "Sure? Remove"), and an "Add a code" form (code, optional branch). Staff only.

## Items
`items.blade.php` + `items.js` + `items.css` (the prototype-v2 `itemsPage()`, slice 19b), a shell with no data: `GET /api/items` fills it (`items.view`,
Admin only by default; read only, user's decisions 2026-12-22). Title, four totals (Items with "N claimed", Claims "on N items", Pieces claimed,
Refunded in pesos; 2 by 2 on a phone), search (name, code, type), chips All and Claimed with counts, and a card with sortable headers (Item, Type,
Claims, Pieces, Amount, Last claimed; Unit is plain text). A row is the item's egg (tinted white, salted or brown from its name), the name and the BOS
code in monospace, the type, "CAS of 360", claims, "25 pcs", the amount and the last claimed date; 25 a page, started on Amount, biggest first.
"Showing 1–25 of 699. Product info comes from the BOS item master, last synced 22 Dec, 1:45 pm. Claim info is counted from Vouchify requests."
Under 1100 px the Type and Last claimed columns go; on a phone a row is two lines (item and amount, then code and "2 claims"). A row opens a drawer
(a bottom sheet on a phone): the item, Product info (code, name, type, unit "CAS, 360 eggs") and Claim info (times claimed, pieces, total amount, last
claimed). Differences from the prototype, by the user's decisions: no Active or Inactive (no chips, no Status column, no switch).
The Sync from BOS button shows only for the Admin's `items.sync`. Amount says what the rules say (BOS line amounts, `docs/rules.md`, Items).
**Sync from BOS** (slice 19c, `items.sync`): an outline button at the right of the title; while a sync is on its way it reads "Syncing…", is disabled
and its icon turns (still with reduced motion). A toast says "Sync queued. It runs within a minute." and later "Items are up to date" (or "The sync
failed"); the footer turns red after a failed run. The drawer ends with **Latest claims**: up to 5 rows of ticket (a link), "customer · 12 pcs" and the
stage chip, shown only when the item has claims.

## Vouchers
`vouchers.blade.php` + `vouchers.js` + `vouchers.css` (the prototype-v2 `vouchDesk()`, slice 26a), a shell with no data: `GET /api/vouchers` fills it
(`vouchers.view`). Title, a card of three status buttons (All issued, Ready to use, Used; each the peso total over "N vouchers", an orange tab under the
one that is on; they filter the list and follow the search; on a phone they are three rows, the label and count left, the total right and the tab on the left edge, QA-30), a search box (code, name or order) and a card with sortable headers (Voucher, Customer, Order,
Issued, Amount; Status is not sortable). A row is the code in monospace, the customer's name and email, the order that used it ("Not used yet" otherwise)
with the date, the issued date, a Ready (green) or Used chip and the amount; 10 a page, Ready first and newest first at the start. "Showing 1–10 of 34"
and a pager. Under 1100 px the Customer and Order columns go (the code cell then names the customer); on a phone a row is two lines (code and amount, then
customer and chip) and the cards shrink. A row opens a drawer (a bottom sheet on a phone): the coral ticket (customer, amount, code, and a stub saying
"Ready to use" or "Used" with the date; a used ticket is greyed with the amount struck through), then Customer, Issued, Approved by ("The system" for an auto-approval, "Not recorded" for a sheet voucher with no name), Request (a link),
Used on. **Copy code** (orange; "Copied" for 2 s) and **Resend email** (outline, only when the server says so; after a click the toast says "Queued. The
email goes out within a minute." and the button goes). Slice 26b adds, beside the search box, a **Customer** and an **Issued** picker button (each shows what is
picked, and turns orange with a tinted fill while on) and a List / By customer switch. A picker opens as a drawer (a bottom sheet on a phone). The Customer picker has a search box
and rows of checkbox, initials, name and "₱2,725.00 usable"; the picked customers stay at the top while you search, a pick applies at once, **Clear** and **Done** at the foot; it shows the
first 30 and says to type for others. The Issued picker is four radios (Any time, Last 7, 30, 90 days) and closes on a pick. A chip row sits under the search when something is filtered: a chip per
customer, "Issued: last 30 days" and the search text in quotes, each with a cross, then **Clear all** (the status card stays). By customer is a list of groups: initials, name and "4 vouchers", a bar
(how much of what was issued is still usable) over "₱0.00 used", the usable amount over "still usable", and a chevron; a group opens to its vouchers and says "Showing the latest 50 of 163" when there are more. On a phone the group row drops the bar, the two pickers share a row. An empty
result says "No vouchers match these filters." with **Clear all filters**. Left out on purpose: "Simulate a checkout" (Shopify reports use). The drawer's label and value pairs (`.kv`) are shared with Items, in `lists.css`.

**Rows or cards in an opened group (2026-12-28, user's OK; replaces the prototype's coral tickets there).** A slim line over the vouchers: "40 ready, 20 used" on the left (left out while a status card is picked), and on the right a small icon toggle, **Rows** or **Cards** (about 61 by 27 px, with a larger tap area). One choice for every group, kept on the device; it starts on Rows. Rows: Code, Issued, Used on, Status, Amount in columns; on a phone two lines (code and amount, then the date and the status). Cards: plain, code and status over the amount and the date, two a line on a phone. Ready is a coral dot, Used a hollow one, and used vouchers are muted. A flagged voucher says "Check amount" (its card is tinted coral). Either opens the same drawer, which keeps the coral ticket, as do the customer's Vouchers page and the reveal. Marking one as checked keeps the groups open.

**Needs a look (built 2026-12-25, user's OK).** A fourth status card after Used, only while some voucher is flagged (or while it is the one on, so it can be left): a coral flag and "Needs a look" over the peso total, with "N vouchers" under it, and a coral tab under it when on; it filters the list like the other cards. Four cards put the count under the total (`.vst.four`); on a phone they are four rows. Under the cards a coral-tinted line says why ("5 ready vouchers have an amount that looks wrong: ₱20,000.00 or more.") with **Change the limit** (Settings) for those who may edit settings. A flagged row has a coral bar on its left edge and a coral chip under the code ("₱20,000.00 or more"); an admin sees an outline coral **Mark as checked** under the amount. Once checked, the chip turns green ("Checked by Ana, Dec 25"), the bar goes and it stops counting. The drawer repeats the reason (or the green line) and has the same button in its foot. Not built: a per-piece rule, an import check.

## RA records
`ras.blade.php` + `ras.js` (the prototype-v2 `raPage()` and `raFill()`, slice 28), a shell with no data: `GET /api/ras` fills it (`ras.view`). It reuses the Requests list's table rules (`.mt.rq`, `requests.css`) and its request popup, so there is no stylesheet of its own. Title, a search box (name, RA or DR) and a card with sortable headers (RA, Reason, Received, BOS amount; Request is not sortable): the customer's avatar and name over "RA-2053, DR number", "39 pcs, returned breakages", "12 days ago", the BOS amount ("Not set" at 0) and a green **Created** chip that also names the request (the name goes under 1100 px). 10 a page, newest first at the start, "Showing 1–10 of 13" and a pager; the row opens the request (a popup with the sidebar layout, else its page). On a phone a row is the two lines of the Requests list. Left out: "Simulate an RA" (RA posts to the endpoint), "Already filed" (not stored, `docs/rules.md`, RA records screen). The popup's Previous / Next walks every request the person can see, not only RA ones.

## Users
`/users` (slice 21a, the prototype-v2 `usersPage`, `userRows`, `userForm`): a card with a search box and chips (All, Admin, Specialist, Logistics, Turned off, each with its count; Customer is left out, customers are not users), then Name (avatar, name, a "You" tag, email), Role (icon and name), Status (Active or Turned off chip), Last sign-in ("Today, 3:04 PM", "Dec 20, 3:04 PM", with the year when not this year, "Never signed in") and an arrow. Search and chips run in the browser (at most 500 people). Turned-off people are dimmed. `?role=<code>` opens the list on that role's chip (for slice 22's "N people" button); picking a chip updates the address. On a phone a row is name over email on the left, role over status on the right.
The row opens a drawer (a bottom sheet on a phone): the email and last sign-in on top, Full name, Role as cards (icon, name, one line about the role), "Can sign in" switch, and the typed password (**Add**: Password; **Edit**: "New password (leave empty to keep it)"). Your own row shows the lock note and disables your role and sign-in switch. `users.view` without `users.edit` sees "Your role can view users but not change them", disabled fields and only Close; without `users.add` there is no Add user button. Toasts: "User added", "User updated". **Invites (slice 21b-2):** the Add drawer asks "How will they sign in?" with two cards in the Role cards' style, **Email them an invite** (the default, with the line about the link working once and expiring after the days set in Settings) and **Type a password** (the Password field shows only for this one); an invite saves with the toast "Invite queued. The email goes out within a minute." The Edit drawer, for `users.edit` and never on your own row, ends with a status line (waiting to be sent, "sent, valid until <date>", "expired on <date>", or "could not be sent") and an outline mail button: **Send a password reset link** for someone with a password, **Send the invite again** for someone invited; it shows "Queued…" and is off while a link waits, and is off with "Turn sign-in on, save, then send the link." for a turned-off person. In the list, someone with no password who never signed in has an amber **Invited** status (a turned-off person still shows Turned off) and there is an **Invited** filter chip with its count (not in the address; only roles are).

## Roles
`/roles` (slice 22a, the prototype-v2 `rolesPage2`, `rSync`; the card of slice 14b is gone, `/team` no longer exists), `roles.blade.php` + `roles.js` + `roles.css`, a shell with no data: `GET /api/roles` fills it. Title "Roles and permissions". Left, a card listing the roles (icon, name, "N people · M of T pages"; the Customer role says "N customers"); on a phone it is a row of name tabs that scrolls sideways, between 821 and 1180 px a row of cards. Right, the picked role: icon, name, one line about it, and a **N people** button (to `/users?role=<code>`; "N customers" goes to `/customers`), then the legend (View opens, Add creates, Edit changes, "No delete"), a search box over pages and actions (filters in the browser; "No page or action matches"), then a group (Work, Reference data, System) per heading with a table: Page (icon, title, one line), View, Add, Edit and More. A box is a square check (a dash where the page has no such action); extras are pills in More. A locked box shows a lock and is disabled; a viewer (`roles.view` without `roles.edit`) gets the note "Your role can view permissions but not change them." and every box disabled. One box saves at once with the toast "Permission updated"; the server's `also` list flips the related boxes. On a narrow card (under 700 px) a row becomes the page name with its boxes as pills. The Customer role shows only the pages that hold one of its four codes (Requests, Vouchers); Reference data and System say "Staff only. Customers can't be given these pages." A "Built-in rules" note ends the card. Under it, **Compare all roles side by side** (a closed `details` card): a table of page by role listing what each holds, in words ("View · Add · Edit"), a dash for nothing; it scrolls sideways on a narrow screen. **Add role** (orange button in the page header, `roles.add`) and **Edit** (an icon-only round pencil button beside "N people", `roles.edit`; the user asked for no "Edit" text, 2026-12-22) open one drawer in the Users drawer's style: Name (60), Description (optional, 200), and when editing a **Turned on** switch with a note under it ("A built-in role stays on.", "N people still have this role. Move them to another role first.", or "A role that is off cannot be given to anyone."; the switch is disabled in the first two cases). A new role holds nothing: a note says to switch on what it can do after adding it. Toasts "Role added" and "Role updated"; an empty name says "Enter a name." and a taken one "A role with that name already exists." A turned-off role is dimmed in the list with a small **Off** tag (also by its name in the detail card) and a note "This role is turned off, so it cannot be given to anyone. Its permissions are kept."; its boxes stay editable. Users' role chips and cards skip turned-off roles (a person's own current role still shows). **Select all** (22c): in each group's heading, a pill with a square check that shows all, some (a dash) or none of the boxes it would change; the View, Add and Edit headings of a table have the same small check for that column (hidden on a narrow card, where the group's Select all stays). They touch only the rows on screen (a search narrows them), never a locked or disabled box, and the group's Select all includes the More pills. One click is one request; the toast says "N permissions turned on" or "turned off", or "Nothing to change". Disabled for a viewer, and when a group has nothing it could change. The Customer role has them in Work only.

## Settings
`/settings` (slice 20, the prototype-v2 `setPage`; General also holds the row **Invite link is valid for** N days, slice 21b-2, shown below the read-only facts): a section list on the left (General, Vouchers, Approvals, Connections, Background jobs; a sticky chip row
on a phone), one card at a time, each row a label with one line of help and its control (`.srow`: a peso field, a switch, time chips with an add-time field, a days
field; read-only facts as plain text, a lock for "Always on"). Edits stay in the page; a dot on the section and a sticky save bar ("N unsaved changes",
Discard, Save changes; above the phone bar on a phone) show what differs. A refused value shows its message under the label and in the bar, and the page opens
its section. Connections: Shopify (shop, API version, scopes, no secret), ERP, BOS order API ("Not set up"), each with a chip from the newest of its last job run and its last test, and a **Test** button for `settings.run` (it queues, says "Testing…", and the page looks every 10 s for up to 2 minutes, then a "test passed / failed" toast). Background jobs:
name, when, last run with an OK / Failed chip, and **Run now** (`settings.run`; only for the five read-only jobs, and for the sheet copy and the order sync only while they are on; "Running…", then the same look-every-10-s and a toast); "Copy old sheet rows" carries the On switch (`sheet_sync_on`, asks before turning on); "Sync Shopify orders" (slice 34a-2) carries `orders_sync_on` (asks before turning off), and its "Runs" follows the saved minutes ("Every hour", "Every 2 hours", "Once a day"). Above the table, the number row **Sync Shopify orders every** N minutes (`orders_sync_minutes`, 15 to 1440), **Keep orders from the last** N months (`orders_history_months`, 2 to 36), the switch **Fetch every order** (`orders_history_all`), all saved with the save bar like every other value, and the read-only row **Shopify lets the sync read**: Every order / Only the last 60 days / Not checked yet (from the latest Shopify Test; slice 34h). A person with `settings.view` but not
`settings.edit` sees a note and disabled fields, no save bar. General also has **Send all emails to a test address** and **Test address**: turning the switch on opens a popup (`dialog.inst`, a bottom sheet on a phone) with the address field, the reminders, **Turn on** and **Cancel**. Left out: the Email section and the prototype's editable fields (`docs/rules.md`, Roles, Settings screen); Nothing
here calls Shopify or BOS: Test and Run now only queue a job.

## Audit logs
`/logs` (slice 23a, the prototype-v2 `auditPage`, `auditRows`, `auditView`; `logs.view`, Admin only by default), `logs.blade.php` + `logs.js` + `logs.css`, a shell with no data:
`GET /api/logs` fills it. Title "Audit logs", four totals (Changes today "all sources", By people "today", By the system "Shopify, email, ERP", Admin changes
"users, roles, settings · 7 days"; 2 by 2 on a phone; they follow no filter), then a card with a search box ("Search person, action or request number"), a Who list
(Everyone, People only, System only, then each person; the people load when it is first opened), a Period list (Today, Last 7 days, Last 30 days, All time; the
screen opens on 30 days) and kind chips with counts (All, Request, Voucher, Users, Roles, Settings, System; coloured chips with a small icon, the counts follow
every filter but the kind). A row is When ("Today", "Yesterday" or the date, and the time, in Manila), Who (avatar and role, or a round sync icon for the system),
What happened (the sentence, the request number as a link that opens the request popup, and a small second line: the note, or the first change "key: 0.00 → 500.00"),
the kind chip and an arrow; the whole row opens a drawer. 50 rows, then **Show 50 more** under "Showing 50 of 139 entries." (500 at most). Under 1100 px the Kind column
goes; on a phone a row is two lines (the sentence and the time, then who). The drawer (a bottom sheet on a phone): who (name, role, email, or "Done by the system"), When
(with seconds), Kind, Action, Request, Note, other details, a **What changed** table (Field, Before in red and struck through, After in bold) and "Entry A-12. Audit
entries can’t be edited or removed, not even by admins." No Edit or Delete anywhere. No Export CSV (removed by the user, 2026-12-23).

## API logs
`/api-logs` (slice 24b, the prototype-v2 `apiPage`, `apiRows`, `apiView`; `api.view`, Admin only by default), `api-logs.blade.php` + `api-logs.js` + `api-logs.css`, a shell with no data:
`GET /api/api-logs` fills it. Title "API logs", four totals (Calls and Failed in the last 24 h, Failed red with "see Errors" or "all good"; Average time; BOS order API "On, last test is in Settings" when its address and key are set, else "Off, not set up yet";
2 by 2 on a phone; they follow no filter), then a card with a search box ("Search call, code or request"), a Period list (Last 24 hours, **Last 7 days** (the opening choice), Last 30 days, All time; **added to the
prototype, the user's OK 2026-12-22**, because nothing is ever deleted) and chips All / Shopify / ERP / Email / Errors with counts (they follow the search and the period). A row is
Time ("Today" or "Yesterday" or the date, and the time, in Manila), System (an icon: bag, box, envelope), Call (its name and the endpoint in small mono type), a Result chip (green `OK 200`, red `Error 429`; the ERP
and email have no HTTP code, so just `OK` or `Error`; a Shopify 200 that failed is `Error`), Took (ms) and the request number (a link that opens the request popup). A failed row has a red edge. 100 rows, then **Show 50 more**
under "Showing 100 of N calls." (500 at most; the same as Audit logs). A row opens a drawer (a bottom sheet on a phone): the system and time, "Succeeded or Failed in N ms", Endpoint, Result, Request, the note
"Shopify answered 200 but sent back userErrors, so Vouchify counts it as failed." when it applies, **Sent** and **Received** as pretty JSON, and "Keys, secrets and full customer IDs are masked (•••) before a call is
logged." No Edit, Delete or Retry (no Retry, removed by the user 2026-12-23: the screen is a log only). On a phone a row is two lines (the call and the result, then the time and how long it took) and the chips scroll sideways like those of Audit logs (QA-30).

## The staff Home
Home for staff without `dashboard.view` (Account Specialist, Logistics; the prototype's `staff()`, slice 25). `home.blade.php` with the same `reqs` component as
the Requests list (`requests.js`, `data-home="1"`), a shell with no data: `GET /api/requests` and `GET /api/staff/home` fill it. Heading "N requests waiting for
you" ("1 request"), or "You’re all caught up"; for someone who can neither endorse nor approve, "N requests in progress". Under it a row of stage chips with
counts (`.stages`, a coloured dot per stage): **Needs you** (only for someone who can act; the Home opens on it), All, No voucher (only while there are some), then To verify, Logistics, Returned, Ready, Used,
without the one stage the person acts on alone (Logistics: Logistics; an AS can both endorse and approve, so nothing is left out). Below: left, the Requests list card
(`partials/request-list`, with the stage select, which has a "Needs you" option); right, the **Up next** card: the oldest request that needs you, with its first image
proof (a PDF gets no picture), customer, "N pcs, issue", "DR, filed N days ago", one amber line when BOS does not agree with the claim ("BOS shows 4 pcs returned, the
claim is 6."; "BOS has no record of this DR yet."; "A price in BOS is over the limit."), and **Verify RTV-…** (a filed request) or **Check DR for RTV-…** (an endorsed one).
"Nothing needs you right now" when empty. A row or the button opens the request (popup with the sidebar layout, else its page). Phone: the chips scroll sideways, Up next
sits above the list with a 2:1 picture, and the Home tab carries the waiting count. Differences from the prototype: tickets (RTV-…) where it says VR-n; no "Latest
activity" card for someone who can neither endorse nor approve (there is no activity feed); the admin keeps the Dashboard (rule in `docs/rules.md`, Requests, Needs you).

## The Dashboard
Home for whoever holds `dashboard.view` (the nav calls it Dashboard; `/api/me` gives that page the `dash` icon and `shell.js` `isDash` decides, so the shell
stays at 1 query and holds no data). `home.blade.php` + `dashboard.js` + `dashboard.css`, the prototype's `dash()` and its final cascade, animations kept:
period 7 / 30 / 90 days (default 30) with "Compared with the N days before" or "No earlier N days to compare with yet"; the orange "N requests need you /
Open the oldest" bar (opens the request popup); under it, only while something is wrong, red lines (`.d-next.warn`, QA-18): "2 approved requests have no voucher yet /
See them" (opens Requests on No voucher) and "3 emails could not be sent / Trying again every hour"; four cards (Vouchers approved in orange, Vouchers used, Eggs claimed, Time to approve) whose numbers roll
over 650 ms, each with a change against the period before; who holds the open requests (bars; a click opens `/requests?stage=review|logistics|returned`) and
the 3 that waited longest (open the popup), both without imported requests (QA-09); why customers claimed and which eggs (bars that regrow on a period change); the running-totals money chart
(stepped Issued and Used lines, wipe-in, hover and left/right keys, "See as a table"). Three endpoints load it at the same time (`/api/dashboard`,
`/eggs`, `/vouchers`), each card fills as its answer arrives. Phone: period first, cards two by two (a total in the millions stays on one line, QA-30), then holders, money, why, eggs.
Differences from the prototype: no bell (no notifications yet); "Which eggs" counts BOS's returned lines per item and a claim BOS does not know yet under
"DR not on record"; "Vouchers used" counts vouchers the hourly usage sync saw used (`vouchers.used_at`), and the Used line of the chart follows them (`/api/dashboard/vouchers` is 3 queries); an empty chart says "No vouchers approved yet"; "needs you" counts what
the person can act on (filed ones for a verifier, endorsed ones for an approver who did not endorse them).

## The bell (slice 27a, user's decisions 2026-12-22)
`bell.js` (an Alpine store in the shell), the bell buttons, the dropdown `#notes-dlg` and the toast container `#notes` in `layouts/app.blade.php`, styles at the end of `shell.css`. The prototype's `notes()` list; the toast is the user's design
(`docs/design/notification-toast-sample.html` is the approved sample).
- **Where:** at the right end of the page pill's row with the sidebar on a desktop (a bare icon, no box; the dropdown opens right-aligned under it), in the top bar beside the avatar everywhere else (phone, a desktop without the sidebar). Orange count badge (9+). It swings once and the count pops when something new arrives. Only someone with a notification list has it (`/api/me` `bell`).
- **Dropdown:** the account menu's frame (a bottom sheet on a phone). "Notifications", **Mark all as read**, groups New and Earlier, a row = coral, orange or green icon, bold line, detail, time ("8:15 PM" today, "Yesterday", "N days ago"), an orange dot while unread. A row opens the request (the popup with the sidebar layout, else its page) and marks that one read. Empty: the egg and "Nothing yet".
- **Toast:** small (21 rem), one bold line and one grey line, an icon, a quiet ×. Slides in under the top bar (top right on a desktop, centred on a phone), stays full for about a second, then fades until gone (3 s in all); the ones below close the gap. Pointing at it holds it at full. Click = open the request and mark it read; × = only close it (still unread). At most 3 at once; more than 3 new in one check is one toast, "N new notifications", which opens the bell. Reduced motion: a plain fade, no swing.
- **Sound:** two soft sine notes made in the browser (no file), once per check even when several arrive. A **Sound** switch in the account menu (kept in the browser, `localStorage` `vouchify-sound`, On by default; shown only with a bell). No toast or sound for what was waiting at page load, only for what arrives afterwards.
- **Customers (slice 35):** the same bell, dropdown, toast and sound. A row opens `/my-requests/{id}`; "Your ₱X voucher is ready" opens the crack reveal instead: on Home a `crack` event, elsewhere `/home#crack` (Home opens the reveal once it has its data, if a voucher is still ready). Never a hash change on Home: it fires `popstate`, and the shell would reload Home under the open dialog. Icons `as`, `bag`, `vouchers` added to `bell.js`.
- Differences from the prototype: no Alerts tab (see Layout and navigation). The customer's "voucher is ready" follows the code (`code_created`), not the approval, so the egg always has a code in it.

## Set your password (slice 21b)
`/invite/{token}`, the page the invite email opens: the login screen's look (egg, orange, the white stub card) with the title "Set your password", New password (show/hide eye)
and Confirm password, "At least 8 characters.", the button "Set password and sign in", and "Trouble? Ask your admin." The page asks the server whether the link is good
before anything is typed: a used, expired or unknown link says "Link not valid", the same message for all, and a "Go to sign in" button. A mismatch or a short
password shows its message on the error line with red fields. A good submit bursts the egg and slides the flood in, as after a password sign-in. No name or any account detail is on the page.

## Forgot password (slice 21c-2; redesigned 2026-12-22, user's OK)
A panel of the sign-in card (see Login), opened by the small underlined "Forgot password?" link under the password (right-aligned); `/forgot` opens the card on it. At the top a
"‹ Sign in" chip (slides back) and "Step 1 of 2" / "Step 2 of 2"; then the title "Forgot password" (no icon, no stub; user's request, 2026-12-27). Step 1: "Enter your email and we will send you a
6-digit code.", Email, "Send code". Step 2 slides in from the right (the answer is the same for every email): a soft orange box "If that email has an account, we sent a code to
l•••@example.com. It expires in N minutes." (N is the setting) with a "Change" link (back to step 1); Code as six boxes drawn over one real field (paste and one-time-code autofill
work; the next box is outlined); New password (eye) and Confirm password; two live checks, "8+ characters" and "Passwords match", that turn green with a tick; "Set new password"; and
centred under it "Send a new code" (greyed with "in Ns" until the wait ends). Wrong, expired and locked codes show the same message on the error line with red fields (the boxes turn
red and shake). A good reset slides back to sign in (no auto sign-in, no reload) with a green note on the error line: "Password changed. Sign in with your new password." The page holds
no data and no account detail.

## Set up your account (slice 30a)
For customers; the same panel and steps as Forgot password (the section above), with these words: title "Set up your account" (no icon, badge or stub; user's request,
2026-12-27), step 1 "Enter your Shopify email. We'll send you a 6-digit code.", step 2 "If that email is registered, we sent a code to …". Its own endpoints
(`/api/welcome`, `/api/welcome/reset`); `/welcome` opens the card on it. It is reached by "New here? Set up your account" in the Sign in stub. The same panel serves a
customer who forgot their password.

The customer's nav (slice 31a, `pages.customer` in `config/pages.php`) is Home, Requests and Vouchers for now (top bar on a desktop, the phone bar with Me); Orders and the File egg join with slices 33 and 34. The customer Home is the egg wallet, below.

## The customer Home (slice 32b, laid out again in slice 32d)
`customer-home.blade.php` + `customer-home.js` + `customer-home.css` + `partials/home-rows.blade.php`, a shell with no data (`GET /api/my/home`). The words and states are the prototype's `wallet()`; the layout is the user's own design (2026-12-23), which replaces the prototype's two-column hero and the `.hm` cards under it. **Four states** (the heading and the line under it): **ready** ("N vouchers waiting in your egg", the cream pill "₱450.00 ready to spend", no line under the heading; the wobbling cracked egg with a red count and "Tap to crack it"), **waiting** ("Your egg isn't ready yet", "RTV-… is being checked by Logistics / your account specialist. If it's approved, your voucher lands here.", or "RTV-… is approved. Your voucher is being made and lands here."; the whole egg, **Track RTV-…**), **empty** ("Your egg is empty", "You've used every voucher. The next approved request fills it again."; the empty shell), **none** ("No vouchers yet", "If eggs arrive broken or missing, file a request. An approved request puts a voucher in this egg."). A returned request does not change the heading (the user kept today's rule, 2026-12-23). Buttons: **Track RTV-…** while waiting, else **File a request** (for a customer who may file, `me.file`), and **See all vouchers** once there are any. A small label "Your egg wallet" sits above every heading.
- **Desktop (821 px and wider):** Home is one screen and does not scroll (the user's request, 2026-12-23): the page is a column as tall as the window, the hero takes what the top bar (and the tester's preview banner) leave, and the egg, heading and spacing shrink on a short window so it all fits; a window under 520 px tall may scroll, so nothing is cut off. Everything centred: label, heading (Anybody, up to 22 characters wide), the line, the egg, the pill, the buttons, then the chips. **Chips** (cream glass pills): "Requests in progress" with the count, red with "N needs you" when one is returned, and "Vouchers used ₱X" with the count; each is shown only when its list has something and the Customer role may see it. A chip opens **Your activity**, a glass pop-up (`dialog.act`, 32 rem): the customer pop-ups' backdrop (`#2b1a0d66`, no blur; the user asked for no heavy blur), a light frosted card (12 px), tabs **In progress** and **Used** with a sliding white pill, rows that rise in one after another, **All requests** or **All vouchers** at the foot. A link inside closes it. **Nothing at all** (no voucher, no request, nothing used): three glass steps instead of chips: "File a request", "We check it", "Voucher in your egg".
- **Phone (820 px and under):** the hero card (margin 1rem, rounded, a soft shadow and sheen; the egg 6.6 rem on the right; the pill; one button, See all vouchers hidden), then only the sections that have something: **Requests in progress** ("2 open, 1 needs you", a red icon tile when one needs you, **All**) and **Vouchers used** ("₱780.00 across 3 orders", the latest 5, **All**). Nothing at all: one card "How your egg fills up" with the three steps. No chips and no pop-up on a phone. The whole card cracks the egg, as in the prototype.
- **Rows** (`.ar`, written once in `partials/home-rows`): a request is "12 pcs, broken", "RTV-…, filed 2 days ago", the four progress dots and the status line, the remarks in a soft red box when returned; a used voucher is "Order #1007", the date and the amount, linking to the Vouchers page. The lists are what `/api/my/home` sends: the newest 10 open requests (returned first) and the latest 5 used vouchers; the counts and the used total come from the same response, so the pop-up costs no request.
- The egg is the prototype's rendered picture of the 3D egg (`public/img/egg-cracked.webp`, `egg-whole.webp`, `egg-empty.webp`, see The crack the egg reveal). The ready egg's button keeps the reveal's hooks (`$store.reveal.open`, `hover`, `unhover`) and its 0.9 s hover wobble, which the tick-tock sound follows. Dark mode: the hero stays orange; the pop-up, rows and sections take dark surfaces.

## The customer's Requests (slice 31a)
`my-requests.blade.php` + `my-requests.js` + `my-requests.css`, a shell with no data (`GET /api/my/requests`). The Requests list's card, search and pager (`lists.css`, `requests.css`) around the prototype's `track()` rows (`.rqs`): "N pcs, issue" (bold), "RTV-…, filed 3 days ago", four progress dots (lit, one "now", none for a closed request; a returned request's "now" dot and status line are red) and the status line; a returned or closed request shows its remarks in a soft red box under the row. Rows older than the current work (used, closed) are dimmed. Phone: one column, the dots under the title. A row opens `/my-requests/{id}` (the whole row is the link). Empty: "No requests yet. When you file one, you can follow it here." and "No requests match. Clear the search."

## The customer's request screen (slice 31b)
`my-request.blade.php`: the staff request screen's body (`partials/request-body`, the stepper, `request.js` with `request({ mine: true })`, `request.css`), so the look and the egg animation are the same; a customer's `mine` mode reads `/api/my/requests/{id}` and never starts the pulse (a staff route). Differences: the headline has no customer name ("12 pcs broken"); no BOS card, no review panel, no Resend; the side box says where the request stands in the customer's words ("Needs a fix from you" with the remarks box above, "Your ₱1,234.50 voucher is ready. We emailed you the code.", "You used this voucher on order #1001."); the eggs follow the prototype (an auto-approved request: Filed, Delivery found, Approved, Voucher sent; an RA request: "Created from RA" first, "Amount set" third when its account specialist approved it alone; the last egg reads "Voucher used" once used); an RA request still being checked shows the prototype's green note "We started this one for you"; the empty proof text is "No photos yet."; History is the customer's list of events (`docs/rules.md`, Requests). Previous / Next walk their own requests. Back goes to Requests.

## The customer's Orders (slice 34b)
`my-orders.blade.php` + `my-orders.js` + `my-orders.css` (with `my-requests.css`'s `.rqs` rows), a shell with no data (`GET /api/my/orders`, read
once; the filters and the card work on that answer). The prototype's `ordPage`, `ordRow`, `orderCard`: title "Orders" ("Your deliveries, and a quick
way to report broken or missing eggs."), a card "Your orders" with All / On the way / Delivered and counts; a row is "Order CRS…" (opens the card),
"Dec 21, 2026, 2 items" (one item: "Title × qty", Shopify units, never pieces), four dots and a line ("Placed", "Paid, being packed", "Shipped Dec 22", "Delivered Dec 18" with all four lit,
plus ", problem reported on RTV-…"), the total, a chevron, and the coral "Eggs broken or missing? **Report a problem**" box while it may report.
The card is a shop receipt (slice 34r, user's OK 2026-12-23; `.rc` in `my-orders.css`), a dialog centred on desktop and phone alike (not the phone bottom
sheet). A strip of paper with torn zigzag ends, printed out top to bottom when it opens; the paper keeps its own cream colours and dark ink in dark mode.
Receipt type is the system monospace; "BF EGG RESELLER", Total and "Thank you, suki!" stay Anybody. Top to bottom: the mark, "BF EGG RESELLER",
"Official order receipt"; Order, Placed, Payment and Customer (the previewed customer in a preview) on dotted leaders; the four steps as `[✓]` done
(orange), `[▸]` now (blue), `[ ]` still to come (faded), with their dates (Packed shows Paid / Not yet: Shopify gives no paid time); each item, then
"qty × price …… amount"; Subtotal, "Voucher CODE" or "Discount" in green; a double rule and the Total; "★ You saved ₱X with your voucher ★" when a
voucher was used; a tilted rubber stamp (green "Delivered" with "Received" and the date, blue "On the way" with the ship time, orange "Packing") that thumps on after the paper; "Thank you, suki!",
items and units, and a barcode drawn from the order number. The round close button sits on the paper's top right corner. Under the paper, a box rises in:
"Problem reported" with **Open RTV-…**, or "Eggs broken or missing?" with **Report a problem** ("We fill in the order number for you."; stacked with a
full-width button on a phone), or "You can report a problem once it ships." **Search** (slice 34s, user's OK 2026-12-23): past 8 orders the card's "Your orders" title becomes the Requests list's `.find` box, "Search order, item or voucher" (a phone puts the filters on their own line under it); typing asks the server again after 0.3 s, the counts follow the matches, and none shows "No orders match “…”." The Delivered date (slice 34c) is the first DR's, on the row, the receipt's Delivered line (date only, no time) and the stamp; DR numbers are not shown. `#CRS…` in the address opens that card.
The customer's phone bar has four tabs (Home, Orders, the File egg, Requests, Vouchers) and keeps the avatar in the top bar (`#app.metab` hides it
only when a Me tab is there).

## Customer preview (slice 34p)
Only for the tester account (`docs/rules.md`, Customer preview). The account menu gets a **Preview** row under Sound: an eye icon, "Preview" with
the preview customer's email under it ("No customer set in Settings" when empty, the switch disabled), and a switch like Sound. While on, every page shows
a coral banner above the page, in the page's own `.band` edges: eye, "Viewing **NAME**'s pages. Read only.", and a dark **Stop**. On, Off and
Stop reload the page. The crack reveal still opens (it only shows). Settings, General: the switch "Customer preview", then "Tester account" and
"Preview customer" as left-aligned email boxes (21rem wide on a desktop).

## The customer's Vouchers (slice 32a)
`my-vouchers.blade.php` + `my-vouchers.js` + `my-vouchers.css`, a shell with no data (`GET /api/my/vouchers`); the coral ticket, the bar and the ticket grid are `vouchers.css`'s. The prototype's customer `vouchers()`: title "Vouchers" ("Codes you can use, and where you used the rest."), a summary card (big "₱29,310.00", "still usable out of ₱42,135.00 issued", a bar of the usable share, "60 ready to use" and "25 used, ₱12,825.00"), a search box only past 8 vouchers ("Search code or order"), **Ready to use** coral tickets (`.tk.cp`: "23 pcs, returned breakages", the amount, the code, and a **Copy code** stub that turns to "Copied" for 1.8 s with the toast "MAD000060 copied"), and a **Used** card listing "Order #1062" (or "Used" when Shopify gave no order), the date and code, and the amount. The server gives the newest 50 ready and 20 used tickets; under them "Showing 50 of 163" and **Show 50 more** (**Show 20 more** for Used) ask for a longer list, so nothing is out of reach (the user's choice). Nothing to use: "Nothing to use right now. The next approved request adds a voucher here."; no vouchers at all: a card "No vouchers yet" (no File button until slice 33); a search with no hit: "No vouchers match. Clear the search." A ticket opens nothing (the prototype's voucher drawer is staff only here); a phone shows one ticket a row. Left out: the egg picture and the crack reveal (slice 32c). The phone bar has no egg badge (slice 37 dropped by the user).

## The crack the egg reveal (slice 32c)
Tap the ready egg on Home (Vouchers has no egg button; the bell's "crack" action opens it too, slice 35; the phone bar's egg stays File, no crack egg there, as in the prototype). Ported from the prototype as is: `dialog.reveal` (`partials/reveal.blade.php`, a shell with no data), `reveal.js` (an Alpine store `reveal`), `reveal3d.js` (a lazy chunk) and `reveal.css`.
- The dialog: 64 rem by 41 rem on a dark stage (radial `#7a4310` to `#1c1008`), full screen on a phone. The 3D egg is centred with "N vouchers inside / Tap to open faster" under it and a round close button top right.
- The animation (`reveal3d.js`, the prototype's `reveal()`): three shakes at 0.7, 1.05 and 1.4 s with the glowing core showing through the cracks, the top bursts off at 1.75 s, up to three coral coupons (the newest) curl out of the shell, and the egg slides left (up on a phone) while the **loot** panel slides in from the right (a bottom sheet over the lower 58% on a phone). A tap on the egg skips to the burst; the panel shows after 6 s at the latest.
- The panel: "N vouchers ready to use", the total counting up over 0.8 s (exact at the end), "Tap a voucher to copy its code, then paste it at checkout.", **See all vouchers**, then the coral tickets (the newest 50), each one button with a **Copy code** stub. A copy shows the toast "CODE copied" (a popover, so it sits above the dialog; at the top on a phone) and the stub says "Copied" for 1.8 s. If the clipboard is refused the toast says "Copy this code: CODE".
- Loading (Heavy visuals): the codes come from `GET /api/my/vouchers?ready=50&used=1` when the egg is tapped, a second call after first paint. three.js, the egg's code and its shape are fetched and built when the browser is idle after Home has its data and a voucher is ready; the 3D scene itself is made 50 ms after the dialog opens, while the codes are on their way, so Home never holds one. No WebGL, a failed load or not ready in 4 s: the flat egg (`#mark`) on the stage and the panel slides in after 0.45 s. Reduced motion: the egg is drawn once, already burst, and the panel is there at once.
- Sound (added 2026-12-23, the user's ask): a rocking tick-tock (G5 B5 G5 B5) while the pointer is on the Home egg, again every 0.9 s (its hover wobble) until it leaves (silent until the first tap or click on the page, a browser rule), a bright rising bling the moment the Home egg is tapped, a light shell crack on each of the three shakes (each a little louder), then on the burst a two-part fanfare in C major, about 2.5 s (a run up to a C chord, then A B up to a big held C chord over a bass), with twinkles falling over it. Made in the browser like the bell's chime, on its AudioContext, and silent when the account menu's **Sound** is Off. A tap that skips ahead plays only the burst; the flat egg and reduced motion play only the burst. Opened from `/home#crack` (no tap) it is silent: a browser starts audio only on a tap.
- Closing, or leaving Home under the open dialog, frees the scene (after the 0.35 s fade): its memory, its graphics context and its canvas. Opening it again makes a new one.
- The Home hero's egg is not 3D: `public/img/egg-cracked.webp` (the ready egg, with a faint crack), `egg-whole.webp` (waiting) and `egg-empty.webp` (empty and none), drawn once from the scene with the prototype's `snap()` (`stills()` in `reveal3d.js`; 520 by 620, WebP 0.92, transparent). Redraw them only if the egg itself changes. Home therefore needs no three.js unless a voucher is ready.
- The shell of the egg is the login egg's: both take it from `shell3d.js` (see Heavy visuals).

## Login
Full orange screen pinned to the four edges of the visible screen (`inset: 0`, never a height in `vh` or `dvh`: the installed
app on Android gave `100dvh` as the whole screen and cut the card off, 2026-12-28); it scrolls only when the content cannot fit (keyboard open, very small phone, enlarged text), and no
field or button is ever cut off. The 3D egg on the left, draggable, tilting with the cursor. It starts whole, bursts open once, then stays open and turning. A click
closes it into a whole egg; another click opens it again. (The prototype loops whole and open every 9 s; changed with the user's OK, 2026-12-21.) A white
voucher-stub card on the right, centred and only as tall as its content. The card is kept short by padding and gaps, never by smaller text; inputs are at least
16px, inputs and buttons at least 44px tall.

Sign in, top to bottom (user's request, 2026-12-27): the title; the white outlined "Continue with Google" pill (inline "G" logo) and an "or" rule (only when Google
is set up); Email; Password; one row with the "Keep me signed in" checkbox (unchecked) on the left and "Forgot password?" on the right; the error line; "Sign in";
and, under the dotted tear with its side notches, "New here? Set up your account", centred.

"Trouble signing in? Email biu@bounty.com.ph" (a mail link; staff and customers share the page) and "Privacy policy" are not in the card: small, on the orange, in the lower-right corner of the page, and on a phone centred
under the card. They show on all three panels.

On a phone the Vouchify title is small and the tagline hidden, the egg and ticket are scaled into the space between the title and the card, and the card is a
floating ticket (rounded, notched), not a sheet on the bottom edge.

The card holds three panels side by side: Sign in, Forgot password and Set up your account (user's request, 2026-12-22). Their links slide the card without a
reload (the egg keeps turning): the new panel comes in from the right, Sign in comes back from the left, and the card's height eases to the new panel. The address
follows (`/login`, `/forgot`, `/welcome`), so Back and a direct link work, and each opens the card on its panel. The stub foot belongs to Sign in only. Reduced
motion: no slide. After sign-in an orange circle floods the screen, then slides up off the app from its first paint (`base.css`; do not make it wait for the
page's scripts: that made sign-in up to 0.9 s longer on a slow phone, `flood.js`). Both move by `transform` only, the egg is freed once covered, and heavy or animated work on the first screen
waits for `arrived`. Reduced motion: no orange.

The set-password page (`/invite/{token}`) keeps its own layout: a bottom sheet on a phone, with "Trouble? Ask your admin." inside the card.

## Privacy policy
`/privacy` (`privacy.blade.php`, styles in `login.css`), public and the same for everyone (user's request, 2026-12-24: "the same theme and vibes"). It is the sign-in page's
look, orange in light and dark: "Back to Vouchify", the picture of the whole egg (it sways on hover; no 3D egg), "Privacy policy" in Anybody, one line and three cream pills stay in place on the
left; the text scrolls on the white stub, each section with a round badge (cream and coral in turn) and a dotted perforation with notches between sections. On a phone the
title and a small egg sit on top and the stub is the sheet. Reached from the foot of the sign-in card ("Privacy policy", beside "Trouble signing in?") and from the account menu,
above Log out. Its words are the policy: when what Vouchify collects, shares or keeps changes, change the text and its date in the same slice.

## Components
Pill button (yolk) and outlined button, 2px inputs, checkbox, switch, segmented control, card, sortable table,
status chip, coral voucher ticket, egg tray, 4-stage progress eggs, activity timeline, avatar circles, dialog,
drawer, popover menu, toast, find box, filter chips. Egg icons are SVG symbols (review, returned, logistics,
issued, used, ok, broken, mark).
- Status chips use colour plus a word, never colour alone: To verify (amber), Returned (red), Logistics (blue),
  Ready (green), Used and Closed (grey). Customers see "Being checked" for To verify.
- Stage to label: filed = To verify, returned = Returned, endorsed = Logistics, issued = Ready,
  covered or rejected = Closed. Where approved shows is decided in the review slice.
- Touch targets are at least 44 px. Focus rings stay visible. `prefers-reduced-motion` turns animation off.
  Phones respect the safe-area insets.

## Heavy visuals: never block the page or its data
The pattern for the 3D egg, and for anything like it:
1. The page and its form render and work first. The heavy asset is never on the critical path (under 1 s).
2. Never show a stand-in that looks different from the real thing (user's request, 2026-12-21). On the sign-in and
   set-password pages a still picture of the egg's first frame is there from the start (user's OK, 2026-12-27):
   `partials/egg-still`, `img/egg-login.webp` and `egg-login-phone.webp`, placed by `login.css` with the same sums as
   `size()` in `egg3d.js`. Draw both pictures again, and check the two line up, when the egg, its lights or its place change.
3. Start downloading the heavy asset with the page, at low priority (`partials/egg-preload`), so it never holds the page back.
4. Show the real thing when it is ready. Over the still picture it swaps at once; with nothing under it, it fades in. The
   picture stays when the 3D egg never comes (WebGL missing, loading failed). The flat SVG egg is not used here.
5. Reduced motion still gets the 3D egg, as a still picture with no loop. It is drawn already open, so the whole egg's
   picture is left out unless the 3D egg is not coming (not ready within 4 s, or it cannot).
6. Self-host the file in the project. No CDN. Name it with its version, so it caches for a long time.
7. Heavy arithmetic runs in a worker, never on the page: the egg's shape is `eggshell.js` (plain numbers, a fixed seed, so the same egg every time; `tests/js/eggshell.test.mjs`), built by
   `eggshell.worker.js`. A browser without workers builds it on the page.
8. The first use of a material makes the page wait for the graphics card, so `prepare()` (`shell3d.js`) draws the pieces one by one, unseen, with a breath between two, before the scene shows.
   Something added later (the coupons) is prepared before the animation starts, never in the middle of it.
9. A scene is freed when its screen or dialog is left. Nothing draws while it is not seen.

The 3D egg uses `three.min.js` r128 (the version the prototype uses), kept in the project.
The reveal uses the same pattern, loaded only on the screen that needs it, and only for a customer who has a voucher to crack (see The crack the egg reveal).

## Not built
- The demo account picker on the login screen.
- The "Products and prices" reference page. Price per piece comes from the ERP lines (`docs/rules.md`).
- Customer screens: Requests (31), Vouchers (32a), the Home wallet (32b), the crack reveal (32c) and filing (33) exist; Orders is 34.
- The 3-step filing wizard for staff (customers have it on a phone, slice 33), and arrows between photos in the viewer.

## Scrollbars
One design everywhere (page, dialogs, drawers, lists), set in `base.css` and `scrollbar.js`. Do not style a scrollbar anywhere else.
- Mouse only (`pointer: fine`); phones keep their own. 0.6rem wide, thin rounded thumb, clear track, no arrows.
- The thumb is clear until something scrolls: orange while scrolling, half orange fading out after 0.8 s. The space stays reserved.
- An open dialog locks the page behind it; `--sb` pads the body so nothing shifts.
- Hidden on purpose: the side nav and the sideways chip rows.

## CSS and assets
- Plain CSS with custom properties, ported from the prototype. Tailwind is not used for pages.
- Each slice ports only the CSS and components its screens use, into one built file.
- Icons and eggs are inline SVG. No image requests for them.

## Splash
"Crack open + name" (the user's choice, 2026-12-28). Look: `docs/design/splash-sample.html`, the approved demo; do not change its look or timing without the user's OK.
- **Still part, drawn by the phone:** orange `#ff9a00` with the mark (cream egg, coral and white vouchers) 160 px wide in the middle. Android builds it from the
  manifest's `background_color` and the maskable icon, so the home-screen icon and the splash are one picture. iPhone shows `public/splash/<width>x<height>.png`, only when
  a size matches its screen exactly (else white): a new iPhone size needs a picture and a line in `partials/icons`.
- **Moving part, ours:** `partials/splash.blade.php`, first in `<body>` of both layouts, styles and drawings inside. 1.4 s: the vouchers duck and spring up, "Vouchify"
  slides out, the crack runs, the screen splits (the page shows from 0.95 s). Its first frame must equal the still part. Only `transform` and `opacity` move.
- Plays in the installed app on a touch screen, once per launch (`sessionStorage` `vf-splash`); never in a browser tab, on a desktop, or with the sign-in flood. Reduced motion: a
  0.18 s fade. It is gone after 3 s whatever happens. Heavy work waits for `window.splashDone` (`arrived` in `flood.js`, the 3D egg in `app.js`).
- The centre is corrected for the phone's bars (`--sp-y`); the 48 px for Android's three buttons is a guess to check on a real phone.

## Install on the phone
Look: `docs/design/install-sample.html` (the approved sample, slice 36). Code: `resources/js/install.js`, the Install row and pop-up in `layouts/app.blade.php`, the iPhone steps in `partials/install-steps.blade.php`.
- Two places, both signed-in only: a row in the account menu (the whole row is the button; on iPhone it opens the 3 steps under it) and a one-time pop-up on Home, 2 seconds after Home opens
  (a bottom sheet on a phone, centred on a desktop). Closing the pop-up any way (Install, Not now, the cross, outside, Esc) hides it for good on that device
  (`localStorage` `vouchify-install-off`); the row stays.
- Android and desktop Chrome or Edge: the row and the pop-up run the browser's own install window (`beforeinstallprompt`, kept in a module variable, not in the Alpine store: the proxy breaks native events).
  iPhone Safari has no such event: they show the 3 steps. Any other browser, or the app already installed (`display-mode: standalone`): nothing shows.
- `public/sw.js` shows `public/offline.html` (inline styles, no built assets) when a page load fails, and keeps the built files and icons; it never stores a page
  or an API answer (`docs/optimization.md`, Installed app). Production needs HTTPS; `localhost` counts as secure.
- **Update available** (fix 8): when a new build takes over while a page is open, a dark note with an orange **Reload** sits at the bottom centre (above the tab bar on a phone),
  in the lists' toast look. It stays until tapped; Reload loads the page again.
- The manifest has no `shortcuts`: a static list would send a customer to staff pages. The viewport has `viewport-fit=cover` so the safe-area insets work on an iPhone.

## Guide
A walkthrough over the real screens: a welcome card, then 6 steps a person. Code: `resources/js/walkthrough.js` (the dialog), `guide-steps.js` (steps, English and Tagalog words, where the card goes),
`resources/css/walkthrough.css`, `WalkthroughController` (who gets which step).
- **When:** the welcome card opens by itself once, the first time a person opens Home (not on a deep link); the walkthrough never starts by itself, only on **Show me around**. After that only from **Guide** in the account menu (the avatar, or the Me tab); there is no Profile screen.
  Finish, Skip, the welcome card's cross, Esc or a phone's Back counts as seen. The install pop-up waits until it closes.
- **Steps follow permissions, not role names.** Customer: File a request, proof, tracking, the egg, Copy code, Guide. Can endorse: Needs you, verify, Endorse, Return, From RA (also needs
  approve), Guide. Can approve but not endorse: Needs you, DR number, amount, Approve, Return, Guide. Someone with none of these has no Guide row.
- **Kept on the account** (`walkthrough_seen_at`, `walkthrough_lang` on `users` and `customers`), so it does not repeat on another device. `GET /api/me` carries `tour`; `POST /api/walkthrough` saves.
- **Safe:** a modal dialog over the whole window, so the page behind cannot be clicked, typed or sent. It moves between pages and opens the oldest waiting request itself; it only reads.
- **Missing target:** an empty list is highlighted with its own words; with no request to open, the card sits in the middle and says it shows when one is waiting. It never gets stuck.
- **Look:** the dimmed page with a yolk ring round the highlighted item; a theme card with the egg, "1 of 6", a small EN / TL switch (instant, remembered), Skip, Back, Next / Finish.
  Button names stay as on screen. Phone: the card sits at the bottom, or the top when the item is low; it never covers the item. No motion with reduced motion. Arrow keys move.
- The code and CSS load only when it shows: a page load for someone who has seen it fetches neither.
- A new screen element a step points at carries `data-tour`; a renamed button means editing its words in `guide-steps.js`.
