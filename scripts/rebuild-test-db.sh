#!/usr/bin/env bash
# Recreate SolaInv's disposable MySQL test schemas on an explicitly isolated
# server. Never source the application .env and never use a production-capable
# listener.
set -euo pipefail
cd "$(dirname "$0")/.."

TENANT_A="solastock_test_a"
TENANT_B="solastock_test_b"
CENTRAL="solastock_test_central"

case "${1:-rebuild}" in
  rebuild|cleanup) ;;
  *) echo "Usage: $0 [rebuild|cleanup]" >&2; exit 2 ;;
esac

[[ "${TEST_DATABASE_ENVIRONMENT:-}" == "isolated_staging" ]] || {
  echo "REFUSING: SolaInv rebuild requires TEST_DATABASE_ENVIRONMENT=isolated_staging." >&2
  exit 2
}
TEST_SOCKET="${TEST_DB_SOCKET:-}"
TEST_USER="${TEST_SCHEMA_DB_USER:-}"
TEST_PASS="${TEST_SCHEMA_DB_PASSWORD:-}"
[[ -S "$TEST_SOCKET" && -n "$TEST_USER" ]] || {
  echo "REFUSING: isolated socket and scoped schema user are required." >&2
  exit 2
}
MYSQL_CNF="$(mktemp)"
chmod 600 "$MYSQL_CNF"
trap 'shred -u "$MYSQL_CNF" 2>/dev/null || true' EXIT
printf '[client]\nsocket=%s\nuser=%s\npassword=%s\n' "$TEST_SOCKET" "$TEST_USER" "$TEST_PASS" > "$MYSQL_CNF"
MYSQL=(mysql --defaults-extra-file="$MYSQL_CNF" --protocol=socket)
[[ "$("${MYSQL[@]}" -N -e 'SELECT @@port')" == "0" ]] || {
  echo "REFUSING: disposable database server is network reachable." >&2
  exit 2
}

export APP_CONFIG_CACHE="${STOCK_PRIVATE_REBUILD_CONFIG_CACHE:-/tmp/phase6a-stock-rebuild-config.php}"
export APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
export TENANT_DERIVE_SECRET=phase6a-test-only-tenant-derivation-secret-000000000000000000000000
export DB_HOST=localhost DB_PORT=0 DB_SOCKET="$TEST_SOCKET"
export DB_USERNAME="$TEST_USER" DB_PASSWORD="$TEST_PASS"
export TENANT_DB_ADMIN_USER="$TEST_USER" TENANT_DB_ADMIN_PASS="$TEST_PASS"
export INVENTORY_USE_DERIVED_TENANT_DB_USER=false

manage_databases() {
  local mode="$1"
  local db
  for db in "$TENANT_A" "$TENANT_B" "$CENTRAL"; do
    [[ "$db" =~ ^solastock_test_[a-z]+$ ]] || { echo "REFUSING: unsafe database identity." >&2; exit 2; }
    "${MYSQL[@]}" \
      -e "DROP DATABASE IF EXISTS \`${db}\`;"
    if [[ "$mode" == rebuild ]]; then
      "${MYSQL[@]}" \
        -e "CREATE DATABASE \`${db}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    fi
  done
}

if [ "${1:-rebuild}" = "cleanup" ]; then
  manage_databases cleanup
  echo "SolaInv disposable test schemas removed."
  exit 0
fi

manage_databases rebuild

APP_ENV=testing DB_DATABASE="$CENTRAL" php artisan migrate:fresh \
  --database=mysql --path=database/migrations/landlord --force --no-interaction >/dev/null

# The real User model is pinned to Central. SolaInv owns no Central users
# migration, so the disposable harness supplies only the columns its auth tests
# consume; production Central remains the source of truth.
APP_ENV=testing DB_DATABASE="$CENTRAL" php artisan tinker --execute="
  if (!Schema::connection('mysql')->hasTable('users')) {
      Schema::connection('mysql')->create('users', function (\$table) {
          \$table->id();
          \$table->unsignedBigInteger('client_id')->nullable();
          \$table->string('name');
          \$table->string('email')->unique();
          \$table->string('phone')->nullable();
          \$table->string('identification_number')->nullable();
          \$table->text('address')->nullable();
          \$table->string('password');
          \$table->string('status')->nullable();
          \$table->rememberToken();
          \$table->timestamps();
      });
  }
  if (!Schema::connection('mysql')->hasTable('entitlement_state_snapshots')) {
      Schema::connection('mysql')->create('entitlement_state_snapshots', function (\$table) {
          \$table->id();
          \$table->unsignedBigInteger('organization_id')->unique();
          \$table->unsignedBigInteger('subscription_id')->nullable();
          \$table->string('underlying_subscription_state');
          \$table->string('effective_access_state');
          \$table->string('plan_code')->nullable();
          \$table->char('state_hash', 64);
          \$table->json('state_payload');
          \$table->timestamp('evaluated_at')->nullable();
          \$table->timestamp('last_changed_at')->nullable();
          \$table->timestamps();
      });
  }
