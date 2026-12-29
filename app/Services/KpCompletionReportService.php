<?php

namespace App\Services;

use App\Models\KpAssignment;
use App\Models\KpPeriod;
use App\Models\KpScoreVisibilityOverride;
use App\Support\StudentScoreVisibility;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class KpCompletionReportService
{
    public const MISSING_OPTIONS = [
        'scores_incomplete' => 'Nilai penilai belum lengkap',
        'final_score_not_calculated' => 'Nilai akhir belum difinalisasi koordinator',
        'final_score_not_published' => 'Nilai akhir belum dipublikasikan',
        'exam_completed' => 'Sidang KP belum selesai',
        'final_report_approved' => 'Laporan final belum disetujui',
        'post_exam_report_approved' => 'Dokumen pascasidang belum disetujui',
        'student_questionnaire_submitted' => 'Kuisioner KP belum diisi',
        'payment_proof_approved' => 'Bukti pembayaran belum disetujui',
        'student_blocked' => 'Akses ditahan koordinator',
    ];

    public function __construct(private readonly StudentScoreVisibility $visibility) {}

    public function rows(?KpPeriod $period, ?string $search = null, ?string $missing = null): Collection
    {
        if (! $period) {
            return collect();
        }

        $assignments = KpAssignment::query()
            ->with(['student.user', 'place', 'period.assessmentComponents', 'internalSupervisor.user', 'fieldSupervisor.user', 'exam.examiners.user', 'exam.examiner.user', 'scores', 'finalScore', 'finalReport', 'examRequest', 'postExamReport'])
            ->where('kp_period_id', $period->id)
            ->whereIn('status', ['aktif', 'berjalan', 'selesai'])
            ->when(filled($search), fn ($query) => $query->whereHas('student', fn ($student) => $student
                ->where('nim', 'like', '%'.$search.'%')
                ->orWhereHas('user', fn ($user) => $user->where('name', 'like', '%'.$search.'%'))))
            ->get();

        $deniedStudents = KpScoreVisibilityOverride::query()
            ->where('kp_period_id', $period->id)
            ->where('can_view', false)
            ->pluck('student_id')
            ->flip();

        return $assignments->map(function (KpAssignment $assignment) use ($deniedStudents): array {
            $issues = [];
            if (! $assignment->isAllRequiredScoresSubmitted()) {
                $issues['scores_incomplete'] = self::MISSING_OPTIONS['scores_incomplete'];
            }
            if (! $assignment->finalScore) {
                $issues['final_score_not_calculated'] = self::MISSING_OPTIONS['final_score_not_calculated'];
            } elseif (! $assignment->finalScore->isVisibleToStudent()) {
                $issues['final_score_not_published'] = self::MISSING_OPTIONS['final_score_not_published'];
            }
            foreach ($this->visibility->requirements($assignment) as $requirement) {
                if (! $requirement['ready']) {
                    $issues[$requirement['key']] = self::MISSING_OPTIONS[$requirement['key']];
                }
            }
            if ($deniedStudents->has($assignment->student_id)) {
                $issues['student_blocked'] = self::MISSING_OPTIONS['student_blocked'];
            }

            return [
                'assignment_id' => $assignment->id,
                'student' => $assignment->student->user->name,
                'nim' => $assignment->student->nim,
                'place' => $assignment->place->name,
                'issues' => $issues,
            ];
        })->filter(fn (array $row) => $row['issues'] && (! $missing || isset($row['issues'][$missing])))
            ->sortBy('student', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    public function selectedPeriod(Request $request): ?KpPeriod
    {
        return $request->filled('period')
            ? KpPeriod::find($request->integer('period'))
            : KpPeriod::latest()->first();
    }
}
