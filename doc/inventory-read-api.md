# Stock inventory reporting

Both routes use the authenticated Dolibarr API user and the selected
`DOLAPIENTITY`. No schema change, permission grant, module reactivation or
stock movement is required. Install the shared `KreaProductsStockReadService`
before the inventory read service and the route file. Retain the previous
route and service files for rollback. Keep the shared base while either
stock service uses it. Check REST route discovery after either change.

| GET under `/kreaproductsapi` | Query |
| --- | --- |
| `inventories` | Optional `warehouse_id`, `status`, inclusive `date_from` and `date_to` (YYYY-MM-DD), `page`, `limit` |
| `inventory` | Exactly one of `inventory_id` and the stored `ref`. Optional `lines_page`, `lines_limit`, `only_variances` (0 or 1) |

Pages start at zero and default to 50 records with a maximum of 100.
List results sort by inventory value date and ID descending. Date boundaries
use the configured business timezone. Undated rows are excluded by date filters.
Detail returns the same header with lines ordered by ID. Filtering precedes
pagination. Use `lines_filtered_total` and `has_more` to navigate the lines.
Line counts cover the complete visible selection. When catalog, warehouse or
line scope excludes any stored line, `all_lines_visible` is false and the
monetary total is null. No excluded identities or quantities are returned.

The module stores draft (0), validated or started (1), recorded or closed (2)
and canceled (9). Both the numeric codes and the lowercase names are filters.
Recorded counts can be auto-closed with missing lines. No separate submission
event is recorded. `submitted_at`, `submitted_by`, line `note` and `updated_by`
are null. `updated_at` is the line modification time. Warehouse label and ref
both come from the native warehouse ref. Batch lines remain separate.

Access requires an internal user with stock and product read, mobile stock
read and expected-stock analysis rights. Advanced permissions also require
inventory read. User login requires native user visibility. Cost access follows
the native product statistics view and requires the supplier-price read right
under advanced permissions, or product read under basic permissions.
Every header belongs to the selected company. Lines inherit their parent
and additionally respect populated legacy company columns. Stock and product
sharing apply only to the respective linked records. Deleted products have no
current price or label. The report covers physical product lines.

Quantities and values are decimal strings. The baseline is the stored
`qty_stock` used for adjustments, which may differ from the display-only
business-close reconstruction. A null count is uncounted. Zero is counted.
An unknown baseline has no difference. Nonzero counted minus theoretical
quantities are variances. Prefer positive saved `pmp_expected`, then native
current PMP (including per-company selection), then current product cost.
Current costs are estimates. Multiply at eight decimal places, round each
line to eight places and sum signed values in the company currency. The total
is null without authorization, currency, counts, a counted baseline or a
required price. A zero difference does not need a price for the total.

Run `php tests/run_inventory_read_api_tests.php` for the isolated SQL and
permission regression suite. It uses in-memory SQLite and synthetic data.