" >/dev/null

for db in "$TENANT_A" "$TENANT_B"; do
  APP_ENV=testing TENANT_DB_DATABASE="$db" INVENTORY_USE_DERIVED_TENANT_DB_USER=false \
    php artisan migrate:fresh --database=tenant --path=database/migrations/tenant \
      --force --no-interaction >/dev/null

  # The connection wizard compares authoritative SolaInv records with a
  # read-only Finance projection. Production receives these tables from the
  # paired application schema; the isolated Stock suite supplies their minimal
  # shape explicitly so no test reaches a Finance or production database.
  "${MYSQL[@]}" "$db" <<'SQL'
CREATE TABLE IF NOT EXISTS organizations (
  id BIGINT UNSIGNED PRIMARY KEY,
  central_org_id BIGINT UNSIGNED NOT NULL,
  base_currency_id BIGINT UNSIGNED NULL,
  name VARCHAR(191) NULL,
  setup_status VARCHAR(32) NULL
);
ALTER TABLE organizations ADD COLUMN IF NOT EXISTS name VARCHAR(191) NULL;
ALTER TABLE organizations ADD COLUMN IF NOT EXISTS setup_status VARCHAR(32) NULL;
ALTER TABLE organizations ADD COLUMN IF NOT EXISTS finance_setup_completed_at TIMESTAMP NULL;
ALTER TABLE organizations ADD COLUMN IF NOT EXISTS lock_date DATE NULL;
CREATE TABLE IF NOT EXISTS accounting_periods (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, organization_id BIGINT UNSIGNED, fiscal_year_id BIGINT UNSIGNED NULL, name VARCHAR(50), period_no TINYINT, start_date DATE, end_date DATE, status VARCHAR(10));
CREATE TABLE IF NOT EXISTS fiscal_years (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, org_id BIGINT UNSIGNED, status VARCHAR(10));
CREATE TABLE IF NOT EXISTS invoices (id BIGINT UNSIGNED PRIMARY KEY, organization_id BIGINT UNSIGNED NULL);
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS organization_id BIGINT UNSIGNED NULL;
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS status VARCHAR(32) NULL;
ALTER TABLE invoices ADD COLUMN IF NOT EXISTS customer_id BIGINT UNSIGNED NULL;
ALTER TABLE organizations ADD COLUMN IF NOT EXISTS finance_setup_step VARCHAR(32) NULL;
CREATE TABLE IF NOT EXISTS accounts (
  id BIGINT UNSIGNED PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  code VARCHAR(32) NULL,
  name VARCHAR(191) NULL,
  type VARCHAR(32) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_postable TINYINT(1) NOT NULL DEFAULT 1
);
ALTER TABLE accounts ADD COLUMN IF NOT EXISTS system_key VARCHAR(100) NULL;
ALTER TABLE accounts ADD COLUMN IF NOT EXISTS account_role VARCHAR(100) NULL;
CREATE TABLE IF NOT EXISTS currencies (
  id BIGINT UNSIGNED PRIMARY KEY,
  code VARCHAR(3) NOT NULL,
  name VARCHAR(191) NULL,
  is_active TINYINT NOT NULL DEFAULT 1
);
ALTER TABLE currencies ADD COLUMN IF NOT EXISTS symbol VARCHAR(255) NULL;
-- Finance's per-organization currency enablement; ConnectionWizardService selects default_exchange_rate whenever the table exists,
-- so a weaker table created ad hoc by another test must never be the one that is present.
CREATE TABLE IF NOT EXISTS organization_currencies (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  currency_id BIGINT UNSIGNED NOT NULL,
  is_enabled TINYINT(1) NOT NULL DEFAULT 0,
  default_exchange_rate DECIMAL(24,8) NOT NULL DEFAULT 1
);
CREATE TABLE IF NOT EXISTS org_account_defaults (
  organization_id BIGINT UNSIGNED PRIMARY KEY,
  inventory_asset_account_id BIGINT UNSIGNED NULL,
  purchases_account_id BIGINT UNSIGNED NULL
);
CREATE TABLE IF NOT EXISTS inventory_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  sku VARCHAR(191) NULL,
  barcode VARCHAR(191) NULL,
  name VARCHAR(191) NULL,
  category_id BIGINT UNSIGNED NULL,
  unit_id BIGINT UNSIGNED NULL,
  qty_on_hand DECIMAL(18,4) NOT NULL DEFAULT 0,
  average_cost DECIMAL(18,6) NOT NULL DEFAULT 0,
  valuation_method VARCHAR(30) NULL,
  tracking_type VARCHAR(30) NULL,
  inventory_asset_account_id BIGINT UNSIGNED NULL,
  cogs_account_id BIGINT UNSIGNED NULL,
  income_account_id BIGINT UNSIGNED NULL,
  deleted_at TIMESTAMP NULL,
  KEY inventory_items_org_sku_idx (organization_id, sku)
);
ALTER TABLE inventory_items ADD COLUMN IF NOT EXISTS type VARCHAR(30) NOT NULL DEFAULT 'inventory';
ALTER TABLE inventory_items ADD COLUMN IF NOT EXISTS item_type VARCHAR(30) NOT NULL DEFAULT 'inventory';
ALTER TABLE inventory_items ADD COLUMN IF NOT EXISTS purchase_account_id BIGINT UNSIGNED NULL;
ALTER TABLE inventory_items ADD COLUMN IF NOT EXISTS is_active TINYINT(1) NOT NULL DEFAULT 1;
CREATE TABLE IF NOT EXISTS inventory_movements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  inventory_item_id BIGINT UNSIGNED NOT NULL,
  movement_type VARCHAR(16) NOT NULL,
  quantity DECIMAL(18,4) NOT NULL DEFAULT 0,
  total_cost DECIMAL(18,4) NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS exchange_rates (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  base_currency_code VARCHAR(3) NOT NULL,
  quote_currency_code VARCHAR(3) NOT NULL,
  rate DECIMAL(24,8) NOT NULL,
  rate_date DATE NOT NULL,
  source VARCHAR(30) NOT NULL
);
CREATE TABLE IF NOT EXISTS inventory_units (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NULL,
  name VARCHAR(191) NOT NULL,
  symbol VARCHAR(32) NULL,
  deleted_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
);
CREATE TABLE IF NOT EXISTS inventory_categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NULL,
  name VARCHAR(191) NOT NULL,
  parent_id BIGINT UNSIGNED NULL,
  description TEXT NULL,
  level INT NOT NULL DEFAULT 0,
  deleted_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
);
CREATE TABLE IF NOT EXISTS customers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(191) NOT NULL,
  customer_number VARCHAR(64) NULL,
  code VARCHAR(64) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  deleted_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
);
CREATE TABLE IF NOT EXISTS bills (
  id BIGINT UNSIGNED PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  supplier_id BIGINT UNSIGNED NOT NULL,
  status VARCHAR(30) NOT NULL,
  journal_entry_id BIGINT UNSIGNED NULL
);
CREATE TABLE IF NOT EXISTS journal_entries (
  id BIGINT UNSIGNED PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  number VARCHAR(100) NULL,
  entry_date DATE NULL,
  status VARCHAR(30) NOT NULL,
  posted_at TIMESTAMP NULL,
  voided_at TIMESTAMP NULL,
  deleted_at TIMESTAMP NULL
);
ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS source VARCHAR(20) NULL;
ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS source_type VARCHAR(255) NULL;
ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS source_id BIGINT UNSIGNED NULL;
-- Finance projection columns that the native-Finance test fixtures and IntegrationReconciliationService read.
-- Declared here so no test depends on which fixture happened to run (and DDL-commit) first.
ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS source_key VARCHAR(255) NULL;
ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS voided_by BIGINT UNSIGNED NULL;
ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS reverses_entry_id BIGINT UNSIGNED NULL;
ALTER TABLE journal_entries ADD COLUMN IF NOT EXISTS metadata LONGTEXT NULL;
CREATE TABLE IF NOT EXISTS finance_purchase_receipts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  organization_mapping_uuid CHAR(36) NOT NULL,
  bill_id BIGINT UNSIGNED NULL
);
CREATE TABLE IF NOT EXISTS suppliers (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  organization_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(191) NOT NULL,
  supplier_number VARCHAR(64) NULL,
  code VARCHAR(64) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  deleted_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL
);
SQL
done

echo "SolaInv disposable test schemas rebuilt: ${TENANT_A}, ${TENANT_B}, ${CENTRAL}."
