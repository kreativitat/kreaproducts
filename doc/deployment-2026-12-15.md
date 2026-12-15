# Automatic cost propagation deployment — 2026-12-15

## Installed source

KreaProducts **4.24.15**, pinned to
[`5b5bcc7`](https://github.com/kreativitat/kreaproducts/commit/5b5bcc73f347c43f7c85d11a5b12bfeb0fd35ed4),
is installed on `fin.degema.pt` (Dolibarr 24.0.3; CLI PHP 8.2.36).
Native supplier-price creation/modification now synchronizes the saved net unit
cost, allocates disassembly outputs and propagates dependent recipe costs.
Supplier-invoice validation retains its weighted net cost as the authoritative
source. Automatic settings remain effective; unsupported dynamic, ancillary or
foreign-currency rows require review rather than an invented cost.

A separate legacy KreaTools scheduled job was overwriting costs directly from
raw supplier-invoice unit prices. Its last-run timestamp matched the observed
overwrite. KreaTools **1.10.2** now returns native cron success without that bulk
write whenever KreaProducts is enabled, including when automatic synchronization
is disabled. This companion guard is required to preserve cost ownership.

The initial nine-file overlay installed 4.24.14 from `23b3044`; the subsequent
four-file overlay installed 4.24.15. The final nine KreaProducts runtime files
and two KreaTools runtime files match their pinned source hashes. Existing
production Git state, unrelated source and file modes were preserved. Descriptors
were installed last, after allowing normal opcode timestamp revalidation.
No schema, module reactivation, permission or scheduler configuration change
was required.

## Verification

- [Release CI](https://github.com/kreativitat/kreaproducts/actions/runs/49563024206)
  passed PHP 7.3/8.2/8.4 lint, PHP 8.2/8.4 regression runners and the stock-app
  build. All 18 isolated runner suites also passed in a network-isolated container.
- The native integration passed twice on the existing disposable Dolibarr 24.0.2,
  PHP 8.2.35 and MariaDB 11.4.13 installation. Successive source-price changes,
  disassembly allocation, recipe propagation and failure rollback were verified;
  fixture writes were rolled back. No live fiscal or stock records were used
  as test fixtures.
- Staged/installed PHP lint and the new isolated runners passed on production
  CLI PHP. KreaTools' five isolated regression scripts passed separately.
- The authorized correction used the reported product's normal native supplier
  price form, without manually editing product cost or invoking propagation.
  Readback confirmed the automatic source/output allocation and BOM total.
  The original selected company was restored; no stock movement or invoice
  was created by this correction.
- A read-only invocation of the guarded legacy job returned success with its
  explicit skipped message. Its existing registration and enabled status remain
  unchanged. The live About page displayed 4.24.15; the BOM page had no captured
  browser console errors. Final readback confirmed all 11 runtime hashes and
  the corrected costs.

## Recovery

Protected source backups outside the webroot:

- `/home/degemapt/backups/kreaproducts-4.24.14-20261215T141622Z`
- `/home/degemapt/backups/kreaproducts-4.24.15-20261215T142825Z`
- `/home/degemapt/backups/kreatools-1.10.2-20261215T142445Z`

Each directory retains original files, staged source, a before/after manifest,
an original-source archive, a verification receipt and guarded `rollback.py`.
Rollback is source-only and must preserve subsequent business activity. Restore
the 4.24.15 overlay before the 4.24.14 overlay when reverting both. Review the
cross-module cost-ownership dependency before restoring the old KreaTools job.
