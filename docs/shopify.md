# Shopify

Proven against the live store on 2026-12-20. Store `bounty-eggs-reseller.myshopify.com`.
Voucher creation order (look up the DR's code first, then create) is in the CreateShopifyVoucher job in `docs/vouchify-phase1.md`.

## Access
- Admin GraphQL API, version `2026-10`. App "Vouchify" in the Dev Dashboard.
- Scopes granted: `read_customers`, `read_orders`, `read_discounts`, `write_discounts` (it also covers reading a code by name, checked live
  2026-12-21), and `read_all_orders` (orders older than 60 days, added 2026-12-23). Protected customer data: Level 1, plus name and email.
- The app ("Vouchify v2") belongs to the store's own organization, so a scope needs no Shopify approval: add it in the Dev Dashboard, create and
  release a version, then **open the app in the store admin** (Apps, Vouchify v2, Open app) and accept. Until then the token keeps the old scopes.
  Check with Settings, Connections, Shopify, **Test** (it lists the live scopes) or `currentAppInstallation { accessScopes { handle } }`.
- Send `variables` as `{}` when there are none: Shopify refuses `[]` ("Invalid variables parameter"); `Shopify::graphql` does this.
- Token: client credentials grant.
  `POST https://{shop}.myshopify.com/admin/oauth/access_token`, form body
  `grant_type=client_credentials&client_id=...&client_secret=...`.
  Lasts about 24 h. Cache it for 23 h. On a 401, fetch a new one once and retry once.
- Header `X-Shopify-Access-Token`.
- Credentials come from `.env` (`SHOPIFY_SHOP`, `SHOPIFY_CLIENT_ID`, `SHOPIFY_SECRET`, `SHOPIFY_API_VERSION`)
  through `config/services.php`. Never read `.env` directly in code. The client is `App\Support\Shopify`.

## Vouchers
Create with `discountCodeBasicCreate`, matching the existing vouchers:
fixed peso amount off, locked to one customer (`customerSelection.customers.add: [gid]`),
`usageLimit: 1`, `appliesOncePerCustomer: true`, no minimum, combines with order discounts,
no end date.
- Always check `userErrors`. A non-empty list is a failure: log it, mark the voucher failed.
- API 2026-10 takes the customer lock as `context.customers.add` (the old `customerSelection` is gone).
- Look a code up with `codeDiscountNodeByCode` (exact). The `code:` search filter of `codeDiscountNodes` is ignored.
- What an existing code is worth and whose it is (one old code read live 2026-12-24; `Shopify::findCode`): on `... on DiscountCodeBasic`, `status`, `asyncUsageCount`,
  `context { ... on DiscountCustomers { customers { id } } }` and `customerGets { value { ... on DiscountAmount { amount { amount } } } }`. Cost 6 points.
  The store's bucket holds 2,000 points and gives back 100 a second.
- Customer IDs: copy them as text. Never retype them. `customers.shopify_customer_id` holds the digits only
  (`9929405431999`); the `gid://shopify/Customer/` prefix is added when calling Shopify.

## Used or not
A used-up code stays `status: ACTIVE`. Decide by `asyncUsageCount`:
0 = usable, 1 or more = used. It can lag a little, so the hourly sync is fine.
Read many at once with `nodes(ids: [...])` (up to 100, `... on DiscountCodeNode { codeDiscount { ... on DiscountCodeBasic
{ asyncUsageCount } } }`, checked live 2026-12-21). An unknown id comes back `null`. The order that used a code comes from
`orders(query: "discount_code:CODE")`, up to 25 codes in one call under aliases (`o0: orders(...)`); with `read_all_orders` every order is searchable.

## Customers
Read with `customers(first: 250, sortKey: UPDATED_AT, query: "updated_at:>='...'")` and the `pageInfo` cursor (`Shopify::customersPage`).
Allowed fields: `id`, `email`, `firstName`, `lastName`, `updatedAt`, `defaultAddress { company }`. **`phone` is refused** (ACCESS_DENIED):
the app has no approval for it, so never ask for it.

## Orders
Read with `orders(first: 50, sortKey: UPDATED_AT, query: "updated_at:>='...'")` and the `pageInfo` cursor (`Shopify::ordersPage`, checked live
2026-12-23: 246 orders from 2026-10-25, 5 pages, about 1 s a page). Orders are named `CRS45524`.
Older orders (the history fill, `Shopify::olderOrdersPage`): `orders(sortKey: CREATED_AT, reverse: true, query: "created_at:<='…' AND created_at:>='…'")`.
With `read_all_orders` the store has 44,270 orders before 2026-10-24, back to CRS1001 (2021-06-25), and 1,377 in the 6 months to 2026-12-23
(`ordersCount`, checked live). A 3-month fill took one run: 378 orders, 9 pages, 9 s.
No DR is on the order (not in tags, note or attributes), and a fulfilled order has no delivery date (`deliveredAt` stays null).
50 orders x 15 line items keeps a page under the query cost limit; the largest order seen had 11 lines.

## Safety on the live store
- No bulk or looped writes without the user's explicit OK.
- Tests that write to the live store: one 1-peso code named `TEST-VOUCHIFY-...`, locked to the
  BIU Tester customer, ending the same day, deleted right after.
- In automated tests, fake the HTTP calls (`Http::fake`). Tests never reach Shopify.
- Shopify calls never run inside a page or JSON request. They run in jobs.
