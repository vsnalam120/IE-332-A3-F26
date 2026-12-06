# IE332 A3: starting data reference | 2026Fall

All records and operating rules are fictional. Import `veo_setup.sql` once into a new empty database named `veo_starter`. The SQL creates tables and inserts data; it does not create/select/drop a database. Do not import over your existing work.

## Starting tables

| Table | Rows | Meaning |
|---|---:|---|
| a3_users | 5 | Website accounts and roles; customer accounts link to riders |
| a3_riders | 300 | Fictional riders |
| a3_locations | 8 | Locations with parking and charging capacity |
| a3_bicycles | 120 | Current bicycle status, battery and location |
| a3_trips | 8,126 | Customer rides or canceled attempts |
| a3_suppliers | 5 | Spare-parts suppliers |
| a3_parts | 12 | Part types and current stock |
| a3_purchase_orders | 60 | Orders for one part type each |
| a3_maintenance | 70 | Repair jobs with assignment and parts needs |
| a3_charge_sessions | 44 | Charging sessions |
| a3_allocation_plans | 1 | Relocation plan and move allowance |
| a3_allocation_targets | 8 | Ready-bicycle target by location |
| a3_transfers | 60 | Staff relocation records |

Snapshot: October 29, 2026, 18:00 campus time. Trips cover August-October: 7,774 completed, 344 canceled, 8 active. New operations use actual current times, so choose their dates when checking results. Counts change after valid operations.

## Demo website accounts

| Username | Initial password | Role | Rider ID |
|---|---|---|---:|
| manager_demo | A3-Manager-2026! | Manager | none |
| tech_demo | A3-Tech-2026! | Technician | none |
| tech2_demo | A3-Tech2-2026! | Technician | none |
| customer_demo | A3-Customer-2026! | Customer | 1 |
| customer2_demo | A3-Customer2-2026! | Customer | 2 |

These are application credentials, not MySQL or Purdue credentials. Database rows store password hashes. The two customer accounts have no active ride initially. If server hosting is announced later, change demo passwords before sharing that hosted application. The public HTML showcase must not include account passwords.

## Reference case

B017 is at Engineering in maintenance with 10% battery. Repair 8 belongs to tech_demo and needs one brake pad set (part 3), with stock 0. Order 11 supplies three sets. After receipt and repair, stock is 2; after charging, B017 has 100% battery. Transfer 11 moves it to Library. A customer then starts a ride and returns it to Dormitory with 90% battery. Record generated trip and charge IDs rather than assuming fixed values.

One inventory unit of part 3 is one complete replacement set. Part 1 is Brake rotors. Current stock already reflects historical activity; do not replay past receipts or repairs. Historical movement endpoints may have gaps and are not GPS routes.


October 1, all locations: 8 completed trips and 4 distinct riders; Library starts: 4 trips and 3 riders. October 10: 0 trips and 0 riders. Initial readiness: 80 of 115 nonretired bicycles (69.6%). Initial count expectations apply before website operations; consistency checks should still pass afterward.

Keep supplied IDs and baseline records. If your extension adds tables, provide a separate migration SQL file and update your ERD; do not silently rewrite the baseline import. E5 report tables are intentionally not supplied.
