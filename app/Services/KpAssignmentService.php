<?php

namespace App\Services;

use App\Models\FieldSupervisor;
use App\Models\KpAssignment;
use App\Models\KpPlaceFieldSupervisor;
use App\Models\KpPlaceSelection;
use App\Models\KpPlaceQuota;
use App\Models\KpWaitingList;
use App\Models\Lecturer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KpAssignmentService
{
    public function __construct(private readonly KpIntegrationOutboxService $outbox, private readonly KpPlaceSelectionService $selectionService) {}

    public function correctPlace(User $actor, KpAssignment $assignment, KpPlaceQuota $quota, FieldSupervisor $fieldSupervisor, string $reason): KpAssignment
    {
        return DB::transaction(function () use ($actor, $assignment, $quota, $fieldSupervisor, $reason) {
            $assignment = KpAssignment::query()->with(['place', 'selection'])->lockForUpdate()->findOrFail($assignment->id);
            if (! in_array($assignment->status, ['aktif', 'berjalan', 'menunggu_pembimbing'], true)) {
                throw ValidationException::withMessages(['assignment' => 'Hanya penempatan aktif yang dapat dikoreksi.']);
            }
            if (! $assignment->selection || $assignment->selection->status !== 'aktif' || $assignment->selection->kp_place_id !== $assignment->kp_place_id) {
                throw ValidationException::withMessages(['assignment' => 'Pilihan tempat aktif tidak sesuai dengan penempatan. Hubungi admin sebelum koreksi.']);
            }
            if ($assignment->examRequest()->exists() || $assignment->exam()->exists() || $assignment->scores()->exists() || $assignment->finalScore()->exists()) {
                throw ValidationException::withMessages(['assignment' => 'Sidang atau nilai sudah tercatat. Koreksi tempat memerlukan penanganan dokumen sidang oleh admin.']);
            }
            if ($quota->kp_place_id === $assignment->kp_place_id) {
                throw ValidationException::withMessages(['kp_place_quota_id' => 'Pilih tempat KP yang berbeda.']);
            }
            $this->ensureFieldSupervisor($fieldSupervisor);

            $oldPlace = $assignment->place;
            $oldField = $assignment->field_supervisor_id;
            $oldStatus = $assignment->status;
            $quota->load('place');
            $note = 'Koreksi tempat KP dari '.$oldPlace->name.' (ID '.$oldPlace->id.') ke '.$quota->place->name.' (ID '.$quota->kp_place_id.'). Alasan: '.$reason;
            $newSelection = $this->selectionService->moveSelection($actor, $assignment->selection, $quota, $note, forAssignmentCorrection: true);
            $assignment->update([
                'kp_place_selection_id' => $newSelection->id,
                'kp_place_id' => $newSelection->kp_place_id,
                'field_supervisor_id' => $fieldSupervisor->id,
                'status' => $assignment->status === 'menunggu_pembimbing' && $assignment->internal_supervisor_id ? 'aktif' : $assignment->status,
            ]);
            $this->syncPlaceFieldSupervisor($assignment, $fieldSupervisor, $actor);
            $this->logAssignment($actor, $assignment, 'assignment_place_corrected', $oldStatus, $assignment->status, $assignment->internal_supervisor_id, $assignment->internal_supervisor_id, $oldField, $fieldSupervisor->id, $note);

            return $assignment->fresh();
        });
    }

    public function restoreAtPlace(User $actor, KpAssignment $assignment, KpPlaceQuota $quota, Lecturer $lecturer, FieldSupervisor $fieldSupervisor, string $reason): KpAssignment
    {
        return DB::transaction(function () use ($actor, $assignment, $quota, $lecturer, $fieldSupervisor, $reason) {
            $assignment = KpAssignment::query()->with(['place', 'selection', 'registration'])->lockForUpdate()->findOrFail($assignment->id);
            if ($assignment->status !== 'dibatalkan') {
                throw ValidationException::withMessages(['assignment' => 'Hanya penempatan yang dibatalkan yang dapat dipulihkan.']);
            }
            if (! $assignment->registration || $assignment->registration->kp_period_id !== $assignment->kp_period_id || $assignment->registration->student_id !== $assignment->student_id) {
                throw ValidationException::withMessages(['assignment' => 'Pendaftaran asal tidak cocok dengan penempatan. Hubungi admin.']);
            }
            if ($assignment->examRequest()->exists() || $assignment->exam()->exists() || $assignment->scores()->exists() || $assignment->finalScore()->exists()) {
                throw ValidationException::withMessages(['assignment' => 'Sidang atau nilai sudah tercatat. Pemulihan memerlukan pemeriksaan admin.']);
            }
            if ($assignment->selection && $assignment->selection->status === 'aktif') {
                throw ValidationException::withMessages(['assignment' => 'Pilihan lama masih aktif. Hubungi admin sebelum pemulihan.']);
            }
            if (KpAssignment::query()->where('kp_period_id', $assignment->kp_period_id)->where('student_id', $assignment->student_id)->where('id', '!=', $assignment->id)->where('status', '!=', 'dibatalkan')->exists()
                || KpPlaceSelection::query()->where('kp_period_id', $assignment->kp_period_id)->where('student_id', $assignment->student_id)->where('status', 'aktif')->exists()) {
                throw ValidationException::withMessages(['assignment' => 'Mahasiswa sudah memiliki penempatan atau pilihan tempat aktif pada periode ini.']);
            }
            if ($quota->kp_place_id === $assignment->kp_place_id) {
                throw ValidationException::withMessages(['kp_place_quota_id' => 'Pilih tempat KP baru yang berbeda dari penempatan yang dibatalkan.']);
            }
            $this->ensureInternalSupervisor($lecturer);
            $this->ensureFieldSupervisor($fieldSupervisor);

            $quota = KpPlaceQuota::query()->with('place')->lockForUpdate()->findOrFail($quota->id);
            if ($quota->kp_period_id !== $assignment->kp_period_id || ! $quota->is_open) {
                throw ValidationException::withMessages(['kp_place_quota_id' => 'Kuota tujuan harus terbuka pada periode yang sama.']);
            }
            if ($quota->remainingQuota() <= 0) {
                throw ValidationException::withMessages(['kp_place_quota_id' => 'Kuota tujuan sudah penuh.']);
            }

            $oldPlace = $assignment->place;
            $oldSelection = $assignment->selection;
            $note = 'Pemulihan penempatan salah dari '.$oldPlace->name.' (ID '.$oldPlace->id.') ke '.$quota->place->name.' (ID '.$quota->kp_place_id.'). Alasan: '.$reason;
            $selection = KpPlaceSelection::create([
                'kp_period_id' => $assignment->kp_period_id,
                'kp_registration_id' => $assignment->kp_registration_id,
                'student_id' => $assignment->student_id,
                'kp_place_id' => $quota->kp_place_id,
                'kp_place_quota_id' => $quota->id,
                'selected_at' => now(),
                'selected_by' => $actor->id,
                'status' => 'aktif',
                'moved_from_selection_id' => $oldSelection?->id,
                'active_key' => $assignment->kp_period_id.'-'.$assignment->student_id,
                'note' => $note,
            ]);

            $lastCancellation = $assignment->logs()->where('action', 'assignment_cancelled')->latest('id')->first();
            $assignment->update([
                'kp_place_selection_id' => $selection->id,
                'kp_place_id' => $quota->kp_place_id,
                'internal_supervisor_id' => $lecturer->id,
                'field_supervisor_id' => $fieldSupervisor->id,
                'status' => $lastCancellation?->old_status === 'berjalan' ? 'berjalan' : 'aktif',
                'active_key' => $assignment->kp_period_id.'-'.$assignment->student_id,
                'note' => $note,
                'integration_revision' => ((int) $assignment->integration_revision) + 1,
            ]);
            $this->syncPlaceFieldSupervisor($assignment, $fieldSupervisor, $actor);
            $this->logAssignment($actor, $assignment, 'assignment_restored_at_correct_place', 'dibatalkan', $assignment->status, $lastCancellation?->old_internal_supervisor_id, $lecturer->id, $lastCancellation?->old_field_supervisor_id, $fieldSupervisor->id, $note);
            $this->selectionService->logSelection($assignment->registration, $quota, $actor, 'selection_restored_for_assignment', 'success', $note, null, null, [
                'from_selection_id' => $oldSelection?->id,
                'to_selection_id' => $selection->id,
                'assignment_id' => $assignment->id,
            ]);
            KpWaitingList::query()->where('kp_period_id', $assignment->kp_period_id)->where('student_id', $assignment->student_id)
                ->update(['status' => 'sudah_memilih', 'resolved_at' => now()]);
            $this->outbox->enqueueSupervisorAssigned($assignment->fresh(['student.user', 'period']), $lecturer);

            return $assignment->fresh();
        });
    }

    public function createFromSelection(User $actor, KpPlaceSelection $selection, ?int $internalSupervisorId = null, ?int $fieldSupervisorId = null, ?string $note = null): KpAssignment
    {
        return DB::transaction(function () use ($actor, $selection, $internalSupervisorId, $fieldSupervisorId, $note) {
            $selection = KpPlaceSelection::query()->with(['registration', 'student', 'place'])->lockForUpdate()->findOrFail($selection->id);

            if ($selection->status !== 'aktif') {
                throw ValidationException::withMessages(['selection' => 'Assignment hanya bisa dibuat dari pilihan tempat yang aktif.']);
            }

            if (KpAssignment::where('kp_period_id', $selection->kp_period_id)->where('student_id', $selection->student_id)->where('status', '!=', 'dibatalkan')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['selection' => 'Mahasiswa sudah memiliki penempatan aktif pada periode ini.']);
            }

            $lecturer = $internalSupervisorId ? Lecturer::findOrFail($internalSupervisorId) : null;
            $fieldSupervisor = $fieldSupervisorId ? FieldSupervisor::findOrFail($fieldSupervisorId) : null;
            if ($lecturer) {
                $this->ensureInternalSupervisor($lecturer);
            }
            if ($fieldSupervisor) {
                $this->ensureFieldSupervisor($fieldSupervisor);
            }

            $status = ($lecturer && $fieldSupervisor) ? 'aktif' : 'menunggu_pembimbing';
            $assignment = KpAssignment::create([
                'kp_period_id' => $selection->kp_period_id,
                'kp_registration_id' => $selection->kp_registration_id,
                'kp_place_selection_id' => $selection->id,
                'student_id' => $selection->student_id,
                'kp_place_id' => $selection->kp_place_id,
                'internal_supervisor_id' => $lecturer?->id,
                'field_supervisor_id' => $fieldSupervisor?->id,
                'status' => $status,
                'assigned_by' => $actor->id,
                'assigned_at' => now(),
                'active_key' => $this->activeKey($selection->kp_period_id, $selection->student_id),
                'note' => $note,
                'integration_revision' => $lecturer ? 1 : 0,
            ]);

            if ($fieldSupervisor) {
                $this->syncPlaceFieldSupervisor($assignment, $fieldSupervisor, $actor);
            }

            $this->logAssignment($actor, $assignment, 'assignment_created', null, $status, null, $lecturer?->id, null, $fieldSupervisor?->id, $note);

            if ($lecturer) {
                $this->outbox->enqueueSupervisorAssigned($assignment->fresh(['student.user', 'period']), $lecturer);
            }

            return $assignment;
        });
    }

    public function assignInternalSupervisor(User $actor, KpAssignment $assignment, Lecturer $lecturer, ?string $note = null): KpAssignment
    {
        $this->ensureInternalSupervisor($lecturer);

        return $this->updateSupervisors($actor, $assignment, $lecturer, $assignment->fieldSupervisor, $note, 'internal_supervisor_assigned');
    }

    public function assignFieldSupervisor(User $actor, KpAssignment $assignment, FieldSupervisor $fieldSupervisor, ?string $note = null): KpAssignment
    {
        $this->ensureFieldSupervisor($fieldSupervisor);

        return $this->updateSupervisors($actor, $assignment, $assignment->internalSupervisor, $fieldSupervisor, $note, 'field_supervisor_assigned');
    }

    public function updateSupervisors(User $actor, KpAssignment $assignment, ?Lecturer $lecturer, ?FieldSupervisor $fieldSupervisor, ?string $note = null, string $action = 'supervisors_updated'): KpAssignment
    {
        return DB::transaction(function () use ($actor, $assignment, $lecturer, $fieldSupervisor, $note, $action) {
            $assignment = KpAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            if ($assignment->status === 'dibatalkan') {
                throw ValidationException::withMessages(['assignment' => 'Penempatan yang dibatalkan tidak bisa diperbarui.']);
            }
            if ($lecturer) {
                $this->ensureInternalSupervisor($lecturer);
            }
            if ($fieldSupervisor) {
                $this->ensureFieldSupervisor($fieldSupervisor);
            }

            $oldStatus = $assignment->status;
            $oldInternal = $assignment->internal_supervisor_id;
            $oldField = $assignment->field_supervisor_id;
            $newStatus = ($lecturer && $fieldSupervisor) ? 'aktif' : 'menunggu_pembimbing';
            $internalChanged = (int) $oldInternal !== (int) ($lecturer?->id ?? 0);

            $assignment->update([
                'internal_supervisor_id' => $lecturer?->id,
                'field_supervisor_id' => $fieldSupervisor?->id,
                'status' => $newStatus,
                'note' => $note ?? $assignment->note,
                'integration_revision' => $internalChanged && $lecturer ? ((int) $assignment->integration_revision) + 1 : $assignment->integration_revision,
            ]);

            if ($fieldSupervisor) {
                $this->syncPlaceFieldSupervisor($assignment, $fieldSupervisor, $actor);
            }

            $this->logAssignment($actor, $assignment, $oldStatus === 'menunggu_pembimbing' && $newStatus === 'aktif' ? 'assignment_activated' : $action, $oldStatus, $newStatus, $oldInternal, $lecturer?->id, $oldField, $fieldSupervisor?->id, $note);

            $assignment = $assignment->fresh(['student.user', 'period']);
            if ($internalChanged && $lecturer) {
                if ($oldInternal) {
                    $oldLecturer = Lecturer::find($oldInternal);
                    if ($oldLecturer) {
                        $this->outbox->enqueueSupervisorChanged($assignment, $oldLecturer, $lecturer, $note);
                    }
                } else {
                    $this->outbox->enqueueSupervisorAssigned($assignment, $lecturer);
                }
            }

            return $assignment;
        });
    }

    public function cancelAssignment(User $actor, KpAssignment $assignment, string $reason): void
    {
        DB::transaction(function () use ($actor, $assignment, $reason) {
            $assignment = KpAssignment::query()->with('selection.registration')->lockForUpdate()->findOrFail($assignment->id);

            if ($assignment->status === 'dibatalkan') {
                throw ValidationException::withMessages(['assignment' => 'Penempatan KP ini sudah dibatalkan.']);
            }

            $oldStatus = $assignment->status;
            $oldInternal = $assignment->internal_supervisor_id;
            $oldField = $assignment->field_supervisor_id;

            $assignment->update([
                'status' => 'dibatalkan',
                'internal_supervisor_id' => null,
                'field_supervisor_id' => null,
                'active_key' => null,
                'note' => $reason,
            ]);

            if ($assignment->selection && $assignment->selection->status === 'aktif') {
                $assignment->selection->update([
                    'status' => 'dibatalkan',
                    'cancelled_by' => $actor->id,
                    'cancelled_at' => now(),
                    'cancellation_reason' => 'Penempatan dibatalkan: '.$reason,
                    'active_key' => null,
                ]);
            }

            $this->logAssignment($actor, $assignment, 'assignment_cancelled', $oldStatus, 'dibatalkan', $oldInternal, null, $oldField, null, $reason);
        });
    }

    public function logAssignment(User $actor, KpAssignment $assignment, string $action, ?string $oldStatus, ?string $newStatus, ?int $oldInternal, ?int $newInternal, ?int $oldField, ?int $newField, ?string $note): void
    {
        $assignment->logs()->create([
            'user_id' => $actor->id,
            'action' => $action,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'old_internal_supervisor_id' => $oldInternal,
            'new_internal_supervisor_id' => $newInternal,
            'old_field_supervisor_id' => $oldField,
            'new_field_supervisor_id' => $newField,
            'note' => $note,
        ]);
    }

    private function ensureInternalSupervisor(Lecturer $lecturer): void
    {
        if (! $lecturer->user?->hasRole('pembimbing_dalam')) {
            throw ValidationException::withMessages(['internal_supervisor_id' => 'Pembimbing dalam harus memiliki role Pembimbing Dalam.']);
        }
    }

    private function ensureFieldSupervisor(FieldSupervisor $fieldSupervisor): void
    {
        if (! $fieldSupervisor->user?->hasRole('pembimbing_lapangan')) {
            throw ValidationException::withMessages(['field_supervisor_id' => 'Pembimbing lapangan harus memiliki role Pembimbing Lapangan.']);
        }

        if ($fieldSupervisor->status !== 'active') {
            throw ValidationException::withMessages(['field_supervisor_id' => 'Pembimbing lapangan harus aktif.']);
        }
    }

    private function syncPlaceFieldSupervisor(KpAssignment $assignment, FieldSupervisor $fieldSupervisor, User $actor): void
    {
        KpPlaceFieldSupervisor::updateOrCreate(
            ['kp_place_id' => $assignment->kp_place_id, 'field_supervisor_id' => $fieldSupervisor->id],
            ['status' => 'aktif', 'created_by' => $actor->id]
        );
    }

    private function activeKey(int $periodId, int $studentId): string
    {
        return $periodId.'-'.$studentId;
    }
}
