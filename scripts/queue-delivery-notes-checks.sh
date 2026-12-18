#!/usr/bin/env bash
# ONE gate job for the SolaInv delivery-note work: runs every step inside a single heavy-work-gate call and prints each exit code at the end.
#   GATE=/path/to/solavel-finance/scripts/heavy-work-gate.sh LANE_ENV=/path/to/env-stock.sh bash scripts/queue-delivery-notes-checks.sh
# Inner mode (called by the gate): scripts/queue-delivery-notes-checks.sh --inner
set -uo pipefail
cd "$(dirname "$0")/.."
SELF="$(pwd)/scripts/queue-delivery-notes-checks.sh"

if [[ "${1:-}" != --inner ]]; then
  GATE="${GATE:-../solavel-finance/scripts/heavy-work-gate.sh}"
  [[ -f "$GATE" ]] || { echo "gate not found: $GATE" >&2; exit 2; }
  exec bash "$GATE" check inv-delivery-notes -- bash "$SELF" --inner
fi

[[ -z "${LANE_ENV:-}" ]] || { set +u; source "$LANE_ENV"; set -u; }
free_mb=$(awk '/MemAvailable/ {print int($2/1024)}' /proc/meminfo)
(( free_mb >= 2500 )) || { echo "MemAvailable ${free_mb} MB < 2500: not running" >&2; exit 3; }
export APP_ENV=testing
declare -a names codes
run() { local name="$1"; shift; echo "== $name"; local code=0; "$@" || code=$?; names+=("$name"); codes+=("$code"); }
for f in tests/Feature/Sales/StandaloneDeliveryNoteTest.php tests/Feature/Sales/DeliveryNoteWorkspaceTest.php \
  tests/Feature/Sales/ShipmentHardeningTest.php tests/Feature/Sales/ShipmentConcurrencyTest.php \
  tests/Feature/Access/MoneyVisibilityTest.php tests/Feature/Api/RouteRegistrationTest.php \
  tests/Feature/Reports/ShipmentReturnReportingTest.php tests/Unit/Integration/DocumentHandoffOutcomeTest.php; do
  [[ -f "$f" ]] && run "$(basename "$f" .php)" vendor/bin/phpunit --no-coverage "$f"
done
run locales-php php scripts/check-backend-locales.php
run locales-js node scripts/check-i18n-dictionaries.mjs
run js-tests node --test tests/js/partialShipmentQuantity.test.mjs tests/js/uiAccess.test.mjs
run build npm run build
echo; echo "== exit codes"
rc=0
for i in "${!names[@]}"; do printf '%-45s %s\n' "${names[$i]}" "${codes[$i]}"; [[ "${codes[$i]}" == 0 ]] || rc=1; done
exit $rc
