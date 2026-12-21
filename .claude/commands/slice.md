---
description: Run the Vouchify workflow loop for one slice
argument-hint: [slice number or name]
---

Run the workflow in `docs/workflow.md` for this slice: $ARGUMENTS

If no slice was given, use the **Next** line in `docs/progress.md`.

1. Read `CLAUDE.md`, `docs/progress.md`, and the docs the CLAUDE.md table says apply.
2. Post the plan, with the query count per route, then stop and wait for my OK. Write no code yet.
3. After my OK: build one small slice, run pint, tests and the query budget check, report with real
   numbers, and update `docs/progress.md`.
4. Do not start the next slice.
