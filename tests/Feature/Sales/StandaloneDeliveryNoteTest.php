<?php

namespace Tests\Feature\Sales;

use App\Models\Tenant\{DeliveryNote, IntegrationOrganizationMapping, Item, StockLedger};
use App\Models\User;
use App\Services\Access\InventoryPermissionService;
use App\Services\Delivery\DeliveryNoteService;
use App\Services\Documents\{OpeningStockService, SalesOrderService, ShipmentService};
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\StockTestFactory as F;
use Tests\Support\TenantTestManager;
use Tests\TestCase;
use Tests\Traits\TenantAware;

/** SolaInv-owned delivery note (scenario S14): own number, frozen price-free content, ownership, race safety. */
final class StandaloneDeliveryNoteTest extends TestCase
{
    use TenantAware;

    private $wh;
    private $item;

    private function boot(bool $allowed = true, bool $enabled = true): void
    {
        $this->useTenantA();
        config(['inventory.delivery_note_standalone' => $enabled, 'inventory.demo_tenant.enabled' => false]);
        $actor = new User;
        $actor->id = 77;
        Auth::setUser($actor);
        request()->setUserResolver(fn () => $actor);
        $this->mock(\App\Services\Access\CentralAppAccess::class)->shouldReceive('decision')->andReturn(['allowed' => true, 'owner' => true, 'roles' => []]);
        $this->mock(InventoryPermissionService::class)->shouldReceive('can')->andReturn($allowed);
        $this->wh = F::warehouse();
        $this->item = F::averageItem();
        $os = app(OpeningStockService::class);
        $os->post($os->createDraft(['warehouse_id' => $this->wh->id], [['item_id' => $this->item->id, 'quantity' => '20', 'unit_cost' => '3']]));
    }

    private function shipment(string $qty = '4')
    {
        $so = app(SalesOrderService::class);
        $order = $so->confirm($so->createDraft(['warehouse_id' => $this->wh->id], [['item_id' => $this->item->id, 'ordered_qty' => $qty, 'unit_price' => '7']]));
        $svc = app(ShipmentService::class);
        $draft = $svc->createDraft(['shipment_number' => 'DN-'.Str::uuid(), 'sales_order_id' => $order->id, 'warehouse_id' => $this->wh->id],
            [['sales_order_line_id' => $order->lines->first()->id, 'item_id' => $this->item->id, 'quantity' => $qty]]);

        return $svc->post($draft);
    }

    private function refused(callable $fn, int $status, string $code): void
    {
        try {
            $fn();
            $this->fail('Expected refusal '.$code);
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
            $this->assertSame($code, $e->getMessage());
        }
    }

    public function test_off_by_default_and_without_permission(): void
    {
        $this->boot(true, false);
        $s = $this->shipment();
        $this->refused(fn () => app(DeliveryNoteService::class)->issue($s->id), 404, 'delivery_note_unavailable');
        $this->assertNull(DeliveryNoteService::offer($s));
    }

    public function test_permission_is_required(): void
    {
        $this->boot(false);
        $s = $this->shipment();
        $this->refused(fn () => app(DeliveryNoteService::class)->issue($s->id), 403, 'delivery_note_permission_required');
    }

    public function test_issue_gives_own_number_frozen_price_free_content_and_one_note_per_shipment(): void
    {
        $this->boot();
        $s = $this->shipment();
        $svc = app(DeliveryNoteService::class);
        $a = $svc->issue($s->id);
        $this->assertFalse($a['replayed']);
        $this->assertSame('DLN-00001', $a['note']->number);
        $this->assertSame('solainv', $a['note']->owning_app);
        $this->assertEquals(4, $a['note']->content['lines'][0]['quantity']);

        $json = json_encode($svc->present($a['note']));
        foreach (['unit_price', 'unit_cost', 'total', 'tax', 'discount', 'price', 'cost'] as $needle) {
            $this->assertStringNotContainsString('"'.$needle, $json);
        }
        $this->assertStringNotContainsString('7.00', $json);

        $again = $svc->issue($s->id); // second request for the same shipment
        $this->assertTrue($again['replayed']);
        $this->assertSame($a['note']->id, $again['note']->id);
        $this->assertSame(1, DeliveryNote::query()->where('shipment_id', $s->id)->count());

        Item::query()->whereKey($this->item->id)->update(['name' => 'Renamed later']);
        $this->assertNotSame('Renamed later', DeliveryNote::query()->find($a['note']->id)->content['lines'][0]['name']);

        $b = $svc->issue($this->shipment('2')->id);
        $this->assertSame('DLN-00002', $b['note']->number);
    }

