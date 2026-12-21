# Progress

**Next:** Slice 2, staff sign-in and permission checks. Plan it first and wait for the OK.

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
- [ ] 2. Staff sign-in and permission checks, plus `activity_logs` and a command to create the first admin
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
