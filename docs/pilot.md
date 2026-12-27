# Pilot: old requests side by side with the old app

Plan approved by the user on 2026-12-27. The pilot starts about 2027-01-04. Build one part at a time (`docs/workflow.md`), and
ask before the next. When a part is built, its rules move to `docs/rules.md` and leave this file. Progress is in `docs/progress.md`.

**Goal:** during the pilot, staff can work on Google Form requests in Vouchify, and the old app shows the result.

## The old app
AppSheet on top of the Google Sheet. Customer submits the Google Form > AppSheet checks duplicates > the account specialist (AS)
checks, may edit, returns or endorses > Logistics approves, returns to the AS or disapproves > AppSheet creates the Shopify
voucher. A returned request is closed and the customer files again. The sheet's `voucher_code` is filled at filing:
`CONCATENATE(IF(OR(LEFT(si_number,2)="29",LEFT(si_number,2)="28"),"SDQ",LEFT(si_number,3)), RIGHT("000000"&si_number,6))`.

## Google Form requests
What is built is in `docs/rules.md` (Requests, Google Form requests and Review actions; Old data import, Write back).

## RA requests
What is built is in `docs/rules.md` (RA: the customer's confirmation, Ask for photo).

## Settings
- **Two-way sheet sync** on/off, off by default. Off: no writing, no auto-return, no actions on Google Form requests. Write any
  waiting changes before switching it off.

## Build
| Part | What | Main files |
| --- | --- | --- |
| 0 | "Disapproved" no longer reads as "Approved" (done) | `SheetImporter`, `ImportSheet` |
| 1 | Safe copy in: no backward moves, keep the BOS amount, store the sheet's code (done) | `SheetImporter`, migration |
| 2 | Write back every 5 minutes, the switch, a preview that writes nothing, the "last handled in" column (done) | `GoogleSheet`, `SheetWriter`, `SyncSheetRequests`, settings |
| 3a | Actions on Google Form requests; each marks the row to be written (`sheet_state`; `source` stays `import` = from the form) (done) | review and detail controllers, "Needs you", Dashboard, emails |
| 3b | BOS check, the sheet's code, no double filing, auto-return (done) | `CheckDrInErp`, `CreateShopifyVoucher`, filing, `SyncSheetRequests`, `SheetImporter` |
| 4 | The roles table (done) | review controller, request screen |
| 5 | AS edit (done) | new route, request screen |
| 6 | Auto-approval switch (done) | settings, `CheckDrInErp` |
| 7 | Customer confirms an RA request (done) | new route, customer screens |
| 8 | Ask for photo (done) | new route, mail, bell |

Parts 1 to 5 go live together; 6 to 8 are for RA. If 1 to 5 are not ready for the pilot, Google Form requests stay view only and
pilot staff use Vouchify for new ones.

Queries: review, edit and confirm RA are 3 each and Ask for photo is 2 (the last three are new routes); no other route gains one. Each
part has its own tests; none reaches Shopify or Google; screens are checked on phone and desktop.

## Before turning sync on
1. On a **copy** of the app and sheet, with a test customer (the copy may still make real vouchers): no AppSheet bot or sheet
   script reacts to Vouchify's writes, no formula cell is overwritten, and a Vouchify approval leaves nothing out that the
   AppSheet bot would have filled.
2. The exact "Disapproved" spelling, and the Google Form link in `VOUCHIFY_GOOGLE_FORM_URL`.
3. Edit access on the sheet for the service account.
4. Vouchify is live, with its scheduled jobs and email working.
5. The pilot AS accounts are active and the pilot customers' BOS codes are confirmed.
6. Nobody sorts or deletes rows in the sheet while sync is on (cells are written by row number).

## Open
- Will the RA app send requests during the pilot? If so, someone must handle the old-app specialists' RA requests in Vouchify.
