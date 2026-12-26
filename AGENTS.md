# AGENTS.md — KreaProducts

**GitHub privacy** — Never publish private or sensitive information in public GitHub repositories, issues, pull requests or releases. Verify the destination and visibility. Review every outgoing commit, including metadata and files deleted later, plus logs, screenshots and artifacts. Keep secrets out of Git. Use synthetic or sanitized examples. If in doubt, stop publication and report privately without quoting the data. Privacy takes priority over synchronization.

KreaProducts is a GPL-3.0-or-later external Dolibarr module. Source PHP lives in
the module root, `class/`, `lib/` and `core/`; the stock PWA lives in `stockapp/`.
The descriptor declares PHP 7.3+ / Dolibarr 19+. Verify API behavior against the
target installation; current integration work targets Dolibarr 24.0.2.

- Keep root `VERSION`, the module descriptor and released changelog version aligned.

- Technical-sheet MRP tables follow the kit components table in
  `associatedProducts.php`: content-sized numeric columns, flexible names at
  90% body text size, and native responsive wrappers. Follow the installed
  [Dolibarr table guidance](https://fin.degema.pt/admin/tools/ui/content/tables.php).
- Preserve native Product, Nutritional, ProductAllergens, supplier-price and MRP
  lifecycles, triggers, permissions and parent-based entity sharing. The Degema
  group shares one product catalogue across almost all entities: shared products
  may be edited from any entity that sees them via `getEntity('product')`.
  A write path must never skip entity scoping entirely. Trigger-driven cost and
  selling-price propagation (invoice cost sync, `ProductUpdater` cascade,
  selling-price sync) writes every product in the visible tree, including shared
  products owned by a parent entity.
- REST routes live in `class/api_kreaproducts.class.php`. The food-setup workflow
  is isolated in `class/KreaProductsFoodSetupService.class.php`; it preserves
  missing declarations, saved decimal text and omitted values/relationships.
  Manual writes require `KreaProductsNutritionEditPolicy::canEdit()`, explicit
  owner entity, confirmation, reviewed revision, parent/row locks and readback.
- [Stock movement reads](doc/stock-movements-read-api.md) inherit their company
  from the warehouse. Require exact ownership even with stock sharing. Keep
  inventory-only permissions in the inventory subclass. Run
  `php tests/run_stock_movement_read_api_tests.php` and the inventory suite.
- [Inventory reads](doc/inventory-read-api.md) use a dedicated query service.
  Scope lines by their parent, keep counted zero distinct from a missing count,
  and avoid the mobile getter because it may normalize references on read.
  Run `php tests/run_inventory_read_api_tests.php` with PDO SQLite.
- Supplier purchase prices use `class/KreaProductsPurchasePriceService.class.php`
  and [the purchase-price contract](doc/purchase-price-api.md). Preserve the
  verified bound native price ID, supplier reference namespace, all ancillary
  fields, history and triggers. Never invoke the unbound `update_buyprice`
  fallback: it can delete another product's supplier-price row. Reject unsupported
  FX/rounding/native-normalization cases before calling the mutator. Lock supplier
  before price rows consistently; no plain reads may establish a stale snapshot
  before current locks in an applying transaction.
- Manual cost propagation uses `ProductUpdater::recalculateProductCostTree()`:
  recalculate the connected effective recipe graph bottom-up without buy-sync
  flags, retain purchased leaf costs and keep automatic changed-source costs
  authoritative. Dismantling remains a separate allocation followed by forced
  propagation of its saved outputs; never treat it as a manufacturing sum.
  Run `php tests/run_price_cascade_chain_tests.php` and
  `php tests/run_manual_cost_controller_tests.php` for this path.
- Automatic supplier-price changes use `KreaProductsAutomaticPurchaseCostService`
  from native buy-price triggers. Read the bound saved row, preserve weighted net
  invoice costs while invoice price-row triggers are suspended, then allocate
  disassembly outputs before recipe propagation. Run
  `php tests/run_automatic_purchase_cost_tests.php` and
  `php tests/run_automatic_disassembly_chain_tests.php`. Unsupported dynamic,
  ancillary and foreign-currency price rows warn instead of inventing costs.
  The separate KreaTools legacy invoice-cost cron must defer to KreaProducts;
  KreaTools 1.10.2 adds this ownership guard. Keep both components compatible.
  Cost-only allocation multiplies the source unit cost by the positive BOM input
  quantity before dividing among outputs. Keep that normalization separate from
  existing stock conversion and audited exact-output valuation.
  Native supplier-price events use the `productsupplierprice` sharing domain;
  keep this separate from selling-price sharing and the REST owner-only writes.
- Run PHP lint on changed files and `php tests/run_food_setup_api_tests.php` for
  the food API. Existing nutrition checks are
  `php tests/run_nutrition_ajax_policy_tests.php`,
  `php tests/run_nutrition_copy_tests.php`,
  `php tests/run_nutrition_copy_values_tests.php` and
  `php tests/run_nutrition_scope_warning_tests.php`.
  `php tests/run_nutrition_save_tests.php` covers the unified form's save policy.
  Tests use isolated doubles;
  never provide live ERP credentials or exercise fiscal/stock records as tests.
  Run `php tests/run_purchase_price_api_tests.php` for supplier-price contracts.
  Run `php tests/run_supplier_price_sync_tests.php` and
  `php tests/run_transactional_price_sync_tests.php` for trigger price syncs;
  `php tests/run_price_cascade_chain_tests.php [mids] [tops] [depth]` runs the
  whole cost/selling-price chain and accepts larger tree sizes.
- Record unreleased behavior in `ChangeLog.md`; a source push is not a release
  or deployment. Deploy native endpoint source before enabling dependent MCP
  tools; preserve the current module/configuration and rollback source. Read
  [the food-setup API contract](doc/food-setup-api.md) before changing it.
- No schema migration or module disable/re-enable is needed for food-setup API
  source changes. Refresh the REST API discovery/cache for the installed version
  and restart/reload PHP opcode cache through the established deployment route.
  Production writes, permission changes and deployment require separate authority.
