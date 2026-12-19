<?php

namespace Tests\Feature\Sales;

use App\Models\Tenant\{DeliveryDispatchOperation, IntegrationSetting, SalesDocumentOutbox, SalesOrder, Shipment, StockBalance, StockLedger};
use App\Models\User;
use App\Services\Access\{CentralAppAccess, InventoryPermissionService};
use App\Services\Delivery\{DeliveryDispatchService, DeliveryShipmentReader, DeliveryWorkspace};
use App\Services\Entitlements\InventoryCommercialEntitlementService;
use App\Services\Integration\DocumentHandoffOutcome;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\SalesHandoffFixture;
use Tests\TestCase;
use Tests\Traits\TenantAware;

final class DeliveryNoteWorkspaceTest extends TestCase
{
    use SalesHandoffFixture, TenantAware;

    private const SUPPORT = ['contract' => 'delivery.v1', 'features' => ['no_auto_draft', 'delivery_ack', 'shipment_reversal']];

    private function boot(string $tracking = 'none'): void
    {
        $this->initializeSalesFixture(true, $tracking);
        config(['inventory.demo_tenant.enabled' => false]);
        $actor = new User;
        $actor->id = 323;
        Auth::setUser($actor);
        request()->setUserResolver(fn () => $actor);
        $this->mock(CentralAppAccess::class)->shouldReceive('decision')->andReturn(['allowed' => true, 'owner' => true, 'roles' => []]);
        $this->mock(InventoryCommercialEntitlementService::class)->shouldReceive('checkPermission')->andReturn(['allowed' => true]);
        $this->app->forgetInstance(InventoryPermissionService::class);
    }

    private function command(string $qty = '3'): array
    {
        return ['operation_uuid' => (string) Str::uuid(), 'delivery_note_uuid' => (string) Str::uuid(), 'delivery_note_number' => 'DLN-000001', 'note_revision' => 1,
            'finance_capabilities' => self::SUPPORT, 'warehouse_id' => $this->warehouse->id, 'effective_date' => '2026-12-01', 'customer_id' => $this->customer->id,
            'ship_to' => ['name' => 'Site A', 'address' => 'Amman'], 'carrier' => ['carrier' => 'Own fleet', 'tracking_number' => null],
            'lines' => [['delivery_note_line_uuid' => (string) Str::uuid(), 'item_id' => $this->item->id, 'entered_quantity' => $qty, 'entered_unit_id' => $this->unit->id, 'base_quantity' => $qty]]];
    }

    /** The original shipment journal is delivered and posted in Finance, as a real reversal requires. */
    private function journalPosted(int $shipmentId): void
    {
        $event = \App\Models\Tenant\IntegrationOutboxEvent::query()->where('event_type', 'shipment.posted')->where('aggregate_id', $shipmentId)->sole();
        $event->forceFill(['status' => 'sent', 'sent_at' => now()])->save();
        \Illuminate\Support\Facades\DB::connection('tenant')->table('journal_entries')->insert([
            'id' => 1000000 + $event->id, 'organization_id' => 14, 'source' => 'SOLASTOCK', 'source_type' => 'shipment', 'source_id' => $shipmentId,
            'source_key' => 'external-api:'.hash('sha256', $event->idempotency_key), 'status' => 'posted', 'posted_at' => now(),
            'metadata' => json_encode(['contract' => ['version' => \App\Services\Integration\SolaInvJournalContract::VERSION,
                'currency' => ['money_scale' => 2, 'rate_scale' => 8, 'rounding_mode' => 'HALF_UP', 'base_code' => 'JOD']]], JSON_THROW_ON_ERROR),
        ]);
    }

    private function act(string $action, array $data)
    {
        return app(DeliveryWorkspace::class)->dispatch($action, $data, IntegrationSetting::query()->first());
    }

