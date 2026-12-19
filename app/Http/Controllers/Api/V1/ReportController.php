<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\ApiController;
use App\Models\Tenant\InventoryScheduledReport;
use App\Services\Access\WarehouseAccessService;
use App\Services\Preferences\AccountPreferenceSync;
use App\Services\Reports\InventoryReportService;
use App\Services\Reports\ReportExportService;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ScheduledReportRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Thin reports controller. All query logic lives in InventoryReportService; this
 * just validates the report key, builds filters, and returns JSON or an export.
 * No report mutates stock.
 */
class ReportController extends ApiController
{
    /** Hard ceiling of an export; a report that reaches it says so (truncated) instead of stopping silently. */
    private const EXPORT_ROW_CEILING = 200000;

    public function __construct(
        private InventoryReportService $reports,
        private ReportExportService $export,
        private ScheduledReportRunner $scheduledReports,
        private WarehouseAccessService $warehouseAccess,
    ) {}

    /** List available reports (for the selector cards). */
    public function index(): JsonResponse
    {
        return $this->success(['reports' => collect(InventoryReportService::REPORTS)
            ->map(fn ($title, $key) => ['key' => $key, 'title' => InventoryReportService::title($key)])->values()]);
    }

    public function show(Request $request, string $report): JsonResponse
    {
        if (! InventoryReportService::exists($report)) {
            return $this->error('unknown_report', __('inventory.reports.unknown_report', ['report' => $report]), 404);
        }

        $filters = ReportFilters::fromRequest($request);
        if ($filters->warehouseId !== null) {
            $this->warehouseAccess->assertAllowed($filters->warehouseId);
        }

        return $this->success(\App\Support\MoneyVisibility::stripReport($this->reports->run($report, $filters)));
    }

    public function exportReport(Request $request, string $report): Response
    {
        if (! InventoryReportService::exists($report)) {
            return $this->error('unknown_report', __('inventory.reports.unknown_report', ['report' => $report]), 404);
        }

        $format = strtolower((string) $request->query('format', 'csv'));
        if (! in_array($format, ['csv', 'xlsx', 'pdf'], true)) {
            return $this->error('unknown_format', __('inventory.reports.unknown_format', ['format' => $format]), 422);
        }

        $filters = ReportFilters::fromRequest($request);
        if ($filters->warehouseId !== null) {
            $this->warehouseAccess->assertAllowed($filters->warehouseId);
        }
        // An export is the complete report (up to a stated hard ceiling), not the 1,000-row screen preview.
        $result = \App\Support\MoneyVisibility::stripReport($this->reports->run($report, $filters->withLimit(max($filters->limit, self::EXPORT_ROW_CEILING))));

        return match ($format) {
            'xlsx' => $this->export->xlsx($result),
            'pdf' => $this->export->pdf($result),
            default => $this->export->csv($result),
        };
    }

    public function schedules(): JsonResponse
    {
        abort_unless($this->warehouseAccess->allowedIds() === null, 403);

        return $this->success([
            'schedules' => InventoryScheduledReport::query()->orderByDesc('created_at')->get(),
        ]);
    }

    public function storeSchedule(Request $request): JsonResponse
    {
        abort_unless($this->warehouseAccess->allowedIds() === null, 403);
        $schedule = InventoryScheduledReport::query()->create($this->validatedSchedule($request));

        return $this->success($schedule->fresh(), 201);
    }

    public function updateSchedule(Request $request, InventoryScheduledReport $schedule): JsonResponse
    {
        abort_unless($this->warehouseAccess->allowedIds() === null, 403);
        $schedule->fill($this->validatedSchedule($request, $schedule))->save();

        return $this->success($schedule->fresh());
    }

    public function runSchedule(InventoryScheduledReport $schedule): JsonResponse
    {
        abort_unless($this->warehouseAccess->allowedIds() === null, 403);

        return $this->success($this->scheduledReports->run($schedule));
    }

    private function validatedSchedule(Request $request, ?InventoryScheduledReport $schedule = null): array
    {
        $data = $request->validate([
            'report_key' => ['required', 'string', Rule::in(array_keys(InventoryReportService::REPORTS))],
            'name' => ['required', 'string', 'max:191'],
            'filters' => ['nullable', 'array'],
            'recipients' => ['nullable', 'array'],
            'recipients.*' => ['required', 'email'],
            'frequency' => ['required', 'in:daily,weekly,monthly'],
            'format' => ['required', 'in:csv,xlsx,pdf'],
            'next_run_at' => ['nullable', 'date'],
            'is_active' => ['boolean'],
        ]);

        // Validate metadata separately: nested validation must not remove other
        // existing report filter keys from the validated parent array.
        $request->validate(['filters.locale' => ['nullable', 'string', Rule::in(AccountPreferenceSync::LOCALES)]]);

        $data['next_run_at'] = $data['next_run_at'] ?? $this->scheduledReports->nextRunAt($data['frequency']);
        $data['is_active'] = $data['is_active'] ?? true;

        // New schedules capture the selected language; edits retain the saved
        // language. Older/invalid saved metadata has an explicit English fallback.
        $locale = $schedule ? data_get($schedule->filters, 'locale') : app()->getLocale();
        $data['filters'] = array_replace((array) ($data['filters'] ?? []), [
            'locale' => in_array($locale, AccountPreferenceSync::LOCALES, true) ? $locale : 'en',
        ]);

        return $data;
    }
}
