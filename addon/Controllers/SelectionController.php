<?php

namespace Addon\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\View\View;
use App\Core\Http\RedirectResponse;
use App\Services\SessionService;

use Addon\Models\RegistrationModel;
use Addon\Models\StudyProgramModel;
use Addon\Models\SelectionResultModel;

class SelectionController
{
    public function __construct(
        private SessionService $session,
        private RegistrationModel $registrations,
        private StudyProgramModel $studyPrograms,
        private SelectionResultModel $selectionResults
    ) {}

    public function listCandidates(Request $request, Response $response): View|RedirectResponse
    {
        if (!has_permission('manage_selection')) {
            return $response->redirect('/dashboard?error=Anda+tidak+memiliki+hak+akses+ke+halaman+ini.');
        }

        $db = $this->registrations->getDb();

        $stmtWaves = $db->prepare("SELECT id, exam_stages, name, is_active FROM waves ORDER BY id ASC");
        $stmtWaves->execute();
        $waves = $stmtWaves->fetchAll() ?: [];
        $stmtWaves->closeCursor();

        $waveId = $request->input('wave_id');
        if ($waveId === null || $waveId === '') {
            // Default filter ke gelombang pertama jika ada
            $waveIdFilter = !empty($waves) ? (int)$waves[0]['id'] : null;
        } else if ($waveId === 'all') {
            $waveIdFilter = null;
        } else {
            $waveIdFilter = (int)$waveId;
        }

        $page = (int) ($request->input('page') ?: 1);
        if ($page < 1) $page = 1;
        $limit = 10;
        $offset = ($page - 1) * $limit;

        $params = [];
        $whereSql = " WHERE r.status != 'Draft' ";
        if ($waveIdFilter !== null) {
            $whereSql .= " AND r.wave_id = :wave_id ";
            $params['wave_id'] = $waveIdFilter;
        }

        $stmtCount = $db->prepare("
            SELECT COUNT(*) as count 
            FROM registrations r
            JOIN users u ON r.user_id = u.id
            $whereSql
        ");
        $stmtCount->execute($params);
        $totalCount = (int) ($stmtCount->fetch()['count'] ?? 0);
        $stmtCount->closeCursor();

        $totalPages = (int) ceil($totalCount / $limit);
        if ($totalPages < 1) $totalPages = 1;
        if ($page > $totalPages) {
            $page = $totalPages;
            $offset = ($page - 1) * $limit;
        }

        $stmt = $db->prepare("
            SELECT r.*, u.email, w.name as wave_name,
                   rp.program1_id, rp.program2_id, rp.program3_id,
                   sp1.name as program1_name, sp2.name as program2_name, sp3.name as program3_name,
                   sr.test_score, sr.interview_score, sr.interview_notes, 
                   sr.status as selection_status, sr.passed_program_id, sr.notes as selection_notes,
                   sr.is_published
            FROM registrations r
            JOIN users u ON r.user_id = u.id
            LEFT JOIN registration_programs rp ON r.id = rp.registration_id
            LEFT JOIN study_programs sp1 ON rp.program1_id = sp1.id
            LEFT JOIN study_programs sp2 ON rp.program2_id = sp2.id
            LEFT JOIN study_programs sp3 ON rp.program3_id = sp3.id
            LEFT JOIN selection_results sr ON r.id = sr.registration_id
            LEFT JOIN waves w ON r.wave_id = w.id
            $whereSql
            ORDER BY r.updated_at DESC
            LIMIT " . $limit . " OFFSET " . $offset . "
        ");
        $stmt->execute($params);
        $candidates = $stmt->fetchAll() ?: [];
        $stmt->closeCursor();

        $programs = $this->studyPrograms->all();

        $wavesMap = [];
        foreach ($waves as $w) {
            $wavesMap[$w['id']] = json_decode($w['exam_stages'] ?? '[]', true) ?: [];
        }

        $candidateIds = array_column($candidates, 'id');
        $examResultsMap = [];
        $docsByReg = [];
        if (!empty($candidateIds)) {
            $placeholders = implode(',', array_fill(0, count($candidateIds), '?'));
            $stmt = $db->prepare("SELECT * FROM registration_exam_results WHERE registration_id IN ($placeholders)");
            $stmt->execute($candidateIds);
            foreach ($stmt->fetchAll() as $r) {
                $examResultsMap[$r['registration_id']][$r['stage_index']] = $r['status'];
            }

            $stmtDocs = $db->prepare("SELECT registration_id, document_type_id, study_program_id, status FROM registration_documents WHERE registration_id IN ($placeholders)");
            $stmtDocs->execute($candidateIds);
            foreach ($stmtDocs->fetchAll() as $d) {
                $key = (int)$d['document_type_id'] . '_' . ($d['study_program_id'] ?? 'global');
                $docsByReg[$d['registration_id']][$key] = $d['status'];
            }
        }

        $wspMap = [];
        $waveIds = array_values(array_unique(array_filter(array_column($candidates, 'wave_id'))));
        if (!empty($waveIds)) {
            $wavePlaceholders = implode(',', array_fill(0, count($waveIds), '?'));
            $stmtWsp = $db->prepare("SELECT wave_id, study_program_id, required_documents FROM wave_study_programs WHERE wave_id IN ($wavePlaceholders)");
            $stmtWsp->execute($waveIds);
            foreach ($stmtWsp->fetchAll() as $wsp) {
                $wspMap[$wsp['wave_id']][$wsp['study_program_id']] = json_decode($wsp['required_documents'] ?? '[]', true) ?: [];
            }
        }

        $examSummaryMap = [];
        $docSummaryMap = [];
        foreach ($candidates as $c) {
            $cid = (int)$c['id'];
            $wid = $c['wave_id'];
            $stages = $wavesMap[$wid] ?? [];
            $totalStages = count($stages);
            $passedStages = 0;
            $failedStages = 0;
            foreach ($stages as $stg) {
                $sNum = $stg['stage_number'] ?? null;
                $sStatus = $sNum !== null ? ($examResultsMap[$cid][$sNum] ?? 'Pending') : 'Pending';
                if ($sStatus === 'Lulus') {
                    $passedStages++;
                } elseif ($sStatus === 'Tidak Lulus') {
                    $failedStages++;
                }
            }
            $examSummaryMap[$cid] = [
                'total' => $totalStages,
                'passed' => $passedStages,
                'failed' => $failedStages,
                'all_passed' => ($totalStages === 0 || $passedStages >= $totalStages)
            ];

            $prodiIds = array_unique(array_filter([
                !empty($c['program1_id']) ? (int)$c['program1_id'] : null,
                !empty($c['program2_id']) ? (int)$c['program2_id'] : null,
                !empty($c['program3_id']) ? (int)$c['program3_id'] : null
            ]));
            $reqDocKeys = [];
            foreach ($prodiIds as $pid) {
                foreach ($wspMap[$wid][$pid] ?? [] as $rd) {
                    if (isset($rd['document_type_id'])) {
                        $reqDocKeys[] = (int)$rd['document_type_id'] . '_global';
                    }
                }
            }
            $reqDocKeys = array_unique($reqDocKeys);
            $reqCount = count($reqDocKeys);
            $uploadedCount = 0;
            $approvedCount = 0;
            $rejectedCount = 0;
            foreach ($reqDocKeys as $dk) {
                $docStatus = $docsByReg[$cid][$dk] ?? null;
                if ($docStatus !== null) {
                    $uploadedCount++;
                    if ($docStatus === 'Approved') {
                        $approvedCount++;
                    } elseif ($docStatus === 'Rejected') {
                        $rejectedCount++;
                    }
                }
            }
            $docSummaryMap[$cid] = [
                'required' => $reqCount,
                'uploaded' => $uploadedCount,
                'approved' => $approvedCount,
                'rejected' => $rejectedCount,
                'all_approved' => ($reqCount === 0 || $approvedCount >= $reqCount)
            ];
        }

        return $response->renderPage([
            'candidates' => $candidates,
            'programs' => $programs,
            'waves' => $waves,
            'selectedWaveId' => $waveIdFilter,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'totalCount' => $totalCount,
            'limit' => $limit,
            'waves_map' => $wavesMap,
            'exam_results_map' => $examResultsMap,
            'exam_summary_map' => $examSummaryMap,
            'doc_summary_map' => $docSummaryMap
        ], [
            'path' => '/admin/selection',
            'meta' => ['title' => 'Penilaian & Kelulusan PMB | ' . env('APP_NAME')]
        ]);
    }

    private function areAllExamStagesPassed(int $regId): bool
    {
        $registration = $this->registrations->find($regId);
        if (!$registration || empty($registration['wave_id'])) {
            return false;
        }

        $db = $this->registrations->getDb();
        $stmtWave = $db->prepare("SELECT exam_stages FROM waves WHERE id = :id LIMIT 1");
        $stmtWave->execute(['id' => $registration['wave_id']]);
        $wave = $stmtWave->fetch();
        $stages = json_decode($wave['exam_stages'] ?? '[]', true) ?: [];
        if (empty($stages)) {
            return false;
        }

        $stmtExam = $db->prepare("SELECT stage_index, status FROM registration_exam_results WHERE registration_id = :reg_id");
        $stmtExam->execute(['reg_id' => $regId]);
        $statusMap = [];
        foreach ($stmtExam->fetchAll() as $er) {
            $statusMap[$er['stage_index']] = $er['status'];
        }

        foreach ($stages as $stg) {
            $stageNum = $stg['stage_number'] ?? null;
            if ($stageNum === null || ($statusMap[$stageNum] ?? 'Pending') !== 'Lulus') {
                return false;
            }
        }
        return true;
    }

    private function notifyExamPassedForDocumentUpload(int $regId): void
    {
        $registration = $this->registrations->find($regId);
        if (!$registration) {
            return;
        }
        $userId = $registration['user_id'];
        $title = 'Lolos Tahap Ujian Seleksi';
        $message = 'Selamat! Anda dinyatakan lolos seluruh tahapan ujian seleksi. Silakan unggah berkas persyaratan Anda sebagai bahan pertimbangan penerimaan mahasiswa baru.';
        send_system_notification($userId, $title, $message, 'success');
        send_email_notification($userId, $registration['email'], $title, $message);
    }

    public function saveScoresAndStatus(Request $request, Response $response): RedirectResponse
    {
        if (!has_permission('manage_selection')) {
            return $response->redirect('/dashboard?error=Anda+tidak+memiliki+hak+akses+ke+halaman+ini.');
        }

        $regId = (int) $request->input('registration_id');
        $status = $request->input('status');
        $passedProgramId = $request->input('passed_program_id') !== '' ? (int) $request->input('passed_program_id') : null;
        $notes = $request->input('notes') ?: null;
        $stages = $request->input('stages');

        if (!$regId || !in_array($status, ['Pending', 'Lulus', 'Cadangan', 'Tidak Lulus'], true)) {
            return $response->redirect('/admin/selection?error=Masukan+penilaian+tidak+valid');
        }

        if (in_array($status, ['Lulus', 'Cadangan'], true) && !$passedProgramId) {
            return $response->redirect('/admin/selection?error=Program+Studi+Penerimaan+wajib+dipilih+jika+status+Lulus+atau+Cadangan');
        }

        $existing = $this->selectionResults->findByRegistrationId($regId);

        $data = [
            'registration_id' => $regId,
            'test_score' => null,
            'interview_score' => null,
            'interview_notes' => null,
            'status' => $status,
            'passed_program_id' => $passedProgramId,
            'notes' => $notes
        ];

        if ($existing) {
            $this->selectionResults->updateById($existing['id'], $data);
        } else {
            $this->selectionResults->insert($data);
        }

        $db = $this->registrations->getDb();
        if (is_array($stages)) {
            $wasAllPassed = $this->areAllExamStagesPassed($regId);
            foreach ($stages as $stageIndex => $stageStatus) {
                if (in_array($stageStatus, ['Lulus', 'Tidak Lulus', 'Pending'], true)) {
                    $stmt = $db->prepare("SELECT * FROM registration_exam_results WHERE registration_id = :reg_id AND stage_index = :stage_index LIMIT 1");
                    $stmt->execute([
                        'reg_id' => $regId,
                        'stage_index' => $stageIndex
                    ]);
                    $existingStage = $stmt->fetch();
                    if ($existingStage) {
                        $stmt = $db->prepare("UPDATE registration_exam_results SET status = :status, updated_at = :now WHERE id = :id");
                        $stmt->execute([
                            'status' => $stageStatus,
                            'now' => date('Y-m-d H:i:s'),
                            'id' => $existingStage['id']
                        ]);
                    } else {
                        $stmt = $db->prepare("INSERT INTO registration_exam_results (registration_id, stage_index, study_program_id, status, created_at, updated_at) VALUES (:reg_id, :stage_index, NULL, :status, :created_at, :updated_at)");
                        $stmt->execute([
                            'reg_id' => $regId,
                            'stage_index' => $stageIndex,
                            'status' => $stageStatus,
                            'created_at' => date('Y-m-d H:i:s'),
                            'updated_at' => date('Y-m-d H:i:s')
                        ]);
                    }
                }
            }
            if (!$wasAllPassed && $this->areAllExamStagesPassed($regId)) {
                $this->notifyExamPassedForDocumentUpload($regId);
            }
        }

        $targetWaveId = $request->input('wave_id');
        $waveParam = ($targetWaveId !== null && $targetWaveId !== '') ? '&wave_id=' . urlencode((string)$targetWaveId) : '';

        return $response->redirect('/admin/selection?success=Data+penilaian+dan+kelulusan+berhasil+disimpan' . $waveParam);
    }

    public function saveExamStages(Request $request, Response $response): RedirectResponse
    {
        if (!has_permission('manage_selection')) {
            return $response->redirect('/dashboard?error=Anda+tidak+memiliki+hak+akses+ke+halaman+ini.');
        }

        $regId = (int) $request->input('registration_id');
        $stages = $request->input('stages');

        if (!$regId) {
            return $response->redirect('/admin/selection?error=Pendaftar+tidak+valid');
        }

        $db = $this->registrations->getDb();

        if (is_array($stages)) {
            $wasAllPassed = $this->areAllExamStagesPassed($regId);
            foreach ($stages as $stageIndex => $stageStatus) {
                if (in_array($stageStatus, ['Lulus', 'Tidak Lulus', 'Pending'], true)) {
                    $stmt = $db->prepare("SELECT * FROM registration_exam_results WHERE registration_id = :reg_id AND stage_index = :stage_index LIMIT 1");
                    $stmt->execute([
                        'reg_id' => $regId,
                        'stage_index' => $stageIndex
                    ]);
                    $existingStage = $stmt->fetch();
                    if ($existingStage) {
                        $stmt = $db->prepare("UPDATE registration_exam_results SET status = :status, updated_at = :now WHERE id = :id");
                        $stmt->execute([
                            'status' => $stageStatus,
                            'now' => date('Y-m-d H:i:s'),
                            'id' => $existingStage['id']
                        ]);
                    } else {
                        $stmt = $db->prepare("INSERT INTO registration_exam_results (registration_id, stage_index, study_program_id, status, created_at, updated_at) VALUES (:reg_id, :stage_index, NULL, :status, :created_at, :updated_at)");
                        $stmt->execute([
                            'reg_id' => $regId,
                            'stage_index' => $stageIndex,
                            'status' => $stageStatus,
                            'created_at' => date('Y-m-d H:i:s'),
                            'updated_at' => date('Y-m-d H:i:s')
                        ]);
                    }
                }
            }
            if (!$wasAllPassed && $this->areAllExamStagesPassed($regId)) {
                $this->notifyExamPassedForDocumentUpload($regId);
            }
        }

        $targetWaveId = $request->input('wave_id');
        $waveParam = ($targetWaveId !== null && $targetWaveId !== '') ? '&wave_id=' . urlencode((string)$targetWaveId) : '';

        return $response->redirect('/admin/selection?success=Penilaian+tahapan+ujian+berhasil+disimpan' . $waveParam);
    }

    public function publishStatus(Request $request, Response $response): RedirectResponse
    {
        if (!has_permission('manage_selection')) {
            return $response->redirect('/dashboard?error=Anda+tidak+memiliki+hak+akses+ke+halaman+ini.');
        }

        $regId = (int) $request->input('registration_id');
        $isPublished = (int) $request->input('is_published');
        $targetWaveId = $request->input('wave_id');
        $waveParam = ($targetWaveId !== null && $targetWaveId !== '') ? '&wave_id=' . urlencode((string)$targetWaveId) : '';

        if (!$regId) {
            return $response->redirect('/admin/selection?error=Pendaftar+tidak+valid' . $waveParam);
        }

        $existing = $this->selectionResults->findByRegistrationId($regId);
        if (!$existing) {
            $this->selectionResults->insert([
                'registration_id' => $regId,
                'status' => 'Pending',
                'is_published' => $isPublished
            ]);
        } else {
            $this->selectionResults->updateById($existing['id'], [
                'is_published' => $isPublished
            ]);
        }

        if ($isPublished === 1) {
            $registration = $this->registrations->find($regId);
            $selResult = $this->selectionResults->findByRegistrationId($regId);
            if ($registration && $selResult && $selResult['status'] !== 'Pending') {
                $userId = $registration['user_id'];
                $statusText = $selResult['status'];
                if ($statusText === 'Lulus') {
                    send_system_notification($userId, 'Selamat! Anda Dinyatakan Lolos Seleksi', 'Selamat! Anda dinyatakan Lulus Seleksi Utama Penerimaan Mahasiswa Baru Kampus Mandiri Kencana. Harap segera lakukan pendaftaran ulang.', 'success');
                    send_email_notification($userId, $registration['email'], 'Selamat! Anda Dinyatakan Lolos Seleksi PMB', 'Selamat! Anda dinyatakan Lulus Seleksi Utama Penerimaan Mahasiswa Baru Kampus Mandiri Kencana. Silakan login ke dashboard untuk mencetak Surat Kelulusan dan melakukan pendaftaran ulang.');
                } elseif ($statusText === 'Tidak Lulus') {
                    send_system_notification($userId, 'Hasil Seleksi PMB', 'Mohon maaf, Anda dinyatakan belum berhasil lolos seleksi penerimaan mahasiswa baru Kampus Mandiri Kencana tahun ini.', 'danger');
                    send_email_notification($userId, $registration['email'], 'Hasil Seleksi PMB', 'Mohon maaf, Anda dinyatakan belum berhasil lolos seleksi penerimaan mahasiswa baru Kampus Mandiri Kencana tahun ini. Terima kasih atas partisipasi Anda.');
                } elseif ($statusText === 'Cadangan') {
                    send_system_notification($userId, 'Hasil Seleksi PMB: Status Cadangan', 'Anda dinyatakan masuk ke dalam daftar Cadangan seleksi penerimaan mahasiswa baru Kampus Mandiri Kencana.', 'warning');
                    send_email_notification($userId, $registration['email'], 'Hasil Seleksi PMB: Status Cadangan', 'Anda dinyatakan masuk ke dalam daftar Cadangan seleksi penerimaan mahasiswa baru Kampus Mandiri Kencana. Harap pantau dashboard untuk pembaruan kuota.');
                }
            }
        }

        $msg = $isPublished === 1 ? 'diterbitkan' : 'ditarik';
        return $response->redirect('/admin/selection?success=Status+kelulusan+berhasil+' . $msg . $waveParam);
    }

    public function publishAll(Request $request, Response $response): RedirectResponse
    {
        if (!has_permission('manage_selection')) {
            return $response->redirect('/dashboard?error=Anda+tidak+memiliki+hak+akses+ke+halaman+ini.');
        }

        $isPublished = (int) $request->input('is_published');
        $targetWaveId = $request->input('wave_id');

        $db = $this->selectionResults->getDb();

        if ($targetWaveId !== null && $targetWaveId !== '' && $targetWaveId !== 'all') {
            $waveId = (int)$targetWaveId;
        } else {
            // Ambil gelombang yang sedang aktif (is_active = 1) atau gelombang pertama jika tidak ada yang aktif
            $stmtWave = $db->prepare("SELECT id FROM waves WHERE is_active = 1 ORDER BY id ASC LIMIT 1");
            $stmtWave->execute();
            $activeWave = $stmtWave->fetch();
            $stmtWave->closeCursor();

            if ($activeWave) {
                $waveId = (int)$activeWave['id'];
            } else {
                $stmtFirst = $db->prepare("SELECT id FROM waves ORDER BY id ASC LIMIT 1");
                $stmtFirst->execute();
                $firstWave = $stmtFirst->fetch();
                $stmtFirst->closeCursor();
                $waveId = $firstWave ? (int)$firstWave['id'] : null;
            }
        }

        if ($waveId) {
            $stmt = $db->prepare("
                UPDATE selection_results sr
                JOIN registrations r ON sr.registration_id = r.id
                SET sr.is_published = :is_pub
                WHERE r.wave_id = :wave_id
            ");
            $stmt->execute([
                'is_pub' => $isPublished,
                'wave_id' => $waveId
            ]);
        } else {
            $stmt = $db->prepare("UPDATE selection_results SET is_published = :is_pub");
            $stmt->execute(['is_pub' => $isPublished]);
        }

        if ($isPublished === 1) {
            $regSql = "
                SELECT r.id FROM registrations r
                WHERE r.status != 'Draft' 
                AND r.id NOT IN (SELECT registration_id FROM selection_results)
            ";
            $regParams = [];
            if ($waveId) {
                $regSql .= " AND r.wave_id = :wave_id ";
                $regParams['wave_id'] = $waveId;
            }
            $stmtRegs = $db->prepare($regSql);
            $stmtRegs->execute($regParams);
            $unscored = $stmtRegs->fetchAll();
            foreach ($unscored as $u) {
                $this->selectionResults->insert([
                    'registration_id' => $u['id'],
                    'status' => 'Pending',
                    'is_published' => 1
                ]);
            }

            $announceSql = "
                SELECT sr.*, r.full_name, r.email, r.user_id 
                FROM selection_results sr
                JOIN registrations r ON sr.registration_id = r.id
                WHERE sr.status != 'Pending'
            ";
            $announceParams = [];
            if ($waveId) {
                $announceSql .= " AND r.wave_id = :wave_id ";
                $announceParams['wave_id'] = $waveId;
            }
            $stmtAnnounce = $db->prepare($announceSql);
            $stmtAnnounce->execute($announceParams);
            $results = $stmtAnnounce->fetchAll();
            foreach ($results as $res) {
                $userId = $res['user_id'];
                $statusText = $res['status'];
                if ($statusText === 'Lulus') {
                    send_system_notification($userId, 'Selamat! Anda Dinyatakan Lolos Seleksi', 'Selamat! Anda dinyatakan Lulus Seleksi Utama Penerimaan Mahasiswa Baru Kampus Mandiri Kencana. Harap segera lakukan pendaftaran ulang.', 'success');
                    send_email_notification($userId, $res['email'], 'Selamat! Anda Dinyatakan Lolos Seleksi PMB', 'Selamat! Anda dinyatakan Lulus Seleksi Utama Penerimaan Mahasiswa Baru Kampus Mandiri Kencana. Silakan login ke dashboard untuk mencetak Surat Kelulusan dan melakukan pendaftaran ulang.');
                } elseif ($statusText === 'Tidak Lulus') {
                    send_system_notification($userId, 'Hasil Seleksi PMB', 'Mohon maaf, Anda dinyatakan belum berhasil lolos seleksi penerimaan mahasiswa baru Kampus Mandiri Kencana tahun ini.', 'danger');
                    send_email_notification($userId, $res['email'], 'Hasil Seleksi PMB', 'Mohon maaf, Anda dinyatakan belum berhasil lolos seleksi penerimaan mahasiswa baru Kampus Mandiri Kencana tahun ini. Terima kasih atas partisipasi Anda.');
                } elseif ($statusText === 'Cadangan') {
                    send_system_notification($userId, 'Hasil Seleksi PMB: Status Cadangan', 'Anda dinyatakan masuk ke dalam daftar Cadangan seleksi penerimaan mahasiswa baru Kampus Mandiri Kencana.', 'warning');
                    send_email_notification($userId, $res['email'], 'Hasil Seleksi PMB: Status Cadangan', 'Anda dinyatakan masuk ke dalam daftar Cadangan seleksi penerimaan mahasiswa baru Kampus Mandiri Kencana. Harap pantau dashboard untuk pembaruan kuota.');
                }
            }
        }

        $msg = $isPublished === 1 ? 'diterbitkan' : 'ditarik';
        $redirectUrl = '/admin/selection?success=Pengumuman+seleksi+gelombang+aktif+berhasil+' . $msg;
        if ($waveId) {
            $redirectUrl .= '&wave_id=' . $waveId;
        }
        return $response->redirect($redirectUrl);
    }
}
