<?php

namespace App\Services\Delivery;

use App\Models\Tenant\IntegrationSetting;
use Illuminate\Http\Exceptions\HttpResponseException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Closed routing table of the delivery.* workspace actions. */
final class DeliveryWorkspace
{
    public const ACTIONS = ['delivery.capabilities', 'delivery.dispatch', 'delivery.status', 'delivery.reverse', 'delivery.shipments.search', 'delivery.shipments.show'];

    public function dispatch(string $action, array $data, ?IntegrationSetting $setting): array
    {
        abort_unless(in_array($action, self::ACTIONS, true), 404, 'workspace_action_unknown');
        $d = app(DeliveryDispatchService::class);

        try {
            return match ($action) {
                'delivery.capabilities' => $d->capabilities($data, $setting),
                'delivery.dispatch' => $d->dispatch($data, $setting),
                'delivery.status' => $d->status($data),
                'delivery.reverse' => $d->reverse($data, $setting),
                'delivery.shipments.search' => app(DeliveryShipmentReader::class)->search($data),
                'delivery.shipments.show' => app(DeliveryShipmentReader::class)->show($data),
            };
        } catch (HttpException $e) {
            // The general 404 answer replaces the message, and SolaCount decides on this code.
            if ($e->getStatusCode() !== 404 || ! str_starts_with($e->getMessage(), 'delivery_')) {
                throw $e;
            }
            throw new HttpResponseException(response()->json(['success' => false, 'code' => $e->getMessage(), 'message' => $e->getMessage()], 404));
        }
    }
}
