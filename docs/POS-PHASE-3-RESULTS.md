# POS phase 3: trial shift and recovery
Executed against the POS-3–5 implementation in commit `0e78a54581de476752504afbf58000b968a71c75`, on `pos/development`. All transactions were synthetic in a disposable MariaDB 11.8.9 environment with PHP 8.4.29.

## POS-6: trial shift passed
Daily Sales showed 400 YER on 2026-12-17 for the sale-day tender. On 2026-12-18 it showed 600 net: two later collections (250 + 350) and a separate 200 cash sale, less a 200 cash refund. The unpaid return did not move cash.
- Opening 500; first simulated till count 900; second simulated till count 1,500. Reconciliation difference: zero both days.
- Closing customer debt: 400; customer statement matched the independent opening-debt, collection and return-credit totals.
- Inventory after the shift: A=16 and B=9. All figures use synthetic stock and counts; no shop drawer was counted.

## POS-7: browser simulation and fresh recovery passed
- Chromium desktop and mobile (Pixel 7 profile), with external requests blocked and the local server available: opened the Arabic interface, entered and submitted simulated barcode digits, and completed paid sales. Desktop receipt POS 6: 200 YER; mobile receipt POS 7: 600 YER. Stock fell one per SKU to A=15/B=8. Cash was synthetic.
- Restored the disposable source to a separate, initially empty schema. The full ordered SQL re-dump matched byte for byte before verification. Both matched all 52 migration entries, latest receipt POS 7, customer balance 400, stock A=15/B=8, two collections and two linked returns. A separate app process signed in and opened the receipt and debt statement on the restore; a marker written to the restored copy only confirmed the app was not reading the source.
- The barcode reader is waived by the owner; keyboard-input emulation was used. These results do **not** verify the shop computer, actual phone or that shop's LAN routing while its WAN is disconnected. On 2026-12-18 the owner accepted desktop/mobile browser emulation in place of testing on the shop's physical devices and LAN. POS-7 and phase 3 are closed on that basis; the on-site check below is optional and is not a prerequisite for closure.

## Reproduce without using store data
1. Use the accepted phase-2 isolated fixture, including the previous-day fixture hook. Run `pos-phase3.py` for the read-only shift checks, then `pos-phase3-browser.py` using Python Playwright and Chromium (on a clean fixture; the browser test writes two sales).
2. Use separate source and empty destination **test** schemas. Use the normal MariaDB credentials mechanism, not passwords in commands or reports. Dump the source with `mariadb-dump --single-transaction --skip-comments --skip-dump-date --skip-extended-insert --order-by-primary`; restore into the empty target. Re-dump the target with the same switches and compare bytes. Verify the latest receipt, statement and stock by opening the app connected to the restored copy, not the original. Do not commit the SQL dump.
3. Optional on-site verification before a shop rollout: use the trial server with a disposable test database; keep local Wi‑Fi/router and server up while disconnecting only the external Internet uplink. On the shop computer and the phone visit the same LAN URL, use the Arabic register, type a synthetic barcode and submit a synthetic cash sale. Record whether each device receives a valid receipt and the item stock drops once. Do not repeat the already-verified backup restore or use a physical barcode reader for this step.
