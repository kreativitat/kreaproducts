# Supplier prices for company-owned products

These routes complement Dolibarr 24's native supplier-price lifecycle while
preserving fields omitted by its collection API:

- `GET /kreaproductsapi/production/products/{product_id}/purchase-prices/{price_id}`
- `PUT` to that same route for one existing identity.
- `POST /kreaproductsapi/production/products/{product_id}/purchase-prices` for a
  new identity.
- `POST /kreaproductsapi/production/products/{product_id}/purchase-prices/set`
  for a reviewed create or update. The literal POST has its own path.
  Restler filters by HTTP method before matching the numeric GET/PUT routes.

Native purchase-price creation/modification (including these API writes) also
synchronizes `product.cost_price` when global automatic cost synchronization and
the product's purchase-sync flag are enabled. The exact saved supplier row's HT
unit price, after its percentage discount, becomes the source cost. Active
automatic disassembly BOMs allocate it to their outputs, then dependent recipes
recalculate. No stock movement or manufacturing order is created by a price edit.
Cost-only allocation uses the saved source unit cost multiplied by the BOM's
positive input quantity, divided by its total positive output quantity. For
example, 2.04 kg at 28.64/kg producing six units gives 9.7376 per output unit.
This input normalization applies to automatic price refresh and explicit cost
propagation; the existing stock-conversion and audited exact-output paths are
separate.
During supplier-invoice validation, the final weighted net invoice cost remains
authoritative; intermediate supplier-price row updates do not override it.
Dynamic expressions, charges/absolute discounts and foreign-currency price rows
require manual review and produce a warning instead of a guessed product cost.
Allocation/persistence failures fail the native write and its enclosing transaction.
Native automatic synchronization follows `getEntity('productsupplierprice')`
for the bound supplier-price row and `getEntity('product')` for its product.
The separate invoice workflow in `KreaProductsSupplierPriceSyncService`
still selects and locks prices by the invoice company. An invoice in a child
company will therefore skip a tier stored in a different company. Check the
installed automatic cost service before rollout. Version 4.24.16 checks the
current price company during the trigger. Version 4.24.17 supports visible
shared prices. The native bound update runs its trigger in the selected
company before this service restores storage.

## Ownership and saved state

All writes require explicit integer `entity_id` and `confirm: true`.
`dry_run` defaults to `true`. Only HT prices are supported. The selected
company must own the product, even with catalogue sharing. Each price must
match that product and be visible through `getEntity('productsupplierprice')`.
The third party must have supplier status and belong to the selected
company or be visible through `getEntity('societe')`. Native product rights, product and third-party resource
checks and external-user restrictions apply. Invalid sharing lists fail closed.

The version-1 GET state includes `price_id`, `product_id`, `entity`,
`fourn_id`, `ref_fourn`, `qty`, `buyprice`, `tva_tx`, `availability`,
`price_base_type`, `unitprice`, `preserved`, `revision`. IDs and availability are integers.
Amounts, rates and quantities are decimal strings. `entity` is the stored
price company. Shared rows include `product_entity` as separate proof of
product ownership. Same-company rows retain the original shape.
The SHA-256 row revision uses compact UTF-8 JSON with recursively sorted keys,
unescaped Unicode and slashes, excluding `revision` and `product_entity`.
The `preserved` fields include discounts, charges, default VAT code, local taxes,
NPR, delivery time, reputation, description, barcode, packaging, dynamic-price
identity, multicurrency fields, import key and status. Volatile timestamps/user
metadata are excluded from the revision.

## Original create and patch routes

PUT accepts patches to `buyprice`, `availability` and `tva_tx`. Optional
`fourn_id`, `ref_fourn`, `qty` must match the saved identity. This endpoint never
renames or reassigns a supplier-price row. Apply requires `dry_run: false` and
`expected_revision` from the reviewed GET/preview's `before.revision`. An
already identical patch is `unchanged`. Other stale writes fail with 409.

POST requires `fourn_id`, `ref_fourn`, `qty`, `buyprice`, `availability` and
`tva_tx`. Minimum quantity must be positive. Exact duplicate identities with
the same values are unchanged. Use PUT or the reviewed tier route to change values. The
supplier-reference namespace follows native `productsupplierprice` sharing
rules and rejects a reference already attached to a different product. Product,
supplier and collision locks precede the transaction's first plain DAO read.
The database's native unique `(ref_fourn, fk_soc, quantity, entity)` constraint
remains the final concurrent-creation guard.