    public function test_dispatch_refused_until_solacount_advertises_support_and_nothing_moves(): void
    {
        $this->boot();
        $cmd = $this->command();
        unset($cmd['finance_capabilities']);
        $before = StockLedger::count();
        try {
            $this->act('delivery.dispatch', $cmd);
            $this->fail('Dispatched without finance support');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('delivery_finance_support_missing', $e->getMessage());
        }
        $cmd['finance_capabilities'] = ['contract' => 'delivery.v1', 'features' => ['no_auto_draft']];
        try {
            $this->act('delivery.dispatch', $cmd);
            $this->fail('Dispatched with partial support');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame($before, StockLedger::count());
        $this->assertSame(0, Shipment::count());
    }

    public function test_dispatch_posts_one_shipment_idempotently_with_delivery_block_and_no_auto_invoice(): void
    {
        $this->boot();
        $cmd = $this->command('3');
        $one = $this->act('delivery.dispatch', $cmd);
        $again = $this->act('delivery.dispatch', $cmd);
        $this->assertSame('posted', $one['status']);
        $this->assertTrue($again['replayed']);
        $this->assertSame($one['shipment_id'], $again['shipment_id']);
        $this->assertSame(1, Shipment::count());
        $this->assertSame(1, SalesDocumentOutbox::count());
        $this->assertSame('17.000000', (string) StockBalance::where('item_id', $this->item->id)->sole()->on_hand_qty);
        $this->assertSame('DLN-000001', Shipment::sole()->shipment_number);
        $this->assertSame($cmd['delivery_note_uuid'], Shipment::sole()->delivery_note_uuid);

        $event = SalesDocumentOutbox::sole()->payload;
        $this->assertSame('sales.shipment.confirmed', $event['event_type']);
        $d = $event['shipment']['delivery'];
        $this->assertSame($cmd['delivery_note_uuid'], $d['delivery_note_uuid']);
        $this->assertFalse($d['auto_invoice']);
        $this->assertSame('no_auto_draft', $d['invoice_policy']);
        $this->assertSame($cmd['lines'][0]['delivery_note_line_uuid'], $d['line_map'][0]['delivery_note_line_uuid']);
        $this->assertNotContains('selling_price:'.Shipment::sole()->lines->first()->id, $event['shipment']['missing_information'], 'a missing price must not block a delivery link');
        $this->assertSame($one['line_map'][0]['shipment_line_id'], Shipment::sole()->lines->first()->id);
        $this->assertSame($one['shipment_id'], $this->act('delivery.status', ['operation_uuid' => $cmd['operation_uuid']])['shipment_id']);
    }

    public function test_same_operation_with_other_body_conflicts_and_same_note_cannot_dispatch_twice(): void
    {
        $this->boot();
        $cmd = $this->command('3');
        $this->act('delivery.dispatch', $cmd);
        $changed = $cmd;
        $changed['lines'][0]['entered_quantity'] = '2';
        $changed['lines'][0]['base_quantity'] = '2';
        try {
            $this->act('delivery.dispatch', $changed);
            $this->fail('Changed body accepted under the same operation');
        } catch (HttpException $e) {
            $this->assertSame('delivery_idempotency_conflict', $e->getMessage());
        }
        $second = $cmd;
        $second['operation_uuid'] = (string) Str::uuid();
        try {
            $this->act('delivery.dispatch', $second);
            $this->fail('A second dispatch of the same note was posted');
        } catch (HttpException $e) {
            $this->assertSame('delivery_already_dispatched', $e->getMessage());
        }
        $this->assertSame(1, Shipment::count());
        $this->assertSame('17.000000', (string) StockBalance::where('item_id', $this->item->id)->sole()->on_hand_qty);
    }

    public function test_money_in_the_request_is_refused(): void
    {
        $this->boot();
        $cmd = $this->command();
        $cmd['lines'][0]['unit_price'] = '5';
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->act('delivery.dispatch', $cmd);
    }

    public function test_full_reversal_sends_one_shipment_reversed_event_and_never_a_return_event(): void
    {
        $this->boot();
        $cmd = $this->command('3');
        $first = $this->act('delivery.dispatch', $cmd);
        $this->journalPosted($first['shipment_id']);
        $rev = ['operation_uuid' => (string) Str::uuid(), 'delivery_note_uuid' => $cmd['delivery_note_uuid'], 'reason' => 'Dispatched by mistake', 'finance_capabilities' => self::SUPPORT];
        $out = $this->act('delivery.reverse', $rev);
        $this->assertSame('reversed', $out['status']);
        $this->assertSame('20.000000', (string) StockBalance::where('item_id', $this->item->id)->sole()->on_hand_qty);
        $types = SalesDocumentOutbox::query()->orderBy('id')->pluck('event_type')->all();
        $this->assertSame(['sales.shipment.confirmed', 'sales.shipment.reversed'], $types);
        $this->assertNotContains('sales.return.confirmed', $types);
        $this->assertSame($out['reversal_uuid'], SalesDocumentOutbox::query()->where('event_type', 'sales.shipment.reversed')->first()->payload['shipment']['delivery']['reversal_uuid']);
        // replay is a no-op, a second reversal under a new operation is refused
        $this->assertTrue($this->act('delivery.reverse', $rev)['replayed']);
        try {
            $this->act('delivery.reverse', ['operation_uuid' => (string) Str::uuid()] + $rev);
            $this->fail('Second reversal accepted');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame(2, SalesDocumentOutbox::count());
        // the note can be dispatched again after a reversal (new operation, same note)
        $this->assertSame('posted', $this->act('delivery.dispatch', ['operation_uuid' => (string) Str::uuid()] + $cmd)['status']);
    }

    /** @return array{0:int,1:array} status and body of a refusal SolaCount can decide on */
    private function refusal(callable $work): array
    {
        try {
            $work();
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            return [$e->getResponse()->getStatusCode(), $e->getResponse()->getData(true)];
        }
        $this->fail('Not refused');
    }

    public function test_more_than_in_stock_is_a_clear_refusal_and_posts_nothing(): void
    {
        $this->boot();
        $before = [StockLedger::count(), \App\Models\Tenant\IntegrationOutboxEvent::count()];
        $cmd = $this->command('9999');
        [$status, $body] = $this->refusal(fn () => $this->act('delivery.dispatch', $cmd));
        $this->assertSame(409, $status);
        $this->assertSame('delivery_insufficient_stock', $body['code']);
        $this->assertSame(1, $body['line']);
        $this->assertSame([0, 0, 0, 0], [Shipment::count(), SalesOrder::count(), DeliveryDispatchOperation::count(), SalesDocumentOutbox::count()]);
        $this->assertSame($before, [StockLedger::count(), \App\Models\Tenant\IntegrationOutboxEvent::count()]);
        $balance = StockBalance::where('item_id', $this->item->id)->sole();
        $this->assertSame(['20.000000', '0.000000'], [(string) $balance->on_hand_qty, (string) $balance->reserved_qty]);

        // SolaInv says it holds nothing under that operation, and the corrected note can be dispatched.
        [$status, $body] = $this->refusal(fn () => $this->act('delivery.status', ['operation_uuid' => $cmd['operation_uuid']]));
        $this->assertSame([404, 'delivery_operation_unknown'], [$status, $body['code']]);
        $cmd['lines'][0]['entered_quantity'] = $cmd['lines'][0]['base_quantity'] = '4';
        $this->assertSame('posted', $this->act('delivery.dispatch', $cmd)['status']);
    }

    public function test_a_dispatch_is_reversed_at_once_and_its_entry_waits_for_the_original(): void
    {
        $this->boot();
        $cmd = $this->command('3');
        $sent = $this->act('delivery.dispatch', $cmd);
        $original = \App\Models\Tenant\IntegrationOutboxEvent::query()->where('event_type', 'shipment.posted')->where('aggregate_id', $sent['shipment_id'])->sole();
        $this->assertNotSame('sent', $original->status);

        $reverse = ['operation_uuid' => (string) Str::uuid(), 'reverses_operation_uuid' => $cmd['operation_uuid'], 'reason' => 'Wrong truck', 'finance_capabilities' => self::SUPPORT];
        $this->assertSame('reversed', $this->act('delivery.reverse', $reverse)['status']);
        $this->assertTrue($this->act('delivery.reverse', $reverse)['replayed']);
        $this->assertSame('20.000000', (string) StockBalance::where('item_id', $this->item->id)->sole()->on_hand_qty);

        $entries = \App\Models\Tenant\IntegrationOutboxEvent::query()->where('depends_on_event_uuid', $original->event_uuid)->get();
        $this->assertCount(1, $entries, 'one reversal entry, bound to the original');
        $this->assertSame(['sales.shipment.confirmed', 'sales.shipment.reversed'], SalesDocumentOutbox::orderBy('id')->pluck('event_type')->all());

        // The worker still refuses to build it until the original is posted, then builds an exact reversal.
        try {
            app(\App\Services\Integration\SolaInvJournalContractBuilder::class)->build($entries[0]);
            $this->fail('Built before the original was posted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('posted original Finance journal', $e->getMessage());
        }
        $this->journalPosted((int) $sent['shipment_id']);
        $back = app(\App\Services\Integration\SolaInvJournalContractBuilder::class)->build($entries[0]->fresh());
        $this->assertSame($original->idempotency_key, $back['source']['reversal']['original_source_key']);
    }

    public function test_capabilities_advertise_delivery_notes_1(): void
    {
        $this->boot();
        $c = $this->act('delivery.capabilities', []);
        $this->assertSame(1, $c['delivery_notes']);
        $this->assertSame('delivery.v1', $c['contract']);
        $this->assertTrue($c['can_dispatch']);
        $this->assertContains('shipment_reversal', $c['features']);
    }

    public function test_delivery_linked_acknowledgement_completes_a_shipment_event(): void
    {
        $ok = DocumentHandoffOutcome::classify(['successful' => true, 'data' => ['state' => 'delivery_linked', 'delivery_note_id' => 9, 'operation_uuid' => (string) Str::uuid()]], 'sales.shipment.confirmed');
        $this->assertTrue($ok['successful']);
        $bad = DocumentHandoffOutcome::classify(['successful' => true, 'data' => ['state' => 'delivery_linked']], 'sales.shipment.confirmed');
        $this->assertFalse($bad['successful']);
        $this->assertTrue(DocumentHandoffOutcome::classify(['successful' => true, 'data' => ['invoice_id' => 4]], 'sales.shipment.confirmed')['successful']);
    }

    public function test_reader_returns_posted_delivery_facts_without_money_and_flags_historical(): void
    {
        $this->boot();
        $cmd = $this->command('3');
        $out = $this->act('delivery.dispatch', $cmd);
        $facts = $this->act('delivery.shipments.show', ['shipment_id' => $out['shipment_id']]);
        $this->assertSame('DLN-000001', $facts['number']);
        $this->assertSame('delivery_note', $facts['origin']);
        $this->assertFalse($facts['is_historical']);
        $this->assertSame('703', $facts['customer']['external_id']);
        $this->assertSame('3.000000', $facts['lines'][0]['quantity']);
        $this->assertSame($this->item->sku, $facts['lines'][0]['code']);
        $this->assertSame('0.000000', $facts['lines'][0]['returned_quantity']);
        $json = json_encode($facts);
        foreach (['price', 'cost', 'total', 'tax', 'amount', 'discount'] as $money) {
            $this->assertStringNotContainsString($money, strtolower(implode(',', array_keys(array_merge($facts, $facts['lines'][0])))), $money);
        }
        $this->assertStringNotContainsString('unit_cost', $json);

        // historical helper shipment: excluded from search by default, flagged when asked
        $hist = Shipment::query()->findOrFail($out['shipment_id'])->replicate(['posted_at']);
        $hist->shipment_number = 'INV-OLD-1';
        $hist->notes = 'Historical source 77; workflow helper, not an additional financial event.';
        $hist->delivery_note_uuid = null;
        $hist->posted_guard_key = 'historical-test-guard';
        $hist->save();
        $default = $this->act('delivery.shipments.search', []);
        $this->assertSame([$out['shipment_id']], array_column($default['items'], 'shipment_id'));
        $all = $this->act('delivery.shipments.search', ['include_historical' => true]);
        $this->assertCount(2, $all['items']);
        $flag = collect($all['items'])->firstWhere('shipment_id', $hist->id);
        $this->assertTrue($flag['is_historical']);
        $this->assertSame('historical_source', $flag['origin']);
        $this->assertTrue($this->act('delivery.shipments.show', ['shipment_id' => $hist->id])['is_historical']);
        $this->assertCount(1, $this->act('delivery.shipments.search', ['unlinked_only' => true, 'include_historical' => true])['items']);
    }

    public function test_posted_returns_are_netted_in_the_reader(): void
    {
        $this->boot();
        $out = $this->act('delivery.dispatch', $this->command('4'));
        $shipment = Shipment::findOrFail($out['shipment_id']);
        $return = app(\App\Services\Documents\SalesReturnService::class)->createDraft(['return_number' => 'RMA-1', 'shipment_id' => $shipment->id, 'reason' => 'Damaged on site'],
            [['source_line_id' => $shipment->lines->first()->id, 'item_id' => $this->item->id, 'returned_qty' => '1', 'entered_qty' => '1', 'condition' => 'resellable']]);
        $this->assertSame('0.000000', $this->act('delivery.shipments.show', ['shipment_id' => $shipment->id])['lines'][0]['returned_quantity'], 'a draft return is not a return yet');
        \Illuminate\Support\Facades\DB::connection('tenant')->table('sales_returns')->where('id', $return->id)->update(['status' => 'posted']);
        $facts = $this->act('delivery.shipments.show', ['shipment_id' => $shipment->id]);
        $this->assertSame('1.000000', $facts['lines'][0]['returned_quantity']);
        $this->assertSame('1.000000', $facts['lines'][0]['returned_base_quantity']);
    }

    public function test_an_order_with_unrelated_state_is_not_touched(): void
    {
        $this->boot();
        $this->act('delivery.dispatch', $this->command('2'));
        $order = SalesOrder::query()->where('source_app', 'delivery_note')->sole();
        $this->assertSame('shipped', $order->status);
        $this->assertSame('0.0000', (string) $order->lines->first()->unit_price);
    }

    public function test_lot_and_serial_codes_are_found_for_the_item_and_an_unknown_code_posts_nothing(): void
    {
        $this->boot('lot');
        $command = $this->command();
        $command['lines'][0]['lot_code'] = 'NO-SUCH-LOT';
        $before = StockLedger::count();
        try {
            $this->act('delivery.dispatch', $command);
            $this->fail('An unknown lot was shipped.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('lines.0.lot_id', $e->errors());
        }
        $this->assertSame($before, StockLedger::count());

        $command['lines'][0]['lot_code'] = 'QA-DISPATCH-LOT';
        $this->assertSame('posted', $this->act('delivery.dispatch', $command)['status']);
        $this->assertTrue($this->act('delivery.dispatch', $command)['replayed']);
        $this->assertSame($before + 1, StockLedger::count());
    }

    public function test_serial_codes_ship_exactly_those_serials(): void
    {
        $this->boot('serial');
        $command = $this->command('2');
        $command['lines'][0]['serial_codes'] = ['QA-DISPATCH-S-3', 'QA-DISPATCH-S-5'];
        $shipment = $this->act('delivery.dispatch', $command)['shipment_id'];
        $serials = \App\Models\Tenant\ShipmentLine::query()->where('shipment_id', $shipment)->pluck('serial_id');
        $this->assertEqualsCanonicalizing(['QA-DISPATCH-S-3', 'QA-DISPATCH-S-5'], \App\Models\Tenant\SerialNumber::query()->whereIn('id', $serials)->pluck('serial')->all());
    }
}
