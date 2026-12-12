<?php

namespace App\Http\Controllers\Management;

use App\Exports\KpTableReportExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Management\FinalizeScoreRequest;
use App\Http\Requests\Management\UnlockScoreRequest;
use App\Models\KpAssignment;
use App\Models\KpFinalScore;
use App\Models\KpPeriod;
use App\Models\KpScoreVisibilityOverride;
use App\Models\User;
use App\Services\KpAssessmentService;
use App\Services\PendingScoreReminderService;
use App\Support\KpScoreCalculator;
use App\Support\StudentScoreVisibility;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ScoreMonitoringController extends Controller
{
    public function index(Request $request, KpAssessmentService $assessment, PendingScoreReminderService $reminders): View
    {
        $section = in_array($request->input('section'), ['students', 'pending'], true)
            ? $request->input('section')
            : 'students';
        $periods = KpPeriod::latest()->get();
        $selectedPeriod = $request->filled('period')
            ? $periods->firstWhere('id', (int) $request->period)
            : $periods->first();

        if ($selectedPeriod) {
            $assessment->ensureDefaultComponents($selectedPeriod, $request->user());
        }

        $assignmentQuery = $this->studentAssignmentQuery($selectedPeriod);

        $studentCount = (clone $assignmentQuery)->count();
        $this->filterStudentAssignments($assignmentQuery, $section === 'students' ? $request->input('q') : null);
        $assignments = $assignmentQuery
            ->latest()
            ->paginate(10)->withQueryString();

        $allPendingAssessors = $selectedPeriod ? $reminders->pendingForPeriod($selectedPeriod) : collect();
        $pendingAssessorCount = $allPendingAssessors->count();
        $pendingAssessors = $reminders->filterPending($allPendingAssessors,
            $section === 'pending' ? $this->pendingRole($request) : null,
            $section === 'pending' ? $this->pendingStage($request) : null,
            $section === 'pending' ? $request->input('q') : null,
        );

        return view('management.scores.index', [
            'assignments' => $assignments,
            'periods' => $periods,
            'selectedPeriod' => $selectedPeriod,
            'filters' => [...$request->only(['period', 'q']), 'role' => $this->pendingRole($request), 'stage' => $this->pendingStage($request), 'section' => $section],
            'studentCount' => $studentCount,
            'pendingAssessors' => $pendingAssessors,
            'pendingAssessorCount' => $pendingAssessorCount,
            'mailDeliveryEnabled' => $this->mailDeliveryEnabled(),
        ]);
    }

    public function studentPreview(Request $request, KpAssessmentService $assessment): View
    {
        return view('management.scores.student-preview', $this->studentReportData($request, $assessment) + [
            'printMode' => $request->boolean('print'),
        ]);
    }

    public function studentDownload(string $format, Request $request, KpAssessmentService $assessment): Response|BinaryFileResponse
    {
        abort_unless(in_array($format, ['pdf', 'excel'], true), 404);

        $data = $this->studentReportData($request, $assessment);
        $filename = 'monitoring-nilai-kp-'.str($data['period']?->name ?? 'semua-periode')->slug().'-'.now()->format('Ymd-His');

        if ($format === 'excel') {
            $rows = $data['rows']->map(fn (array $row) => [
                'No' => $row['number'],
                'Mahasiswa' => $row['student'],
                'NIM' => $row['nim'],
                'Tempat KP' => $row['place'],
                'Kelengkapan (%)' => $row['completion'],
                'Nilai Akhir' => $row['final_score'] ?? '-',
                'Status' => $row['status'],
            ]);

            return Excel::download(new KpTableReportExport('Monitoring Nilai KP', $data['filters'], $rows, [
                'No' => '', 'Mahasiswa' => '', 'NIM' => '', 'Tempat KP' => '', 'Kelengkapan (%)' => '', 'Nilai Akhir' => '', 'Status' => '',
            ]), $filename.'.xlsx');
        }

        $pdf = Pdf::loadView('management.scores.student-pdf', $data)
            ->setPaper('a4', 'landscape')
            ->setOption(['defaultFont' => 'DejaVu Sans', 'dpi' => 120, 'isRemoteEnabled' => false]);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
        ]);
    }

    public function pendingPreview(Request $request, KpAssessmentService $assessment, PendingScoreReminderService $reminders): View
    {
        return view('management.scores.pending-preview', $this->pendingReportData($request, $assessment, $reminders) + [
            'printMode' => $request->boolean('print'),
        ]);
    }

    public function pendingPdf(Request $request, KpAssessmentService $assessment, PendingScoreReminderService $reminders): Response
    {
        $data = $this->pendingReportData($request, $assessment, $reminders);
        $filename = 'penilai-belum-submit-'.str($data['period']?->name ?? 'semua-periode')->slug().'-'.now()->format('Ymd-His').'.pdf';
        $pdf = Pdf::loadView('management.scores.pending-pdf', $data)
            ->setPaper('a4', 'landscape')
            ->setOption(['defaultFont' => 'DejaVu Sans', 'dpi' => 120, 'isRemoteEnabled' => false]);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function sendReminder(Request $request, User $assessor, PendingScoreReminderService $reminders): RedirectResponse
    {
        if (! $this->mailDeliveryEnabled()) {
            return back()->withErrors(['email' => 'Server email belum dikonfigurasi. Atur MAIL_MAILER dan SMTP pada VPS terlebih dahulu.']);
        }

        $validated = $request->validate([
            'period_id' => ['required', Rule::exists('kp_periods', 'id')],
            'assessor_type' => ['required', Rule::in(['pembimbing_dalam', 'pembimbing_lapangan', 'penguji'])],
            'stage' => ['nullable', Rule::in(['completed', 'elapsed', 'scheduled', 'unscheduled', 'postponed'])],
            'q' => ['nullable', 'string', 'max:255'],
        ]);
        $period = KpPeriod::findOrFail($validated['period_id']);
        $pending = $reminders->filterPending($reminders->pendingForPeriod($period), $validated['assessor_type'], $validated['stage'] ?? null, $validated['q'] ?? null)
            ->first(fn (array $row): bool => $row['assessor']->is($assessor));

        if (! $pending) {
            return back()->with('status', 'Penilai tersebut sudah melengkapi nilai atau belum memasuki tahap penilaian.');
        }

        $reminders->send($pending, $period);

        return back()->with('status', 'Pengingat nilai berhasil dikirim ke '.$assessor->email.'.');
    }

    public function sendAllReminders(Request $request, PendingScoreReminderService $reminders): RedirectResponse
    {
        if (! $this->mailDeliveryEnabled()) {
            return back()->withErrors(['email' => 'Server email belum dikonfigurasi. Atur MAIL_MAILER dan SMTP pada VPS terlebih dahulu.']);
        }

        $validated = $request->validate([
            'period_id' => ['required', Rule::exists('kp_periods', 'id')],
            'role' => ['nullable', Rule::in(['pembimbing_dalam', 'pembimbing_lapangan', 'penguji'])],
            'stage' => ['nullable', Rule::in(['completed', 'elapsed', 'scheduled', 'unscheduled', 'postponed'])],
            'q' => ['nullable', 'string', 'max:255'],
        ]);
        $period = KpPeriod::findOrFail($validated['period_id']);
        $pending = $reminders->filterPending($reminders->pendingForPeriod($period), $validated['role'] ?? null, $validated['stage'] ?? null, $validated['q'] ?? null);

        foreach ($pending as $row) {
            $reminders->send($row, $period);
        }

        return back()->with('status', $pending->isEmpty()
            ? 'Tidak ada penilai yang perlu diingatkan.'
            : 'Pengingat berhasil dikirim kepada '.$pending->count().' penilai.');
    }

    public function show(KpAssignment $assignment, KpAssessmentService $service, KpScoreCalculator $calculator, StudentScoreVisibility $visibility): View
    {
        $this->ensureActiveAssignment($assignment);
        $assignment->loadMissing('period');
        $service->ensureDefaultComponents($assignment->period, request()->user());
        $assignment->refresh();
        $assignmentForView = $assignment->load(['period.assessmentComponents', 'student.user', 'place', 'internalSupervisor.user', 'fieldSupervisor.user', 'exam.examiner.user', 'exam.examiners.user', 'scores.component', 'scores.assessor', 'logbooks', 'finalScore', 'finalReport']);

        $examinerUsers = $assignmentForView->exam
            ? $assignmentForView->exam->examinerLecturers()->pluck('user')->filter()->values()
            : collect();
        while ($examinerUsers->count() < 2) {
            $examinerUsers->push(null);
        }

        $assessors = [
            'pembimbing_dalam' => collect([$assignmentForView->internalSupervisor?->user])->filter()->values(),
            'pembimbing_lapangan' => collect([$assignmentForView->fieldSupervisor?->user])->filter()->values(),
            'penguji' => $examinerUsers,
        ];
        $scoreRows = $assignmentForView->period->assessmentComponents
            ->where('status', 'aktif')
            ->sortBy([['assessor_type', 'asc'], ['sort_order', 'asc']])
            ->flatMap(function ($component) use ($assignmentForView, $assessors) {
                $componentAssessors = $assessors[$component->assessor_type] ?? collect();
                if ($componentAssessors->isEmpty()) {
                    $componentAssessors = collect([null]);
                }

                return $componentAssessors->map(function (?User $assessor, int $assessorIndex) use ($assignmentForView, $component) {
                    $score = $assessor
                        ? $assignmentForView->scores->first(fn ($item) => (int) $item->kp_assessment_component_id === (int) $component->id
                            && (int) $item->assessor_user_id === (int) $assessor->id)
                        : null;

                    return [
                        'component' => $component,
                        'assessor' => $assessor,
                        'assessor_label' => $component->assessor_type === 'penguji'
                            ? 'Penguji '.($assessorIndex + 1)
                            : $component->assessorTypeLabel(),
                        'score' => $score,
                    ];
                });
            })
            ->values();

        return view('management.scores.show', [
            'assignment' => $assignmentForView,
            'breakdown' => $calculator->breakdown($assignmentForView),
            'scoreVisibility' => $visibility->resolve($assignmentForView),
            'scoreRows' => $scoreRows,
        ]);
    }

    public function updatePeriodVisibility(Request $request, KpPeriod $period): RedirectResponse
    {
        $validated = $request->validate([
            'score_visible_to_students' => ['required', 'boolean'],
        ]);

        $period->update([
            'score_visible_to_students' => (bool) $validated['score_visible_to_students'],
            'updated_by' => $request->user()?->id,
        ]);

        return back()->with('status', $period->score_visible_to_students
            ? 'Akses nilai mahasiswa periode ini dibuka.'
            : 'Akses nilai mahasiswa periode ini ditutup.');
    }

    public function updateVisibilityOverride(Request $request, KpAssignment $assignment): RedirectResponse
    {
        $this->ensureActiveAssignment($assignment);
        $validated = $request->validate([
            'visibility_override' => ['required', Rule::in(['inherit', 'allow', 'deny'])],
            'visibility_note' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($validated['visibility_override'] === 'inherit') {
            KpScoreVisibilityOverride::query()
                ->where('kp_period_id', $assignment->kp_period_id)
                ->where('student_id', $assignment->student_id)
                ->delete();

            return back()->with('status', 'Akses nilai mahasiswa kembali mengikuti pengaturan periode.');
        }

        $override = KpScoreVisibilityOverride::firstOrNew([
            'kp_period_id' => $assignment->kp_period_id,
            'student_id' => $assignment->student_id,
        ]);

        if (! $override->exists) {
            $override->created_by = $request->user()?->id;
        }

        $override->fill([
            'can_view' => $validated['visibility_override'] === 'allow',
            'note' => $validated['visibility_note'] ?? null,
            'updated_by' => $request->user()?->id,
        ])->save();

        return back()->with('status', $override->can_view
            ? 'Mahasiswa ini boleh melihat nilai secara khusus.'
            : 'Akses nilai mahasiswa ini ditahan.');
    }

    public function calculate(KpAssignment $assignment, KpAssessmentService $service): RedirectResponse
    {
        $this->ensureActiveAssignment($assignment);
        $service->calculateFinalScore($assignment);
        return back()->with('status', 'Nilai akhir berhasil dihitung.');
    }

    public function override(Request $request, KpAssignment $assignment, KpAssessmentService $service): RedirectResponse
    {
        $this->ensureActiveAssignment($assignment);
        $validated = $request->validate([
            'attendance_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'attendance_note' => ['nullable', 'string', 'max:2000'],
            'scores' => ['nullable', 'array'],
            'scores.*.component_id' => ['required', Rule::exists('kp_assessment_components', 'id')],
            'scores.*.assessor_user_id' => ['nullable', Rule::exists('users', 'id')],
            'scores.*.score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'scores.*.note' => ['nullable', 'string', 'max:2000'],
        ]);

        $rows = collect($validated['scores'] ?? [])
            ->filter(fn (array $row) => $row['score'] !== null && $row['score'] !== '')
            ->values()
            ->all();

        $service->overrideScores(
            $request->user(),
            $assignment,
            $rows,
            $request->filled('attendance_score') ? (float) $validated['attendance_score'] : null,
            $validated['attendance_note'] ?? null
        );

        $service->calculateFinalScore($assignment->fresh());

        return back()->with('status', 'Koreksi nilai berhasil disimpan dan nilai akhir dihitung ulang.');
    }

    public function finalize(FinalizeScoreRequest $request, KpAssignment $assignment, KpAssessmentService $service): RedirectResponse
    {
        $this->ensureActiveAssignment($assignment);
        $service->finalizeScore($request->user(), $assignment, $request->note);
        return back()->with('status', 'Nilai akhir berhasil dikunci.');
    }

    public function publish(KpFinalScore $finalScore, KpAssessmentService $service): RedirectResponse
    {
        $this->ensureActiveAssignment($finalScore->assignment);
        $service->publishScore(request()->user(), $finalScore);
        return back()->with('status', 'Nilai akhir berhasil dipublish.');
    }

    public function unlock(UnlockScoreRequest $request, KpFinalScore $finalScore, KpAssessmentService $service): RedirectResponse
    {
        $this->ensureActiveAssignment($finalScore->assignment);
        $service->unlockScore($request->user(), $finalScore, $request->reason);
        return back()->with('status', 'Nilai akhir berhasil dibuka kembali.');
    }

    private function ensureActiveAssignment(KpAssignment $assignment): void
    {
        abort_unless(in_array($assignment->status, ['aktif', 'berjalan', 'selesai'], true), 404);
    }

    private function mailDeliveryEnabled(): bool
    {
        return ! in_array(config('mail.default'), ['log', 'array'], true);
    }

    private function studentAssignmentQuery(?KpPeriod $period)
    {
        return KpAssignment::with(['period.assessmentComponents', 'student.user', 'place', 'internalSupervisor.user', 'fieldSupervisor.user', 'exam.examiner.user', 'exam.examiners.user', 'scores.component', 'finalScore'])
            ->whereIn('status', ['aktif', 'berjalan', 'selesai'])
            ->when($period, fn ($query) => $query->where('kp_period_id', $period->id));
    }

    private function filterStudentAssignments($query, ?string $search): void
    {
        if (filled($search)) {
            $query->whereHas('student', fn ($student) => $student->where('nim', 'like', '%'.$search.'%')
                ->orWhereHas('user', fn ($user) => $user->where('name', 'like', '%'.$search.'%')));
        }
    }

    private function studentReportData(Request $request, KpAssessmentService $assessment): array
    {
        $period = $request->filled('period')
            ? KpPeriod::find($request->integer('period'))
            : KpPeriod::latest()->first();

        if ($period) {
            $assessment->ensureDefaultComponents($period, $request->user());
        }

        $query = $this->studentAssignmentQuery($period);
        $this->filterStudentAssignments($query, $request->input('q'));

        $rows = $query->latest()->get()->values()->map(function (KpAssignment $assignment, int $index): array {
            $complete = $assignment->isAllRequiredScoresSubmitted();

            return [
                'number' => $index + 1,
                'student' => $assignment->student->user->name,
                'nim' => $assignment->student->nim,
                'place' => $assignment->place->name,
                'completion' => $assignment->scoresCompletionPercentage(),
                'completion_label' => $complete ? 'Lengkap' : 'Belum lengkap',
                'final_score' => $assignment->finalScore?->final_score,
                'status' => $assignment->finalScore?->statusLabel() ?? 'Belum dihitung',
            ];
        });

        return [
            'period' => $period,
            'rows' => $rows,
            'query' => array_filter(['period' => $period?->id, 'q' => $request->input('q')]),
            'filters' => [
                'Periode' => $period?->name ?? 'Belum ada periode',
                'Pencarian' => $request->filled('q') ? $request->string('q')->toString() : 'Semua mahasiswa',
            ],
            'logoSrc' => $this->fileDataUri(public_path('images/logo-ubp-karawang.png'), 'image/png'),
        ];
    }

    private function pendingReportData(Request $request, KpAssessmentService $assessment, PendingScoreReminderService $reminders): array
    {
        $period = $request->filled('period')
            ? KpPeriod::find($request->integer('period'))
            : KpPeriod::latest()->first();

        if ($period) {
            $assessment->ensureDefaultComponents($period, $request->user());
        }

        $pendingAssessors = $reminders->filterPending($period ? $reminders->pendingForPeriod($period) : collect(),
            $this->pendingRole($request), $this->pendingStage($request), $request->input('q'));

        return [
            'period' => $period,
            'pendingAssessors' => $pendingAssessors,
            'pendingAssignmentCount' => $pendingAssessors->sum('pending_count'),
            'uniqueStudentCount' => $pendingAssessors->flatMap(fn (array $row) => $row['items']->pluck('assignment_id'))->unique()->count(),
            'query' => array_filter(['period' => $period?->id, 'q' => $request->input('q'), 'role' => $this->pendingRole($request), 'stage' => $this->pendingStage($request)]),
            'filters' => [
                'Periode' => $period?->name ?? 'Belum ada periode',
                'Pencarian' => $request->filled('q') ? $request->string('q')->toString() : 'Semua penilai',
                'Peran' => $this->pendingRoleLabel($this->pendingRole($request)),
                'Tahap sidang' => $this->pendingStageLabel($this->pendingStage($request)),
            ],
            'logoSrc' => $this->fileDataUri(public_path('images/logo-ubp-karawang.png'), 'image/png'),
        ];
    }

    private function pendingRole(Request $request): ?string
    {
        $role = $request->input('role');

        return in_array($role, ['pembimbing_dalam', 'pembimbing_lapangan', 'penguji'], true) ? $role : null;
    }

    private function pendingStage(Request $request): ?string
    {
        $stage = $request->input('stage');

        return in_array($stage, ['completed', 'elapsed', 'scheduled', 'unscheduled', 'postponed'], true) ? $stage : null;
    }

    private function pendingRoleLabel(?string $role): string
    {
        return match ($role) {
            'pembimbing_dalam' => 'Pembimbing Dalam',
            'pembimbing_lapangan' => 'Pembimbing Lapangan',
            'penguji' => 'Penguji',
            default => 'Semua peran',
        };
    }

    private function pendingStageLabel(?string $stage): string
    {
        return match ($stage) {
            'completed' => 'Sidang selesai',
            'elapsed' => 'Jadwal lewat, belum ditandai selesai',
            'scheduled' => 'Akan sidang',
            'unscheduled' => 'Belum dijadwalkan',
            'postponed' => 'Sidang ditunda',
            default => 'Semua tahap',
        };
    }

    private function fileDataUri(string $path, string $mime): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path));
    }
}