Successful POST/PUT returns `status` (`dry_run`, `unchanged`, `confirmed`),
`dry_run`, `before` and `after`. A create preview has `before: null` and
`after.price_id: null`. Apply returns the actual saved ID. Preview performs no
native write or stub creation. Inputs must be representable exactly by the
configured native `MS` quantity and `MU` price precision. Unrepresentable values
fail before a write instead of silently changing an identity or price.

The original PUT retains its strict preflight for historic currency metadata
and native field normalization. A changed row with a NULL description or
noncanonical packaging may require the reviewed tier route below.

## Reviewed tier route

Send the following fields to `POST .../purchase-prices/set`. This example
previews a fractional tier. The net HT price covers the entire minimum
quantity, so `0.012` for `0.001` units gives a unit price of `12`.

```json
{
  "version": 1,
  "entity_id": 8,
  "confirm": true,
  "dry_run": true,
  "fourn_id": 5,
  "ref_fourn": "00042",
  "qty": "0.001",
  "buyprice": "0.012",
  "price_base_type": "HT",
  "tva_tx": "23"
}
```

The supplier reference is exact, nonempty plain text up to 128 UTF-8 bytes.
Preserve leading zeros. Control characters and angle brackets are invalid.
Quantity must be positive, the HT amount nonnegative and VAT within
0–999.9999 with at most four fractional places. Native MS/MU precision applies.
Omit availability. The service preserves it on update and sets zero on create.

The response adds `action`, `product_entity` and a top-level `revision` to the
original result. Review `before` and `after`. The token binds the product owner,
the saved revision or absence, nullable availability and the planned state.
Apply the same request with `dry_run: false` and this token as
`expected_revision`. The saved row's own revision cannot replace it.

| Locked identity | Result |
| --- | --- |
| No matching product, supplier, exact reference and quantity | `create` a new tier. Other quantities stay intact. |
| Exactly one match | `update` the bound row or return `unchanged` if the intended state is already stored. |
| Multiple matches, a conflicting reference on another product or an inexact database collation match at the same tier | 409 before native mutation. |
| Row appeared, changed or disappeared after review | 409 unless the requested state is already stored. |

Previews create no stub, history or trigger event. Apply locks product,
supplier and visible reference rows in that order before plain DAO reads.
Only creation calls `add_fournisseur`. It must have inserted a new row.
Both paths verify the exact native row ID and parent before the bound
`update_buyprice` call. The unbound delete-and-insert fallback is forbidden.

Existing prices keep their original company. New prices use company 1 only
when `MULTICOMPANY_PRODUCTSUPPLIERPRICE_SHARING_ENABLED=1` and the price
scope includes 1. Otherwise they use the selected company. The temporary
native stub and trigger state must also be visible in the selected company.
The service restores the storage company inside the transaction and reads
back the full visible state before commit. No existing rows are migrated.

The tier route restores normalized ancillary columns after native history
and triggers, including SQL NULL descriptions, packaging and availability.
With multicurrency disabled and a EUR base, saved EUR metadata at rate one
is supported when populated amounts mirror the original HT amounts. Those
mirrors follow the new amount and unit price. Active multicurrency, foreign
or inconsistent metadata, dynamic expressions and charges that would round
to zero before cost synchronization return 409. Any persistence or readback
failure rolls back the outer transaction, including native history.

## Deployment and verification

Deploy the API and `KreaProductsPurchasePriceService.class.php` together before
enabling dependent MCP mutations. Refresh REST discovery and PHP opcode cache
through the existing deployment route. No schema migration or permissions
change is included. Roll back the changed source files together. Source push
does not deploy the module or verify live native triggers/concurrency.

Run `php tests/run_purchase_price_api_tests.php` and changed-file PHP lint.
The tests use isolated native doubles and PDO SQLite for SQL predicates and
restoration. They cover ownership, namespace collisions, native precision,
preserved fields, lock order, history, readback and rollback. Verification
against an installed ERP remains separate from these isolated checks.
