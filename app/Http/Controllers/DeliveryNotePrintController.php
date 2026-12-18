<?php

namespace App\Http\Controllers;

use App\Services\Delivery\DeliveryNoteService;
use Illuminate\Contracts\View\View;

/** Printable (browser print / save as PDF) delivery note. Reads the frozen content only: no price or cost exists in it. */
class DeliveryNotePrintController extends Controller
{
    public function __invoke(DeliveryNoteService $service, int $note): View
    {
        abort_unless(DeliveryNoteService::enabled(), 404);
        $n = $service->find($note);
        $locale = app()->getLocale();

        return view('delivery-note-print', ['note' => $n, 'dir' => in_array($locale, ['ar', 'ur'], true) ? 'rtl' : 'ltr', 'locale' => $locale]);
    }
}
