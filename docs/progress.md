# Progress

**Next:** Slice 0, budget middleware and `assertMaxQueries`. Plan it first and wait for the OK.

Update after every slice: tick it, add the date, set **Next**. Slices after 0 are a draft order;
reorder or split them when planning.

## Slices
- [ ] 0. Query budget (rules in `docs/optimization.md`, Enforcement)
  - Middleware: throws in local/testing over 3 queries, logs over 200 ms to `storage/logs/budget.log`,
    adds a `Server-Timing` header.
  - `assertMaxQueries` test helper.
- [ ] 1. Schema and seeders (roles, permissions, issue types, return reasons, settings)
- [ ] 2. Staff sign-in and permission checks
- [ ] 3. Reference data screens
- [ ] 4. Filing a request
- [ ] 5. ERP check (`CheckDrInErp`)
- [ ] 6. Review flow: return, endorse, approve, covered, rejected
- [ ] 7. Shopify voucher (`CreateShopifyVoucher`)
- [ ] 8. Voucher email
- [ ] 9. Usage sync (`SyncVoucherUsage`)
- [ ] 10. RA scan (`ScanErpReturns`)
- [ ] 11. Customer refresh (`RefreshShopifyCustomers`)
- [ ] 12. Sheet import
