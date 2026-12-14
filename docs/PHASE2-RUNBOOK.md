# Phase 2 runbook — server steps for the owner (one time, ~20 min)

Repo-side Phase 2 is done: automated tests (34 checks) + preflight/backup/
restore scripts, all verified locally. The remaining steps need production
server access (cPanel Terminal). **Nothing here changes production code or data.**

## 1. Upload the 3 scripts
File Manager → production storefront root (`public_html`) → Upload:
`scripts/preflight.php`, `scripts/backup-site.php`, `scripts/restore-check.php`
(from GitHub repo). You can delete them again after step 3.

## 2. Preflight (read-only report)
cPanel → Terminal:
```
cd ~/public_html
php preflight.php
```
Check: PDO sqlite = yes, sibling write = yes, symlink = yes/no (Phase 3 decision),
counts look sane. Send me the output if anything says NO.

## 3. Verified backup + off-server copy
```
php backup-site.php
php restore-check.php ~/poricroma-backups/<timestamp-from-output>
```
Expect `RESTORE CHECK: PASS`. Then File Manager → `~/poricroma-backups` →
Compress the timestamp folder → **Download zip to your computer** (this is the
off-server copy — keep it safe, it contains `.env`).

## 4. Restore drill (proof, on a copy — never on live data)
```
mkdir -p ~/restore-test
cp -a ~/poricroma-backups/<timestamp>/files/. ~/restore-test/
php restore-check.php ~/poricroma-backups/<timestamp> ~/restore-test
```
Expect PASS + orders count matches manifest. Delete `~/restore-test` after.

## 5. Staging
The real preview installs (`demo.poricroma.store` / `admindemo.poricroma.store`)
are the staging/UAT target once their GitHub deploy is fixed (see
`docs/PUBLISHING.md`). Use fresh empty preview data — never copy production
orders/customers/payments there.

## Tests (any dev machine with php+node+python3)
```
bash tests/run-tests.sh
```
Boots a throwaway copy of the API and drives 34 checks: login/forced change,
catalog, COD totals/coupon/free-shipping, idempotency, stock reserve/restore,
status transitions, tracking tokens, bKash draft→verify + duplicate TrxID,
sandbox/live webhooks (valid/duplicate/bad signature), manager RBAC, backup redaction.
