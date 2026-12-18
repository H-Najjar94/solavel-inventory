<?php

use Illuminate\Support\Facades\Route;

if (app()->environment('staging')) {
    $assertPhase6aStaging = static function (): void {
        $tenant = (string) config('database.connections.tenant.database');
        $central = (string) config('database.connections.mysql.database');
        $port = (int) \Illuminate\Support\Facades\DB::connection('tenant')->selectOne('SELECT @@port AS port')->port;
        abort_unless(
            preg_match('/^phase6a_uat_[a-z0-9_]+$/D', $tenant) === 1
                && $central === 'phase6a_staging_stock_registry'
                && $port === 0,
            404,
        );
    };
    Route::get('/__phase6a/login', function () use ($assertPhase6aStaging) {
        $assertPhase6aStaging();
        return view('phase6a-staging-login');
    });
    Route::post('/__phase6a/login', function (\Illuminate\Http\Request $request) use ($assertPhase6aStaging) {
        $assertPhase6aStaging();
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        if (! \Illuminate\Support\Facades\Auth::attempt($credentials)) {
            return back()->withErrors(['email' => 'Invalid isolated-staging credentials.']);
        }
        $request->session()->regenerate();
        $user = $request->user();
        $request->session()->put('selected_client_id', (int) $user->client_id);
        $request->session()->put('selected_central_org_id', (int) $user->organization_id);
        return redirect('/dashboard');
    });
}

// Routes are written prefix-less. Apache aliases /inventory/* to this app's
// public/, stripping the /inventory prefix, so Laravel sees /dashboard etc.
// The live URLs are https://solavel.com/inventory/<path>.

// Account menu sign-out (CSRF-protected POST): ends this app's session, then
// Central's single sign-out. Outside inv.access so it always works.
Route::post('/logout', \App\Http\Controllers\LogoutController::class)->name('inventory.logout');

// Theme toggle → the signed-in user's Solavel account default (best effort, CSRF-protected).
Route::post('/preferences/theme', [\App\Http\Controllers\DisplayPreferenceController::class, 'theme'])->name('inventory.preferences.theme');
// Open pages poll this to follow account language/theme changes made in other apps.
Route::get('/preferences/sync', [\App\Http\Controllers\DisplayPreferenceController::class, 'sync'])->name('inventory.preferences.sync');

// Root → dashboard (mirrors solavel-projects: redirect '/' to the dashboard).
Route::get('/', fn () => redirect()->route('inventory.dashboard'));

// Main app page: https://solavel.com/inventory/dashboard
// The Vite React SPA. Catch-all sub-paths so React Router handles client routes
// (dashboard, items, warehouses, …) on deep links / refresh.
Route::middleware('inv.access')->group(function () {
Route::get('/solabot/identity', \App\Http\Controllers\SolaBotIdentityController::class)
    ->middleware('throttle:30,1,solabot-identity')->name('solabot.identity');
Route::view('/dashboard', 'solastock-app')->name('inventory.dashboard');
Route::view('/dashboard/{any}', 'solastock-app')->where('any', '.*');
Route::view('/items/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/warehouses/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/suppliers/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/balances', 'solastock-app');
Route::view('/plan-access', 'solastock-app');
Route::view('/opening-stock/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/adjustments/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/transfers/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/counts/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/scanner/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/purchase-orders/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/receiving-requests/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/goods-receipts/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/sales-orders/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/cash-fulfillment-requests/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/fulfillment-requests/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/customers/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/pick-lists/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/packs/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/shipments/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/sales-returns/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/traceability/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/recalls/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/landed-costs/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/internal-consumptions/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/reports', 'solastock-app');
Route::get('/member-management/{centralOrg}/{centralMember}', \App\Http\Controllers\MemberManagementController::class)
    ->middleware('inv.tenant')->whereNumber('centralOrg')->whereNumber('centralMember');
// Team access (warehouse scope + custom role per member). The Central deep
// link lands here with ?central_org=&central_member= and is authorized first.
Route::get('/team-access', [\App\Http\Controllers\MemberManagementController::class, 'settings'])
    ->middleware('inv.tenant')->name('inventory.team-access');
Route::get('/settings/{any?}', [\App\Http\Controllers\MemberManagementController::class, 'settings'])
    ->middleware('inv.tenant')->where('any', '.*')->name('inventory.settings');
Route::view('/integrations/{any?}', 'solastock-app')->where('any', '.*');
Route::view('/ledger', 'solastock-app');
Route::get('/delivery-notes/{note}/print', \App\Http\Controllers\DeliveryNotePrintController::class)->middleware('inv.tenant')->whereNumber('note')->name('inventory.delivery-notes.print');

// NOTE: Onboarding/activation is owned entirely by the CENTRAL app
// (https://solavel.com/inventory/onboarding — a full multi-step wizard that
// mirrors SolaProj). Apache's `AliasMatch ^/inventory/onboarding` sends
// that path to central before the `/inventory/` alias reaches this app, so we
// deliberately do NOT define an /onboarding route here — it would only ever be
// a never-reached duplicate. The "Set up SolaInv" hero links straight to the
// central wizard.

// Back-compat: the original CDN/Babel demo (untouched) stays available.
Route::view('/solastock', 'solastock')->name('solastock.demo');

});
