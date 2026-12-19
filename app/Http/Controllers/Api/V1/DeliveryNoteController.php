<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Services\Delivery\DeliveryNoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeliveryNoteController extends ApiController
{
    public function __construct(private DeliveryNoteService $service) {}

    public function index(Request $request): JsonResponse
    {
        return $this->paginated($this->service->list(min(max((int) $request->query('per_page', 25), 1), 100)));
    }

    public function issue(int $shipment): JsonResponse
    {
        $r = $this->service->issue($shipment);

        return $this->success($this->service->present($r['note']) + ['replayed' => $r['replayed']], $r['replayed'] ? 200 : 201);
    }

    public function show(int $note): JsonResponse
    {
        return $this->success($this->service->present($this->service->find($note)));
    }

    public function receipt(Request $request, int $note): JsonResponse
    {
        $data = $request->validate(['receiver_name' => 'required|string|min:2|max:160', 'receiver_mobile' => 'nullable|string|max:40',
            'received_at' => 'required|date_format:Y-m-d|before_or_equal:today', 'exceptions' => 'nullable|string|max:2000']);

        return $this->success($this->service->present($this->service->receipt($note, $data)));
    }

    public function cancel(Request $request, int $note): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:500']);

        return $this->success($this->service->present($this->service->cancel($note, $data['reason'])));
    }
}
