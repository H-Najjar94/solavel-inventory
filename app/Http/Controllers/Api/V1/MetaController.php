<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Tenant\IntegrationSetting;
use App\Models\Tenant\InventorySetting;
use App\Models\Tenant\ItemBrand;
use App\Models\Tenant\ItemCategory;
use App\Models\Tenant\Unit;
use App\Services\Access\InventoryPermissionService;
use App\Services\Access\WarehouseAccessService;
use App\Tenancy\OrganizationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SPA bootstrap payload: the current user's inventory permissions, settings, and
 * lookup lists used to render permission-aware navigation and form selects.
 */
class MetaController extends ApiController
{
    public function index(Request $request, InventoryPermissionService $permissions): JsonResponse
    {
        $organizationId = app(OrganizationContext::class)->idOrFail();
        $connection = IntegrationSetting::query()->where('organization_id', $organizationId)->where('integration', 'solabooks')->first();
        $currency = (array) data_get($connection?->meta, 'finance_currency_contract', []);

        // The SPA bootstrap is the one request every admitted organization makes.
        // Repair organizations that were enabled before the first-warehouse
        // initializer existed so they are usable immediately. The service is
        // idempotent and preserves any warehouse (including an intentionally
        // disabled/deleted one), so this never recreates customer data.
        $warehouses = app(\App\Services\Warehouses\DefaultWarehouseService::class);
        $warehouses->ensure($organizationId);
        $default = $warehouses->authorizedId();
        $settings = InventorySetting::query()->first();
        $settings?->setAttribute('default_warehouse_id', $default);

        $uiAccess=app(\App\Services\Access\InventoryUiAccess::class)->describe($permissions->permissionsFor($request->user()));
        return $this->success([
            // Lets the SPA reject/cache-isolate metadata from an older org switch.
            'organization_id' => $organizationId,
            'default_warehouse_id' => $default,
            'permissions' => $uiAccess['permissions'],
            'ui_access' => ['routes'=>$uiAccess['routes']],
            // Display only: plan management remains authorized by Central.
            'plan' => [
                'tier' => app(\App\Services\Entitlements\InventoryCommercialEntitlementService::class)->checkFeature('stock.items')['tier'] ?? null,
                'manage_url' => \App\Services\Access\OtherAppsMenu::manageAppsUrl($organizationId),
            ],
            'warehouse_scope_empty' => app(WarehouseAccessService::class)->allowedIds() === [],
            'can_schedule_reports' => app(WarehouseAccessService::class)->allowedIds() === null && $permissions->can($request->user(), 'inventory.export_reports'),
            'tenant_mode' => $request->attributes->get('tenant_mode', 'live'), // live|demo
            'settings' => $settings,
            'partner_currencies' => app(\App\Services\Catalog\PartnerCurrencyOptions::class)->forOrganization($organizationId),
            'document_currency' => [
                'base' => $currency['base_currency_code'] ?? null,
                'enabled' => array_values(array_filter((array) ($currency['enabled_currency_codes'] ?? []), fn ($code) => is_string($code) && preg_match('/^[A-Z]{3}$/D', $code))),
            ],
            'lookups' => [
                'categories' => ItemCategory::query()->where('is_active', true)->get(['id', 'name', 'parent_id']),
                'brands' => ItemBrand::query()->where('is_active', true)->get(['id', 'name']),
                'units' => Unit::query()->where('is_active', true)->get(['id', 'code', 'name', 'symbol']),
            ],
            // Plan + opt-out availability for the Landed Costs menu and pages.
            'landed_costs' => $this->landedCosts($organizationId),
            'delivery_notes' => $this->deliveryNotes($request, $organizationId),
            'primary_color' => '#e09921',
        ]);
    }

    private function deliveryNotes(Request $request, int $organizationId): array
    {
        try {
            return \App\Services\Delivery\DeliveryNoteService::menu($organizationId, (int) ($request->user()?->id ?? 0));
        } catch (\Throwable $e) {
            report($e);

            return ['available' => false, 'url' => null]; // display only: the menu entry is left out
        }
    }

    private function landedCosts(int $organizationId): ?array
    {
        try {
            return app(\App\Services\Documents\LandedCostAvailability::class)->status($organizationId);
        } catch (\Throwable) {
            return null; // the bootstrap payload never fails on this; the API still gates every route
        }
    }
}
