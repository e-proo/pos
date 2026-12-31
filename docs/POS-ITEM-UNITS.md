# Item measurements and unified inventory (approved design)

Owner decision: a single physical stock balance per item/location with automatic
conversion; no separate balance for sealed cartons, no workflow to open a carton.
The display is a mathematical equivalent, not a claim that packages remain sealed.

## User journeys
- An ordinary item still requires the current item form and no unit setup.
- A packaged item has an explicit base measure (piece, kg, litre, metre), named
  alternate units, exact factor per unit, and a purchase default. The source
  quantity and base equivalent are shown together, not two stock balances.
- A count opens at the selected location, displays current balance in base and
  equivalent packages, offers packages + loose base units, previews total and
  difference, and commits through the existing stock count transaction with
  reason, stale-stock rejection and idempotence.
- Receiving selects a unit and number of units; supplier price is explicitly
  labelled per chosen unit. Existing invoice/cost calculations consume the
  equivalent base quantity. The stored factor is historical, not a live lookup.
- Selling uses a selected unit and price per that unit; carton barcode selects
  the exact unit. Mixed unit lines share one stock balance. Historical sale
  quantities, prices, discounts, unit name/factor and base quantity survive
  catalogue changes and must be used for returns/reprints/estimates.
- Legacy items keep their original quantities, prices, receiving factors and
  linked multi-pack records. No data inference that converts their balances.
  Old receiving factor can be displayed as a generic pack. Explicit setup
  assigns the base label without moving stock.

## Correctness gates (before cashier distribution)
1. Schema expansion only. Compatibility for old item/sale/receiving rows, no
   backfill changing stock/finance. Stop on incompatible legacy linked packs.
2. Exact decimal conversion to existing DECIMAL(15,3); reject precision loss,
   negative/zero conversion factors and overflow. Piece base disallows fractional
   units after explicit configuration. No regrouping historical receipts.
3. Unit metadata is item-scoped, writes under the item lock and revision checks.
   Barcode namespace ambiguity never selects the wrong item; no price override
   from an untrusted request. Units sold are snapshots even after deactivation.
4. Sales demand, warning, inventory ledger, deficit and returns use the same
   canonical base quantity; sale money uses the actual sold measure and price.
   Invoice, receipt, customer/supplier accounts, tax, reports and reprints must
   reconcile. All existing security, idempotence and permissions remain.
5. Verify examples: 20×30=600; sale 5→595=19×30+25; count 18×30+25→565
   (−30); 25 kg bag, 250 g sale, mixed quantities; two pack sizes, price per pack
   not exactly divisible into base price; stale revision, concurrent sale,
   duplicate/reused barcode, negative balance, suspended cart, full/partial return.
6. Arabic RTL and English LTR: responsive at 360/390, 768, 1280; keyboard and
   scanner; labels and 44px actionable touch targets; immediate read-only preview,
   inline errors and retained inputs. No external fonts or new visual framework.
7. Validate clean install + upgrade with existing data, targeted DB/browser
   regression; privately sign only after acceptance. No live cashier changes.

## Why not use the legacy linked multi-pack fields?
They link separate item records and can affect existing FX price-source
semantics. A separate declared unit profile makes the new model opt-in.

## Local acceptance evidence
- PHP 8.4.29 and MariaDB 11.8.9: focused stock, item, sale, receiving and
  controller suite, 164 tests / more than 1,000 assertions, including concurrency.
- Chromium with Arabic/YER and zero default quantity decimal places:
  48 checks passed (360/390/768/1280px, setup, count, fractional weight,
  mixed-unit sale, receiving, return, foreign-price invoice, stale revisions).
- Additive upgrade rehearsed from the previous development revision:
  existing stock, historic sale cost/quantity and financial rows unchanged;
  existing items remain unconfigured until explicitly opted in.
- Linked returns use the original sold unit; a partial return of loose
  pieces from a carton sold as one unit needs a separately agreed refund
  allocation rule. Quick receiving uses the configured default purchase unit.
- This is development evidence only. The cashier has not been changed.
  Distribution requires the signed comprehensive application update path.