    public function test_unique_index_backstops_a_concurrent_second_note_for_one_shipment(): void
    {
        $this->boot();
        $s = $this->shipment();
        $n = app(DeliveryNoteService::class)->issue($s->id)['note'];
        $row = $n->getAttributes();
        unset($row['id']);
        $row['uuid'] = (string) Str::uuid();
        $row['number'] = 'DLN-99999';
        $row['content'] = json_encode($n->content);
        $this->expectException(QueryException::class);
        DB::connection('tenant')->table('stock_delivery_notes')->insert($row);
    }

    public function test_reposting_one_shipment_never_moves_stock_twice(): void
    {
        $this->boot();
        $s = $this->shipment();
        $before = StockLedger::query()->where('source_id', $s->id)->count();
        app(ShipmentService::class)->post($s->fresh());
        app(ShipmentService::class)->post($s->fresh());
        $this->assertSame($before, StockLedger::query()->where('source_id', $s->id)->count());
    }

    public function test_solacount_owns_the_document_when_connected(): void
    {
        $this->boot();
        $s = $this->shipment();
        IntegrationOrganizationMapping::create(['mapping_uuid' => (string) Str::uuid(), 'central_client_id' => 7, 'central_organization_id' => TenantTestManager::ORG_A,
            'tenant_database_identity' => DB::connection('tenant')->getDatabaseName(), 'finance_organization_id' => 14, 'solastock_organization_id' => TenantTestManager::ORG_A,
            'contract_version' => 'solastock-journal.v2', 'status' => 'verified', 'activation_state' => 'active', 'base_currency_code' => 'JOD', 'verified_at' => now()]);
        $this->refused(fn () => app(DeliveryNoteService::class)->issue($s->id), 409, 'delivery_note_owned_by_solacount');
        $this->assertNull(DeliveryNoteService::offer($s));
        $this->assertSame(0, DeliveryNote::query()->count());
    }

    public function test_another_organizations_solacount_connection_does_not_block_this_one(): void
    {
        $this->boot();
        $s = $this->shipment();
        IntegrationOrganizationMapping::create(['mapping_uuid' => (string) Str::uuid(), 'central_client_id' => 7, 'central_organization_id' => TenantTestManager::ORG_B,
            'tenant_database_identity' => DB::connection('tenant')->getDatabaseName(), 'finance_organization_id' => 15, 'solastock_organization_id' => TenantTestManager::ORG_B,
            'contract_version' => 'solastock-journal.v2', 'status' => 'verified', 'activation_state' => 'active', 'base_currency_code' => 'JOD', 'verified_at' => now()]);
        $this->assertTrue(DeliveryNoteService::offer($s)['can_issue']);
        $this->assertSame('DLN-00001', app(DeliveryNoteService::class)->issue($s->id)['note']->number);
    }

    public function test_receipt_cancel_rules(): void
    {
        $this->boot();
        $svc = app(DeliveryNoteService::class);
        $n = $svc->issue($this->shipment()->id)['note'];
        $r = $svc->receipt($n->id, ['receiver_name' => 'Sami', 'receiver_mobile' => '0790000000', 'received_at' => '2026-12-18', 'exceptions' => '1 box damaged']);
        $this->assertSame('Sami', $r->receiver_name);
        $this->refused(fn () => $svc->cancel($n->id, 'by mistake'), 409, 'delivery_note_already_received');

        $m = $svc->issue($this->shipment('1')->id)['note'];
        $c = $svc->cancel($m->id, 'wrong customer');
        $this->assertSame('cancelled', $c->status);
        $this->assertSame('wrong customer', $c->cancel_reason);
        $this->refused(fn () => $svc->receipt($m->id, ['receiver_name' => 'X', 'received_at' => '2026-12-18']), 409, 'delivery_note_cancelled');
        $this->refused(fn () => $svc->cancel($m->id, 'again'), 409, 'delivery_note_cancelled');
    }

