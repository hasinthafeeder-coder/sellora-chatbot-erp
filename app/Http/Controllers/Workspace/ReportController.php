<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Attribution\Services\RoasReportingService;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Reports\Services\BusinessReportService;
use App\Domain\Users\Enums\BusinessPermission;
use App\Http\Controllers\Controller;
use App\Support\CsvCellSanitizer;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly BusinessReportService $reports,
        private readonly RoasReportingService $roas,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize(BusinessPermission::ReportsView->value);

        $business = $this->businessContext->business();
        $filters = [
            'from' => $request->string('from')->toString() ?: null,
            'to' => $request->string('to')->toString() ?: null,
        ];

        try {
            $overview = $this->reports->overview($business, $filters);
            $roasReport = $this->roas->report($business, $filters);
            $attribution = $roasReport['attribution'];
        } catch (InvalidArgumentException $exception) {
            return view('reports.index', [
                'overview' => null,
                'attribution' => null,
                'roasReport' => null,
                'filters' => $filters,
                'error' => $exception->getMessage(),
                'currency' => $business->currency ?: 'LKR',
            ]);
        }

        return view('reports.index', [
            'overview' => $overview,
            'attribution' => $attribution,
            'roasReport' => $roasReport,
            'filters' => $filters,
            'error' => null,
            'currency' => $business->currency ?: 'LKR',
        ]);
    }

    public function exportSalesCsv(Request $request): StreamedResponse|Response
    {
        $this->authorize(BusinessPermission::ReportsView->value);

        $business = $this->businessContext->business();
        $filters = [
            'from' => $request->string('from')->toString() ?: null,
            'to' => $request->string('to')->toString() ?: null,
        ];

        try {
            $range = $this->reports->resolveRange($business, $filters);
        } catch (InvalidArgumentException $exception) {
            return response($exception->getMessage(), 422);
        }

        $rows = $this->reports->salesCsvRows($business, $range['starts_at'], $range['ends_at']);
        $filename = sprintf(
            'sellora-sales-%s-%s.csv',
            $range['from_date'],
            $range['to_date'],
        );

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, [
                'order_id',
                'confirmed_at',
                'customer_name',
                'customer_phone',
                'subtotal',
                'delivery_fee',
                'total',
                'currency',
                'payment_status',
            ]);
            foreach ($rows as $row) {
                fputcsv($out, CsvCellSanitizer::row($row));
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
