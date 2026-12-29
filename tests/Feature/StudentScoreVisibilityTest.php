<?php

namespace Tests\Feature;

use App\Models\KpAssignment;
use App\Models\KpAssessmentComponent;
use App\Models\KpExam;
use App\Models\KpExamMinute;
use App\Models\KpExamRequest;
use App\Models\KpFinalReport;
use App\Models\KpFinalScore;
use App\Models\KpPeriod;
use App\Models\KpPlace;
use App\Models\KpPostExamReport;
use App\Models\KpQuestionnaire;
use App\Models\KpQuestionnaireResponse;
use App\Models\KpRegistration;
use App\Models\KpScoreVisibilityOverride;
use App\Models\KpScore;
use App\Models\FieldSupervisor;
use App\Models\Lecturer;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StudentScoreVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $koordinator;

    private User $mahasiswa;

    private Student $student;

    private KpPeriod $period;

    private KpAssignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->koordinator = $this->makeUser('koor-visibility@test.local', ['koordinator_kp']);
        $this->mahasiswa = $this->makeUser('student-visibility@test.local', ['mahasiswa']);
        $this->student = Student::create([
            'user_id' => $this->mahasiswa->id,
            'nim' => '2441624820199',
            'study_program' => 'Farmasi',
            'semester' => 7,
            'phone' => '081234567890',
            'status' => 'active',
        ]);
        $this->mahasiswa->forceFill(['profile_completed' => true])->save();

        $this->period = KpPeriod::create([
            'name' => 'KP TA 2026_2027',
            'status' => 'dibuka',
            'score_visible_to_students' => false,
        ]);
        $place = KpPlace::create(['name' => 'RS UAT', 'type' => 'rumah_sakit', 'status' => 'aktif']);
        $registration = KpRegistration::create([
            'kp_period_id' => $this->period->id,
            'student_id' => $this->student->id,
            'status' => 'terverifikasi',
        ]);

        $this->assignment = KpAssignment::create([
            'kp_period_id' => $this->period->id,
            'kp_registration_id' => $registration->id,
            'student_id' => $this->student->id,
            'kp_place_id' => $place->id,
            'status' => 'aktif',
            'assigned_by' => $this->koordinator->id,
            'assigned_at' => now(),
            'active_key' => $this->period->id.'-'.$this->student->id,
        ]);

        KpFinalScore::create([
            'kp_assignment_id' => $this->assignment->id,
            'final_score' => 88,
            'final_grade' => 'A',
            'status' => 'published',
            'published_at' => now(),
            'calculated_at' => now(),
        ]);

        KpFinalReport::create([
            'kp_assignment_id' => $this->assignment->id,
            'status' => 'disetujui',
            'internal_review_status' => 'disetujui',
            'field_review_status' => 'disetujui',
            'final_document_url' => 'https://drive.google.com/example-final-report',
            'submitted_at' => now(),
            'approved_at' => now(),
        ]);

        $examRequest = KpExamRequest::create([
            'kp_assignment_id' => $this->assignment->id,
            'requested_by' => $this->mahasiswa->id,
            'status' => 'dijadwalkan',
            'submitted_at' => now(),
            'payment_proof_url' => 'https://drive.google.com/example-payment-proof',
            'payment_proof_status' => KpExamRequest::PAYMENT_PROOF_APPROVED,
            'payment_proof_reviewed_by' => $this->koordinator->id,
            'payment_proof_reviewed_at' => now(),
        ]);

        $supervisorUser = $this->makeUser('supervisor-visibility@test.local', ['dosen']);
        $examinerUser = $this->makeUser('examiner-visibility@test.local', ['penguji']);
        $secondExaminerUser = $this->makeUser('second-examiner-visibility@test.local', ['penguji']);
        $fieldUser = $this->makeUser('field-visibility@test.local', ['pembimbing_lapangan']);
        $supervisor = Lecturer::create(['user_id' => $supervisorUser->id, 'nidn_nip' => '991101', 'status' => 'active']);
        $examiner = Lecturer::create(['user_id' => $examinerUser->id, 'nidn_nip' => '991102', 'status' => 'active']);
        $secondExaminer = Lecturer::create(['user_id' => $secondExaminerUser->id, 'nidn_nip' => '991103', 'status' => 'active']);
        $field = FieldSupervisor::create(['user_id' => $fieldUser->id, 'institution_name' => 'RS UAT', 'position' => 'Pembimbing', 'status' => 'active']);
        $this->assignment->update(['internal_supervisor_id' => $supervisor->id, 'field_supervisor_id' => $field->id]);

        $exam = KpExam::create([
            'kp_exam_request_id' => $examRequest->id,
            'kp_assignment_id' => $this->assignment->id,
            'supervisor_id' => $supervisor->id,
            'examiner_id' => $examiner->id,
            'chair_lecturer_id' => $supervisor->id,
            'exam_date' => now()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '10:00',
            'mode' => 'offline',
            'room' => 'Ruang Sidang UAT',
            'status' => 'selesai',
            'scheduled_by' => $this->koordinator->id,
            'scheduled_at' => now(),
        ]);
        $exam->examiners()->sync([
            $examiner->id => ['sort_order' => 1],
            $secondExaminer->id => ['sort_order' => 2],
        ]);

        foreach ([
            ['pembimbing_dalam', $supervisorUser],
            ['pembimbing_lapangan', $fieldUser],
            ['penguji', $examinerUser],
            ['penguji', $secondExaminerUser],
        ] as [$type, $assessor]) {
            $component = KpAssessmentComponent::firstOrCreate(
                ['kp_period_id' => $this->period->id, 'assessor_type' => $type, 'component_name' => $type],
                ['weight' => 100, 'max_score' => 100, 'status' => 'aktif', 'is_required' => true]
            );
            KpScore::create([
                'kp_assignment_id' => $this->assignment->id,
                'kp_exam_id' => $type === 'penguji' ? $exam->id : null,
                'kp_assessment_component_id' => $component->id,
                'assessor_user_id' => $assessor->id,
                'assessor_type' => $type,
                'score' => 88,
                'weighted_score' => 88,
                'status' => 'locked',
                'submitted_at' => now(),
                'locked_at' => now(),
            ]);
        }

        KpExamMinute::create([
            'kp_exam_id' => $exam->id,
            'minutes_number' => '001/BA-SKP/FF-UBP/IX/2026',
            'chair_lecturer_id' => $supervisor->id,
            'status' => 'terbit',
            'result' => 'lulus_revisi',
            'verification_code' => 'VISIBILITYTEST01',
            'closed_by' => $supervisorUser->id,
            'closed_at' => now(),
            'published_by' => $supervisorUser->id,
            'published_at' => now(),
        ]);

        KpPostExamReport::create([
            'kp_assignment_id' => $this->assignment->id,
            'status' => KpPostExamReport::STATUS_APPROVED,
            'document_url' => 'https://drive.google.com/example-post-exam-report',
            'document_label' => 'Laporan final pascasidang.pdf',
            'submitted_at' => now(),
            'reviewed_by' => $this->koordinator->id,
            'reviewed_at' => now(),
            'approved_at' => now(),
        ]);
    }

    public function test_student_score_is_hidden_until_period_visibility_is_opened(): void
    {
        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Nilai belum dapat dibuka')
            ->assertSee('Akses nilai periode ini belum dibuka oleh Koordinator KP.')
            ->assertDontSee('Nilai Akhir KP');

        $this->period->update(['score_visible_to_students' => true]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Nilai Akhir KP')
            ->assertSee('88')
            ->assertSee('A');
    }

    public function test_published_score_stays_hidden_when_second_examiner_is_missing(): void
    {
        $this->period->update(['score_visible_to_students' => true]);
        $this->assignment->exam->examiners()->detach($this->assignment->exam->examiners->last()->id);

        $this->assertFalse($this->assignment->fresh()->isAllRequiredScoresSubmitted());
        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Nilai seluruh pembimbing dan tim penguji belum lengkap.')
            ->assertDontSee('Nilai Akhir KP');
    }

    public function test_student_specific_override_can_allow_or_block_score_visibility(): void
    {
        KpScoreVisibilityOverride::create([
            'kp_period_id' => $this->period->id,
            'student_id' => $this->student->id,
            'can_view' => true,
            'note' => 'Boleh lihat lebih awal.',
            'created_by' => $this->koordinator->id,
            'updated_by' => $this->koordinator->id,
        ]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Nilai Akhir KP');

        $this->period->update(['score_visible_to_students' => true]);
        KpScoreVisibilityOverride::query()->update(['can_view' => false, 'note' => 'Ditahan khusus.']);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Akses nilai Anda ditahan oleh Koordinator KP.')
            ->assertDontSee('Nilai Akhir KP');
    }

    public function test_active_student_questionnaire_must_be_submitted_before_score_is_visible(): void
    {
        $this->period->update(['score_visible_to_students' => true]);
        $questionnaire = KpQuestionnaire::create([
            'kp_period_id' => $this->period->id,
            'audience' => KpQuestionnaire::AUDIENCE_STUDENT,
            'title' => 'Kuisioner Mahasiswa',
            'status' => 'aktif',
            'created_by' => $this->koordinator->id,
            'updated_by' => $this->koordinator->id,
        ]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Nilai belum bisa dibuka karena syarat akhir belum lengkap.')
            ->assertSee('Kuisioner KP mahasiswa sudah diisi')
            ->assertDontSee('Nilai Akhir KP');

        KpQuestionnaireResponse::create([
            'kp_questionnaire_id' => $questionnaire->id,
            'kp_assignment_id' => $this->assignment->id,
            'kp_place_id' => $this->assignment->kp_place_id,
            'kp_period_id' => $this->period->id,
            'respondent_user_id' => $this->mahasiswa->id,
            'respondent_role' => 'mahasiswa',
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Nilai Akhir KP');
    }

    public function test_completed_exam_is_required_to_view_score(): void
    {
        $this->period->update(['score_visible_to_students' => true]);
        $this->assignment->exam->update(['status' => 'dijadwalkan']);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Sidang KP sudah selesai')
            ->assertSee('Nilai baru dapat dibuka setelah Ketua Sidang menyelesaikan sidang.')
            ->assertDontSee('Nilai Akhir KP');

        $this->assignment->exam->update(['status' => 'selesai']);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Nilai Akhir KP')
            ->assertSee('88');
    }

    public function test_approved_payment_proof_is_required_to_view_score(): void
    {
        $this->period->update(['score_visible_to_students' => true]);
        $request = $this->assignment->examRequest;
        $request->update([
            'payment_proof_url' => null,
            'payment_proof_status' => null,
            'payment_proof_reviewed_by' => null,
            'payment_proof_reviewed_at' => null,
        ]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Bukti pembayaran KP disetujui koordinator')
            ->assertSee('Upload bukti pembayaran dari menu Sidang KP')
            ->assertDontSee('Nilai Akhir KP');

        $request->update([
            'payment_proof_url' => 'https://drive.google.com/example-correct-payment-proof',
            'payment_proof_status' => KpExamRequest::PAYMENT_PROOF_APPROVED,
            'payment_proof_reviewed_by' => $this->koordinator->id,
            'payment_proof_reviewed_at' => now(),
        ]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Nilai Akhir KP');
    }

    public function test_approved_post_exam_report_is_required_to_view_score(): void
    {
        $this->period->update(['score_visible_to_students' => true]);
        $this->assignment->postExamReport->update([
            'status' => KpPostExamReport::STATUS_REVISION,
            'approved_at' => null,
            'review_note' => 'Halaman pengesahan belum lengkap.',
        ]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Dokumen final pascasidang disetujui koordinator')
            ->assertDontSee('Nilai Akhir KP');

        $this->assignment->postExamReport->update([
            'status' => KpPostExamReport::STATUS_APPROVED,
            'approved_at' => now(),
        ]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')
            ->assertOk()
            ->assertSee('Nilai Akhir KP');
    }

    public function test_completion_report_lists_all_missing_steps_and_exports_filtered_results(): void
    {
        $this->assignment->finalScore->update(['status' => 'calculated']);
        $this->assignment->postExamReport->update(['status' => KpPostExamReport::STATUS_REVISION, 'approved_at' => null]);
        $this->assignment->examRequest->update(['payment_proof_status' => KpExamRequest::PAYMENT_PROOF_PENDING]);
        KpQuestionnaire::create([
            'kp_period_id' => $this->period->id,
            'title' => 'Kuisioner Mahasiswa KP',
            'audience' => KpQuestionnaire::AUDIENCE_STUDENT,
            'status' => 'aktif',
        ]);

        $url = '/management/scores/completion?period='.$this->period->id;
        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->get($url)->assertOk()
            ->assertSee($this->student->nim)
            ->assertSee('Nilai akhir belum dipublikasikan')
            ->assertSee('Dokumen pascasidang belum disetujui')
            ->assertSee('Kuisioner KP belum diisi')
            ->assertSee('Bukti pembayaran belum disetujui');

        $filtered = '?period='.$this->period->id.'&missing=student_questionnaire_submitted';
        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->get('/management/scores/completion/preview'.$filtered)->assertOk()->assertSee($this->student->nim);
        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->get('/management/scores/completion/download/pdf'.$filtered)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertDownload();
        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->get('/management/scores/completion/download/excel'.$filtered)->assertOk()->assertDownload();
        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/management/scores/completion/download/excel'.$filtered)->assertForbidden();

        $this->assignment->update(['status' => 'dibatalkan', 'active_key' => null]);
        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->get($url)->assertOk()->assertDontSee($this->student->nim);
    }

    public function test_completion_report_does_not_mark_period_access_as_student_deficit(): void
    {
        $this->assertFalse($this->period->score_visible_to_students);

        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->get('/management/scores/completion?period='.$this->period->id)
            ->assertOk()
            ->assertSee('0 mahasiswa belum lengkap')
            ->assertSee('Akses nilai periode masih ditutup')
            ->assertDontSee($this->student->nim);
    }

    public function test_unfinalized_score_is_labeled_as_preview_in_detail_and_coordinator_task_in_report(): void
    {
        $this->assignment->finalScore->delete();
        $url = '/management/scores/completion?period='.$this->period->id;

        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->get('/management/scores/'.$this->assignment->id)
            ->assertOk()
            ->assertSee('Pratinjau nilai akhir')
            ->assertSee('Angka ini belum menjadi nilai resmi.')
            ->assertSee('Nilai akhir belum difinalisasi oleh Koordinator KP.');

        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->get($url)
            ->assertOk()
            ->assertSee($this->student->nim)
            ->assertSee('Nilai akhir belum difinalisasi koordinator');

        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->get('/management/scores/completion/preview?period='.$this->period->id)
            ->assertOk()
            ->assertSee('Nilai akhir belum difinalisasi koordinator');
    }

    public function test_coordinator_can_revoke_post_exam_approval_and_student_score_closes_immediately(): void
    {
        $this->period->update(['score_visible_to_students' => true]);
        config()->set('ta_integration.status_token', 'shared-test-token');
        $report = $this->assignment->postExamReport;

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')->assertOk()->assertSee('Nilai Akhir KP');
        $this->withToken('shared-test-token')
            ->getJson('/api/internal/v1/ta-eligibility/'.$this->student->nim)
            ->assertOk()->assertJsonPath('data.eligible', true);
        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->get('/management/post-exam-reports?status=disetujui')->assertOk()->assertSee('Batalkan Persetujuan / Minta Revisi');

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->post('/management/post-exam-reports/'.$report->id.'/revoke-approval', ['review_note' => 'Halaman pengesahan belum ditandatangani.'])
            ->assertForbidden();
        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->post('/management/post-exam-reports/'.$report->id.'/revoke-approval', ['review_note' => 'Pendek.'])
            ->assertSessionHasErrors('review_note');

        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->post('/management/post-exam-reports/'.$report->id.'/revoke-approval', ['review_note' => 'Halaman pengesahan belum ditandatangani.'])
            ->assertRedirect();

        $report->refresh();
        $this->assertSame(KpPostExamReport::STATUS_REVISION, $report->status);
        $this->assertNull($report->approved_at);
        $this->assertSame('https://drive.google.com/example-post-exam-report', $report->document_url);
        $this->assertTrue($report->canBeEditedByStudent());
        $this->assertDatabaseHas('kp_post_exam_report_logs', [
            'kp_post_exam_report_id' => $report->id,
            'user_id' => $this->koordinator->id,
            'action' => 'approval_revoked',
            'from_status' => KpPostExamReport::STATUS_APPROVED,
            'to_status' => KpPostExamReport::STATUS_REVISION,
        ]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/nilai')->assertOk()->assertDontSee('Nilai Akhir KP');
        $this->withToken('shared-test-token')
            ->getJson('/api/internal/v1/ta-eligibility/'.$this->student->nim)
            ->assertOk()
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.post_exam_report_status', KpPostExamReport::STATUS_REVISION);
        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->post('/management/post-exam-reports/'.$report->id.'/revoke-approval', ['review_note' => 'Persetujuan sudah dibatalkan sebelumnya.'])
            ->assertSessionHasErrors('review_note');

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->post('/mahasiswa/laporan-akhir/dokumen-pascasidang', [
                'document_url' => 'https://drive.google.com/file/d/revised-post-exam-report/view',
            ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('kp_post_exam_reports', [
            'id' => $report->id,
            'status' => KpPostExamReport::STATUS_WAITING,
            'version' => 2,
        ]);
    }

    public function test_student_submits_post_exam_report_as_google_drive_file_link(): void
    {
        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->get('/mahasiswa/laporan-akhir')
            ->assertOk()
            ->assertSee('href="#dokumen-pascasidang"', false)
            ->assertSee('Dokumen Final Pascasidang')
            ->assertSee('Link laporan sebelum sidang terkunci');

        $this->assignment->postExamReport->update([
            'status' => KpPostExamReport::STATUS_REVISION,
            'approved_at' => null,
        ]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->post('/mahasiswa/laporan-akhir/dokumen-pascasidang', [
                'document_url' => ' drive.google.com/file/d/final-post-exam-report/view ',
                'document_label' => 'Laporan final pascasidang',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('kp_post_exam_reports', [
            'kp_assignment_id' => $this->assignment->id,
            'status' => KpPostExamReport::STATUS_WAITING,
            'document_url' => 'https://drive.google.com/file/d/final-post-exam-report/view',
            'document_label' => '2441624820199_USER_VISIBILITY_LAPORAN_FINAL_PASCASIDANG_KP_KP_TA_2026_2027.pdf',
            'file_path' => null,
        ]);
    }

    public function test_post_exam_report_rejects_folder_and_non_google_links(): void
    {
        $this->assignment->postExamReport->update([
            'status' => KpPostExamReport::STATUS_REVISION,
            'approved_at' => null,
        ]);

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->from('/mahasiswa/laporan-akhir')
            ->post('/mahasiswa/laporan-akhir/dokumen-pascasidang', [
                'document_url' => config('kp_final_report.post_exam_drive_folder_url'),
            ])
            ->assertRedirect('/mahasiswa/laporan-akhir')
            ->assertSessionHasErrors('document_url');

        $this->actingAs($this->mahasiswa)->withSession(['active_role' => 'mahasiswa'])
            ->from('/mahasiswa/laporan-akhir')
            ->post('/mahasiswa/laporan-akhir/dokumen-pascasidang', [
                'document_url' => 'https://example.com/laporan-final.pdf',
            ])
            ->assertRedirect('/mahasiswa/laporan-akhir')
            ->assertSessionHasErrors('document_url');
    }

    public function test_koordinator_can_update_period_visibility_and_student_override(): void
    {
        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->patch('/management/scores/periods/'.$this->period->id.'/visibility', [
                'score_visible_to_students' => '1',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('kp_periods', [
            'id' => $this->period->id,
            'score_visible_to_students' => true,
        ]);

        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->patch('/management/scores/'.$this->assignment->id.'/visibility-override', [
                'visibility_override' => 'deny',
                'visibility_note' => 'Tahan sampai revisi selesai.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('kp_score_visibility_overrides', [
            'kp_period_id' => $this->period->id,
            'student_id' => $this->student->id,
            'can_view' => false,
        ]);

        $this->actingAs($this->koordinator)->withSession(['active_role' => 'koordinator_kp'])
            ->patch('/management/scores/'.$this->assignment->id.'/visibility-override', [
                'visibility_override' => 'inherit',
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('kp_score_visibility_overrides', [
            'kp_period_id' => $this->period->id,
            'student_id' => $this->student->id,
        ]);
    }

    private function makeUser(string $email, array $roles): User
    {
        $user = User::create([
            'name' => 'User Visibility',
            'email' => $email,
            'password' => Hash::make('password'),
            'status' => 'active',
        ]);
        $user->roles()->sync(Role::whereIn('name', $roles)->pluck('id'));

        return $user;
    }
}
