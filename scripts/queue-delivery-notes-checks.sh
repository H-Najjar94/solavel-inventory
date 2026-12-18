#!/usr/bin/env bash
# Queue job for the SolaInv delivery-note work: relevant PHP tests, localization checks, JS tests, frontend build.
# Run from the SolaInv worktree. Every step goes through the heavy-work gate (Finance worktree). Usage:
#   GATE=/path/to/solavel-finance/scripts/heavy-work-gate.sh LANE_ENV=/path/to/env-stock.sh bash scripts/queue-delivery-notes-checks.sh
set -uo pipefail
cd "$(dirname "$0")/.."
GATE="${GATE:-../solavel-finance/scripts/heavy-work-gate.sh}"
[[ -f "$GATE" ]] || { echo "gate not found: $GATE" >&2; exit 2; }
[[ -z "${LANE_ENV:-}" ]] || { set +u; source "$LANE_ENV"; set -u; }
free_mb=$(awk '/MemAvailable/ {print int($1/1024)}' /proc/meminfo)
(( free_mb >= 2500 )) || { echo "MemAvailable ${free_mb} MB < 2500: not running" >&2; exit 3; }
rc=0
step() { local label="$1"; shift; echo "== $label"; bash "$GATE" check "$label" -- "$@" || { echo "FAILED: $label"; rc=1; }; }
export APP_ENV=testing
for f in tests/Feature/Sales/StandaloneDeliveryNoteTest.php tests/Feature/Sales/DeliveryNoteWorkspaceTest.php \
  tests/Feature/Sales/ShipmentHardeningTest.php tests/Feature/Sales/ShipmentConcurrencyTest.php \
  tests/Feature/Access/MoneyVisibilityTest.php tests/Feature/Api/RouteRegistrationTest.php \
  tests/Feature/Reports/ShipmentReturnReportingTest.php tests/Unit/Integration/DocumentHandoffOutcomeTest.php; do
  [[ -f "$f" ]] && step "inv-dn-$(basename "$f" .php)" vendor/bin/phpunit --no-coverage "$f"
done
step inv-dn-locales-php php scripts/check-backend-locales.php
step inv-dn-locales-js node scripts/check-i18n-dictionaries.mjs
step inv-dn-js-tests node --test tests/js/partialShipmentQuantity.test.mjs tests/js/uiAccess.test.mjs
step inv-dn-build npm run build
exit $rc
