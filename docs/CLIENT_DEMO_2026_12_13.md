# Client demo — 13 December 2026

Demo-only branch: demo/factory-client-20261213. Do not merge or deploy to live without separate approval. No production database, credentials, notifications, or integrations may be used.

## Setup gate
Use a fresh private staging environment, isolated MySQL database and newly generated APP_KEY and administrator password. Use the existing DatabaseSeeder (171 client master variants, raw materials, board profiles, BOMs, opening stock) only on the new demo database. No migrate:fresh or seeding against an existing database. Disable external mail/WhatsApp, use isolated cache/session/queue and restrict access to the demo operator. Verify dependency audits and CI first.

## Demo sequence (about 25 minutes)
1. Login and choose 3D Carton business unit. Show customer/product master and raw materials.
2. Products > Carton Weight / BOM Audit: filter by the exact matches 53 x 27 x 27 cm (5-ply 590 g), 41 x 32.5 x 30.5 cm (5-ply 600 g), and 31.5 x 26.5 x 26 cm (3-ply 245 g). Other reference values may be shown as sheet-only observations, not linked to a product without matching recorded ply. Show reference source, exact dimension/ply matching and operator measurement precedence. At 1,000 pieces, 590 g implies 590 kg finished weight, not paper consumption.
3. Select a verified active BOM for a real catalog product. If no exact reference match with a verified BOM exists, show the weight audit separately and use an independently verified BOM for the transaction chain. Never activate a review-required BOM. Explain 5% planned wastage only if the selected recipe actually specifies it.
4. Demonstrate purchase/receipt with illustrative demo quantities and actual landed cost per kg, then a quotation, sale and production order. Clearly label any assumed quantities, prices, exchange rates and costs as demo inputs.
5. Complete production using the verified material recipe, show FIFO material consumption, actual finished quantities and stock movement. Reconcile opening + receipts - consumption +/- authorized adjustments = closing.
6. Show estimated vs actual cost, realized margin, invoice/payment, ledger and balanced trial balance. Commercial markup is not an actual labor expense.
7. Switch to Syrup Pack and demonstrate separate data scope. Do not perform live shareholder distributions, messages, or real payments.
8. Export the review-required BOM worksheet and ask the client to validate all unresolved paper-specific amounts, GSM, units and source weights.

## Source reconciliation before runtime
The existing 171-row JSON master, using the current seeder's ply parser and exact dimension tolerance, yields 11 matching catalog rows across 3 distinct dimension/ply combinations. This is a static check, not a database rehearsal. Seeded calculated BOMs are drafts: review and activate a suitable calculated recipe only inside the disposable demo environment, explicitly labeling its assumptions. Do not activate zero-quantity/review-required templates.

## Acceptance checklist
- [ ] Dependency audits green, PHP regression and Chromium smoke green on final commit.
- [ ] Private demo environment and isolated DB verified; user login works.
- [ ] Seeded master counts and factory reference matches reviewed.
- [ ] Rehearse purchase to production to sale to ledger; save transaction IDs and screenshots.
- [ ] Verify no cross-unit leakage, duplicate stock deduction, or accounting imbalance.
- [ ] Present the 18 measurements as provisional handwritten transcriptions, not approved recipes.
- [ ] Preserve production and historical data; reset only the disposable demo database if needed.

Historical CI on factory reference commit d18d8b4 passed 297 tests / 9,173 assertions and financial smoke; security gate failed for symfony/http-foundation CVE-2026-108082 and browser execution was blocked before smoke. Current verification is required.
