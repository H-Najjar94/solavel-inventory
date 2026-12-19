<?php

namespace App\Services\Delivery;

use App\Models\Tenant\IntegrationSetting;

/**
 * SolaInv only creates note-born shipments when SolaCount has advertised support for
 * the delivery contract: an older SolaCount would ignore `auto_invoice:false` and draft an invoice.
 */
final class DeliveryFinanceSupport
{
    public const CONTRACT = 'delivery.v1';

    public const REQUIRED = ['no_auto_draft', 'delivery_ack', 'shipment_reversal'];

    public const SERVER_FEATURES = ['no_auto_draft', 'delivery_ack', 'shipment_reversal', 'delivery_read'];

    /** @return array{contract:string,features:string[]}|null */
    public static function normalise(mixed $advert): ?array
    {
        if (! is_array($advert) || ($advert['contract'] ?? null) !== self::CONTRACT || ! is_array($advert['features'] ?? null)) {
            return null;
        }
        $features = array_values(array_unique(array_map('strval', $advert['features'])));
        if (array_diff(self::REQUIRED, $features) !== []) {
            return null;
        }

        return ['contract' => self::CONTRACT, 'features' => $features];
    }

    /** Record the advertised support with the connection and refuse when it is missing or incomplete. */
    public function assertAndStore(?IntegrationSetting $setting, mixed $advert): array
    {
        $support = self::normalise($advert);
        abort_if($support === null, 409, 'delivery_finance_support_missing');
        if ($setting) {
            $meta = (array) $setting->meta;
            if (($meta['finance_delivery']['contract'] ?? null) !== $support['contract'] || ($meta['finance_delivery']['features'] ?? null) !== $support['features']) {
                $meta['finance_delivery'] = $support;
                $setting->meta = $meta;
                $setting->save(); // only when the advertisement changes: no write per call
            }
        }

        return $support;
    }

    public function stored(?IntegrationSetting $setting): ?array
    {
        return self::normalise(data_get($setting?->meta, 'finance_delivery'));
    }
}
