<?php

namespace App\Services\Integration;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Asked before SolaInv writes its first connection record. Goods on a SolaCount delivery note that are delivered and not invoiced yet
 * would be requested from SolaInv again by their later invoice, so they are settled first. SolaCount answers; SolaInv only words it.
 */
final class OpenDeliveryNotes
{
    public function __construct(private readonly FinanceConnectionClient $finance) {}

    public function assertSettled(int $clientId, int $organizationId, int $financeId, int $actorId): void
    {
        try {
            $answer = $this->finance->command(['client_id' => $clientId, 'organization_id' => $organizationId, 'finance_organization_id' => $financeId,
                'actor_id' => $actorId, 'action' => 'connection.preflight', 'idempotency_key' => 'connection-preflight-'.$organizationId]);
        } catch (RuntimeException $exception) {
            // A SolaCount release without this question refuses the action name (422). It has no delivery notes to protect.
            if ($exception->getCode() === 422) return;
            throw $exception;
        }
        if (($answer['allowed'] ?? true) === true) return;
        $count = (int) data_get($answer, 'open_delivery_notes.count', 0);
        $numbers = (array) data_get($answer, 'open_delivery_notes.numbers', []);
        throw ValidationException::withMessages(['connection' => __('inventory.integration.open_delivery_notes', ['count' => $count, 'notes' => implode(', ', $numbers).($count > count($numbers) ? ' …' : '')])]);
    }
}
