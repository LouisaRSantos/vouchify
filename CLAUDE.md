# Vouchify

Shopify voucher system for BF Egg Reseller (store `bounty-eggs-reseller.myshopify.com`).
A customer whose egg delivery had broken or missing eggs files a claim. Staff verify it.
An approved claim becomes a single-customer Shopify discount code, emailed to the customer.
Vouchify tracks each code as usable or used and logs every change.

## Stack
- Laravel 13, PHP 8.4, MySQL (XAMPP `127.0.0.1:3306`, db `vouchify`, user `root`, no password).
  Read-only connections: `erp` is BOS (the company ERP, table `net_delivered`), `bvap` is the item names view.
- Local: `php artisan serve`. Apache is not used.
- Production: InMotion cPanel shared hosting. No daemons, no Node. Scheduler and queue run from cron.
  Build assets locally (`npm run build`).
- UI: Blade shells + Alpine.js + `fetch` for data. Phone-first.
  Colours orange `#ff9a00`, coral `#ff8391`, brown `#2b1a0d`. Fonts Anybody, Plus Jakarta Sans.
- Time zone `Asia/Manila`. Money is DECIMAL, never float.

## Performance budget (strict, enforced in code)
3 queries per request including session and auth. 200 ms server time. A module on screen in under 1 s.
Details: `docs/optimization.md`.

## Commands
- PHP 8.4 is `C:\Users\HP\php84\php.exe` (portable, 8.4.29). XAMPP's PHP (`C:\xampp\php`) is 8.2: never use it.
  `.vscode/settings.json` puts `C:\Users\HP\php84` first on PATH in VS Code terminals. Run `php -v` first;
  if it shows 8.2, use the full path.
- Its `php.ini` (`C:\Users\HP\php84\php.ini`) needs `pdo_sqlite` and `sqlite3` (tests), OPcache with
  `opcache.enable_cli=1` (speed, see `docs/optimization.md`), and `curl.cainfo` / `openssl.cafile` set to
  `C:\xampp\apache\bin\curl-ca-bundle.crt` (Shopify calls fail on SSL without it). Check with `php -m`.
- MySQL is XAMPP's. Apache is not used.
- `php artisan serve --port=8765` run the app. Port 8000 is another app on this machine: never use it for this one
- `php artisan test` run tests (in-memory SQLite, see `phpunit.xml`)
- `php artisan test --filter=Name` run one test
- `node --test "tests/js/*.test.mjs"` run the browser code's tests
- `vendor/bin/pint --dirty` format changed files
- `php artisan migrate` run migrations
- `php artisan queue:work --stop-when-empty` and `php artisan schedule:run` mirror the production cron
- `php artisan vouchify:warm-cache` after every deploy and every `cache:clear` (a page never fills a cache, `docs/optimization.md`)
- `npm run build` build assets

## Never
- Never build a feature without a plan the user has approved. Never start the next slice unasked.
- Never exceed 3 queries per request. Fix the route; do not raise the limit.
- Never use float for money. Never store Shopify IDs as numbers.
- Never write to the ERP.
- Never make bulk or looped Shopify writes without the user's explicit OK.
- Never call Shopify or BOS inside a page or JSON request. Use a job.
- Never let tests reach Shopify: use `Http::fake`.
- Never read or edit `.env`. Ask the user. If the user allows you, then you should read/edit. Config comes through `config/*.php`.
- Never git push, and never run `db:wipe`.
- Never decide an item in `docs/rules.md` "Open" silently.
- Never change the look or UX of `docs/design/prototype.html` or `prototype-v2.html` without the user's OK.
- Never put data in a Blade shell. Never log or print secrets.
- Never copy a rule into a second doc. Each rule lives in one place.

## Which doc to read when
| Doc | Read it when |
| --- | --- |
| `docs/workflow.md` | Starting any task. It is the loop to follow |
| `docs/progress.md` | Starting any task, and after finishing a slice. Holds the slice list and **Next** |
| `docs/optimization.md` | Adding or changing a route, a query, a page, or a test for them |
| `docs/design.md` | Building or changing any screen, layout, nav, component, font, colour or animation. The prototype is `docs/design/prototype.html`; Items, Settings, Users, Roles, Audit logs and API logs follow `prototype-v2.html` |
| `docs/rules.md` | Touching requests, approval, ERP, money, customers, logging, import, or an open question |
| `docs/shopify.md` | Touching Shopify: token, discount codes, usage sync, or a test that could reach the store |
| `docs/vouchify-phase1.md` | Touching tables, columns, stages, background jobs, special cases or the sheet import mapping |
| `docs/pilot.md` | Touching the pilot: the sheet sync, Google Form (imported) requests, the old app, RA confirm, auto-approval |

## Keeping this map current
- A new area with its own rules gets a proposed doc in `docs/` (see `docs/workflow.md`), written only after OK,
  and a new row in the table above.
- Keep this file under 100 lines. Move detail into a doc.
- When a rule changes or the user corrects you, update the matching doc in the same slice.
