# Stock movement reporting

`GET /kreaproductsapi/stock-movements` reads posted movements using the
authenticated internal API user and the selected `DOLAPIENTITY`. It reads
stock directly, so the reception module and its rights are unnecessary.

The stock and KreaProducts modules must be enabled. Access requires
`stock->lire`, `product->lire` and `kreaproducts->stockmobile->read`.
A movement inherits its company from its warehouse. Both the exact company
and the native stock scope must match, even for shared warehouses. A linked
product must be visible in the native product scope. Legacy rows without a
product ID remain visible. Missing or inaccessible linked products are
excluded from both the page and its count.

## Query

All filters are optional and combined with AND. Unknown parameters, including
a company override, and invalid values return 400. An inaccessible or missing
warehouse returns 404. Missing reporting rights return 403.

| Parameter | Meaning |
| --- | --- |
| `warehouse_id`, `product_id` | Positive integer IDs |
| `date_from`, `date_to` | Inclusive local days in `YYYY-MM-DD` on `datem`, using `KREAPRODUCTS_BUSINESS_TIMEZONE` or the server timezone |
| `movement_type` | 0 manual entry, 1 manual exit, 2 automatic exit, 3 automatic entry |
| `origin_type` | `invoice_supplier`, `order_supplier`, `reception`, `facture`, `inventory`, `mo` or `manual` for null or empty origins |
| `inventory_code` | Exact case-sensitive code, up to 128 characters. `QB` excludes `qb` and `QB-2`. |
| `label_contains` | Case-insensitive literal substring, up to 255 characters. Percent, underscore, exclamation mark and backslash are literal. |
| `direction` | `in` for positive or `out` for negative quantities. Zero matches neither. |
| `page`, `limit` | Zero-based page, default 0. Page size 1–100, default 50. |

For supplier receipts, use `?origin_type=invoice_supplier&direction=in`.
For a waste code use `?inventory_code=QB&direction=out`. Search labels
separately when codes are missing. Deduplicate by company and movement ID.

## Evidence

The response contains `entity_id`, `items`, `page`, `limit`, `total` and
`has_more`. The filtered total covers all matching rows. Ordering is by
movement time then movement ID, both descending. Each item includes

- `id`, `entity_id`, `warehouse_id`, `warehouse_ref`, `warehouse_label`,
  `product_id`, `product_ref`, `product_label` and `batch`. Both warehouse
  fields use the native reference. Only the label is HTML-decoded.
- Signed `qty` and stored unit `price` as decimal strings. Price is null
  when absent, when company currency is unavailable, or when advanced
  permissions require supplier-price read and the user lacks it.
- `movement_type`, ISO-8601 `moved_at` with local offset, and `created_at`.
  Dolibarr 24.0.2 has no independent creation timestamp. The mutable
  `tms` records the last update, so `created_at` is null.
- `label`, `inventory_code`, original `origin_type` (including null, empty
  and custom origins), and positive `origin_id` or null. No source
  documents are opened. `author` contains only `id` and `login` when the
  user can read users and the author is in scope. Otherwise it is null.

The response decodes HTML5 entities in `label`, `product_label` and
`warehouse_label` as UTF-8 text. Preserve nulls and escape text for its
display context. References and codes retain their stored spelling.
`label_contains` still searches the stored text before decoding.

## Verification and release

Run `php tests/run_stock_movement_read_api_tests.php` and
`php tests/run_inventory_read_api_tests.php` with PDO SQLite.
Both use synthetic in-memory fixtures. For an authorized release, retain
the prior files and install the shared `KreaProductsStockReadService`
before both query services. Publish the route file last and refresh REST
discovery and PHP opcode caches. Check both stock reports before enabling
dependent clients. Roll back the route and inventory service before removing
their new dependencies. No migration, module reactivation or grants are needed.