    public function test_cancelled_note_keeps_number_and_the_shipment_gets_a_new_active_note(): void
    {
        $this->boot();
        $svc = app(DeliveryNoteService::class);
        $s = $this->shipment();
        $old = $svc->issue($s->id)['note'];
        $svc->cancel($old->id, 'wrong address');
        $this->assertTrue(DeliveryNoteService::offer($s->fresh())['can_issue']);
        $new = $svc->issue($s->id);
        $this->assertFalse($new['replayed']);
        $this->assertSame('DLN-00002', $new['note']->number);
        $old = $old->fresh();
        $this->assertSame('DLN-00001', $old->number);
        $this->assertSame('cancelled', $old->status);
        $this->assertSame($new['note']->id, $old->replaced_by_id);
        $this->assertSame('DLN-00002', $svc->present($old)['replaced_by_number']);
        $this->assertSame(2, DeliveryNote::query()->where('shipment_id', $s->id)->count());
        $this->assertTrue($svc->issue($s->id)['replayed']); // still only one active note
        $this->assertSame(2, DeliveryNote::query()->where('shipment_id', $s->id)->count());
    }

    public function test_print_page_renders_declaration_and_blank_signature_space_without_money(): void
    {
        $this->boot();
        $n = app(DeliveryNoteService::class)->issue($this->shipment()->id)['note'];
        foreach (['en', 'ar'] as $loc) {
            app()->setLocale($loc);
            $html = view('delivery-note-print', ['note' => $n, 'dir' => $loc === 'ar' ? 'rtl' : 'ltr', 'locale' => $loc])->render();
            $this->assertStringContainsString($n->number, $html);
            $this->assertStringContainsString(__('delivery_note.acknowledgement'), $html);
            $this->assertStringContainsString($loc === 'ar' ? 'dir="rtl"' : 'dir="ltr"', $html);
            $this->assertDoesNotMatchRegularExpression('/price|cost|\b7\.00\b/i', $html);
        }
    }

    public function test_the_list_holds_solainv_notes_without_money_and_follows_the_warehouses_of_the_member(): void
    {
        $this->boot();
        $svc = app(DeliveryNoteService::class);
        $note = $svc->issue($this->shipment()->id)['note'];
        $row = $svc->list(25)->items()[0];
        $this->assertSame([$note->id, 'DLN-00001', 'issued'], [$row['id'], $row['number'], $row['status']]);
        $this->assertSame(['id', 'number', 'note_date', 'shipment_id', 'shipment_number', 'customer', 'status'], array_keys($row));
        $svc->receipt($note->id, ['receiver_name' => 'Receiver', 'received_at' => now()->toDateString()]);
        $this->assertSame('received', $svc->list(25)->items()[0]['status']);

        $scope = \Mockery::mock(\App\Services\Access\WarehouseAccessService::class)->makePartial();
        $scope->shouldReceive('allowedIds')->andReturn([$this->wh->id + 1000]);
        $this->app->instance(\App\Services\Access\WarehouseAccessService::class, $scope);
        $this->assertCount(0, $svc->list(25)->items());
    }

    public function test_the_menu_leads_to_the_owner_of_the_notes(): void
    {
        $this->boot();
        config(['sso.central_app_url' => 'https://central.invalid']);
        $org = app(\App\Tenancy\OrganizationContext::class)->idOrFail();
        $this->assertSame(['available' => true, 'url' => null], DeliveryNoteService::menu($org, 77));
        config(['inventory.delivery_note_standalone' => false]);
        $this->assertFalse(DeliveryNoteService::menu($org, 77)['available']);
        config(['inventory.delivery_note_standalone' => true]);

        IntegrationOrganizationMapping::create(['mapping_uuid' => (string) Str::uuid(), 'central_client_id' => 7, 'central_organization_id' => $org,
            'tenant_database_identity' => DB::connection('tenant')->getDatabaseName(), 'finance_organization_id' => 14, 'solastock_organization_id' => $org,
            'contract_version' => 'solastock-journal.v2', 'status' => 'verified', 'activation_state' => 'active', 'base_currency_code' => 'JOD', 'verified_at' => now()]);
        $menu = DeliveryNoteService::menu($org, 77);
        $this->assertTrue($menu['available']);
        $this->assertSame('https://central.invalid/sso/finance/redirect?organization_id='.$org.'&intended_url='.rawurlencode('/ar/delivery-notes?nav=inventory'), $menu['url']);
        $this->refused(fn () => app(DeliveryNoteService::class)->list(25), 409, 'delivery_note_owned_by_solacount');

        \Illuminate\Support\Facades\Cache::flush();
        $this->mock(\App\Services\Access\CentralAppAccess::class)->shouldReceive('decision')->andReturn(['allowed' => false, 'reason' => 'no_access']);
        $this->assertSame(['available' => false, 'url' => null], DeliveryNoteService::menu($org, 77));
    }
}
