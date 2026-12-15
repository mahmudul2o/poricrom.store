#!/usr/bin/env bash
# Phase 2 gate: sync + PHP/JS lint (via build) + money-flow integration tests.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
bash scripts/sync-sources.sh
for f in canonical/api/index.php poricroma-storefront/api/index.php poricroma-admin/api/index.php; do
  php -l "$f" >/dev/null
done
while IFS= read -r -d '' js; do node --check "$js" >/dev/null; done \
  < <(find canonical poricroma-storefront poricroma-admin -name '*.js' -print0)
echo "lint OK, running integration tests (legacy data layout)..."
python3 tests/run-tests.py
echo "lint OK, running integration tests (Phase 3 private-root layout)..."
python3 tests/run-tests.py --private
echo "lint OK, running integration tests (Phase 6 schema-v2 shadow layout)..."
python3 tests/run-tests.py --v2
echo "lint OK, running integration tests (Phase 7 cutover layout, mirrors suppressed)..."
python3 tests/run-tests.py --cutover
