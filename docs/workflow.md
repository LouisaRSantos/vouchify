# Workflow

The loop for every task. Run it in order. Do not skip a step or start the next slice unasked.
`/slice <name or number>` runs it; with no argument it takes the **Next** line in `docs/progress.md`.

## 1. Read context
- `CLAUDE.md`, `docs/progress.md`, then the docs its table says apply.
- Read `docs/rules.md` "Open" before touching anything it lists. If the slice needs an open item, ask.

## 2. Plan, then stop
Post a plan with no code:
- Goal of the slice in one sentence.
- Files to create or change.
- **Query count per route**, as a table: route, auth, data, total. Total must be 3 or less.
- Tests to write, including the `assertMaxQueries` number for each route.
- Open items or questions.

End by asking for the OK, in a paragraph of its own. Build nothing until the user says OK.

## 3. Build one small slice
- One slice is one route, one job, or one group of tables, with its tests. If the plan needs about
  8 files or two routes, split it and propose the split.
- A table is created in the slice that first uses it, not up front.
- Stay inside the plan. If something unplanned comes up, stop and say so.
- No bulk or looped writes to Shopify. No edits to `.env`. No feature the user did not ask for.

## 4. Verify
1. `vendor/bin/pint --dirty`
2. `php artisan test`: all green.
3. Query budget: every new route has a test with `assertMaxQueries`. Hit each route once on
   `php artisan serve` and read `Server-Timing`. Check `storage/logs/budget.log` has no new line.
4. Fix failures before reporting. Never report green without having run it.

## 5. Report
Short, with real numbers:
- What changed (files).
- Verification: pint result, tests passed/failed, queries and ms per route against the plan.
- Anything unplanned, anything skipped, anything the user must decide.
- If something failed or was skipped, say so with the output.

## 6. Update progress
Tick the slice in `docs/progress.md`, set the **Next** line, and stop. Ask before starting it.

## Keeping the harness growing
- **New area, new doc.** When a task brings in an area with its own rules (design, testing,
  deployment, the ERP, the sheet import), propose a new doc in `docs/` for it, like `docs/design.md`.
  Write it only after the user says OK.
- Each doc covers one area, stays short, and holds rules, not history.
- Every new doc gets a row in the `CLAUDE.md` table saying when to read it.
- `CLAUDE.md` stays under 100 lines. If it grows past that, move detail into a doc.
- **Rules change.** When you learn something that changes a rule, or the user corrects you,
  update the matching doc in the same slice. A rule lives in one doc only: change it there.
