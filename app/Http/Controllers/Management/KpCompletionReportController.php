<?php

namespace App\Http\Controllers\Management;

use App\Exports\KpTableReportExport;
use App\Http\Controllers\Controller;
use App\Models\KpPeriod;
use App\Services\KpAssessmentService;
use App\Services\KpCompletionReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class KpCompletionReportController extends Controller
{
    public function index(Request $request, KpCompletionReportService $report, KpAssessmentService $assessment): View
    {
        $data = $this->reportData($request, $report, $assessment);

        return view('management.scores.completion-index', $data + ['periods' => KpPeriod::latest()->get()]);
    }

    public function preview(Request $request, KpCompletionReportService $report, KpAssessmentService $assessment): View
    {
        return view('management.scores.completion-preview', $this->reportData($request, $report, $assessment) + [
            'printMode' => $request->boolean('print'),
        ]);
    }

    public function download(string $format, Request $request, KpCompletionReportService $report, KpAssessmentService $assessment): Response|BinaryFileResponse
    {
        abort_unless(in_array($format, ['pdf', 'excel'], true), 404);
        $data = $this->reportData($request, $report, $assessment);
        $filename = 'rekap-kekurangan-kp-'.str($data['period']?->name ?? 'tanpa-periode')->slug().'-'.now()->format('Ymd-His');

        if ($format === 'excel') {
            $rows = $data['rows']->map(fn (array $row, int $index) => [
                'No' => $index + 1,
                'Mahasiswa' => $row['student'],
                'NIM' => $row['nim'],
                'Tempat KP' => $row['place'],
                'Jumlah Kekurangan' => count($row['issues']),
                'Yang Belum Lengkap' => implode('; ', $row['issues']),
            ]);

            return Excel::download(new KpTableReportExport('Rekap Kekurangan Penyelesaian KP', $data['filters'], $rows, [
                'No' => '', 'Mahasiswa' => '', 'NIM' => '', 'Tempat KP' => '', 'Jumlah Kekurangan' => '', 'Yang Belum Lengkap' => '',
            ]), $filename.'.xlsx');
        }

        $pdf = Pdf::loadView('management.scores.completion-pdf', $data)
            ->setPaper('a4', 'landscape')
            ->setOption(['defaultFont' => 'DejaVu Sans', 'dpi' => 120, 'isRemoteEnabled' => false]);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
        ]);
    }

    private function reportData(Request $request, KpCompletionReportService $report, KpAssessmentService $assessment): array
    {
        $request->validate([
            'period' => ['nullable', 'integer', 'exists:kp_periods,id'],
            'q' => ['nullable', 'string', 'max:255'],
            'missing' => ['nullable', Rule::in(array_keys(KpCompletionReportService::MISSING_OPTIONS))],
        ]);
        $period = $report->selectedPeriod($request);
        if ($period) {
            $assessment->ensureDefaultComponents($period, $request->user());
        }
        $missing = $request->input('missing');
        $search = trim((string) $request->input('q', ''));

        return [
            'period' => $period,
            'rows' => $report->rows($period, $search, $missing),
            'options' => KpCompletionReportService::MISSING_OPTIONS,
            'query' => array_filter(['period' => $period?->id, 'q' => $search, 'missing' => $missing]),
            'filters' => [
                'Periode' => $period?->name ?? 'Belum ada periode',
                'Pencarian' => $search ?: 'Semua mahasiswa',
                'Kekurangan' => $missing ? KpCompletionReportService::MISSING_OPTIONS[$missing] : 'Semua jenis',
            ],
        ];
    }
}
