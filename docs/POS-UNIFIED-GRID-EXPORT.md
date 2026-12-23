# Unified native table, chart and barcode export

The current customer-management work branch uses one local export entry point
for Bootstrap tables and POS read-only data-table components. Existing
financial print contracts are reused rather than replaced. No database
migration or live data adjustment is involved.

- PDF uses the shared PrintDocument model and local embedded Arabic fonts;
  it does not print the browser page, toolbar or URL.
- Excel is a native XLSX workbook, RTL when the document is Arabic. It
  contains metadata and tabular data (plus summaries where the report
  supplies them). Explicit numeric fields use numeric cells when safely
  parseable; item codes and literal text remain strings, never formulas.
- Bootstrap server grids use their existing authorized query, active filters,
  search, sort and visible columns. All matching rows are requested; a
  truncated response or more than 5,000 rows is rejected explicitly.
- POS server-backed lists have read-only projections at the existing route
  with `format=pdf-data`: customer aging/follow-ups, supplier payables,
  historical FX rates, FX source/review/history lists, quick receipts and
  inventory deficits/history. Page-local searches are explicitly scoped to
  that page. Local tables export their matching loaded records. Form editing
  tables are intentionally not exported. Existing customer statement and
  supplier report dedicated export/print flows remain scope-aware.
- Optional legacy formats retain `POS_EXTRA_EXPORT_FORMATS=on` opt-in;
  PDF and Excel remain the ordinary choices.
- Graphical reports produce native vector PDF charts and XLSX source data
  according to current visibility, including the cost/profit choice.
- Item and kit barcode sheets are native vector PDF, using configured label
  geometry and A4 pagination. Print at Actual Size (100%); do not fit to page.
  Printing does not create or update item barcodes.

## Acceptance

Reproduced with PHP 8.4, MariaDB 11.8, headless Chromium 156 on a fresh,
disposable loopback DB (not shop data), Arabic/YER, network requests limited
to localhost:

- `tools/acceptance/pos-grid-export-unified.py`: 120 PASS assertions,
  including the 113 existing operational/financial reconciliation assertions;
  real PDF and XLSX downloads for items, XLSX customer directory, XLSX FX
  rates, vector graphical PDF and native graphical XLSX, actual item barcode
  route PDF.
- Additional authenticated HTTP smoke checks: 10 read-only export routes
  returned valid native models, including populated customer aging and
  supplier payables, plus empty-result cases; supplier report PDF and XLSX
  downloaded successfully.
- `node tools/acceptance/pos-graphical-export.cjs /tmp/graph.pdf`: 7 native
  graphical cases (visible summaries, raw values, RTL and row limit).
- `php tools/acceptance/pos-barcode-sheet.php | node tools/acceptance/pos-barcode-sheet-render.cjs /tmp/labels.pdf`
  and `python tools/acceptance/pos-barcode-sheet-geometry.py /tmp/labels.pdf`:
  multipage A4, physical dimensions, quiet zones, EAN-13 independently
  decoded from PDF vector bars, no URL text and invalid selection rejection.
- PHP/JS syntax and FinancialPrint locale-key parity passed.

Real thermal/A4 printer and physical barcode scanner acceptance are still
required at the shop. These automated checks do not certify all device/driver
settings or a complete production release.
