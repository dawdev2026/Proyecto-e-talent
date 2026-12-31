<?php
declare(strict_types=1);

final class InterviewController extends Controller
{
    private InterviewProcessModel $interviews;
    private InterviewAiService $ai;
    private InterviewFinalReportPdfService $pdf;
    private InterviewDailyPoolService $dailyPool;
    private ReportDefinitionModel $reports;
    private ReportMarkdownInterpreter $reportInterpreter;
    private ReportDocumentRenderer $reportRenderer;
    private ReportDesignInterpreter $reportDesignInterpreter;

    public function __construct(?Template $view = null, ?InterviewProcessModel $interviews = null, ?InterviewAiService $ai = null, ?InterviewFinalReportPdfService $pdf = null, ?InterviewDailyPoolService $dailyPool = null, ?ReportDefinitionModel $reports = null, ?ReportMarkdownInterpreter $reportInterpreter = null, ?ReportDocumentRenderer $reportRenderer = null)
    {
        parent::__construct($view);
        $this->interviews = $interviews ?: new InterviewProcessModel();
        $this->ai = $ai ?: new InterviewAiService();
        $this->pdf = $pdf ?: new InterviewFinalReportPdfService();
        $this->dailyPool = $dailyPool ?: new InterviewDailyPoolService($this->interviews);
        $this->reports = $reports ?: new ReportDefinitionModel();
        $this->reportInterpreter = $reportInterpreter ?: new ReportMarkdownInterpreter();
        $this->reportRenderer = $reportRenderer ?: new ReportDocumentRenderer();
        $this->reportDesignInterpreter = new ReportDesignInterpreter();
    }

    public function index(): void
    {
        if (!is_company_admin_user()) {
            $this->requireAnyPermission(['manage_interview_processes', 'manage_company_interviews', 'conduct_selection_interviews', 'view_interview_reports']);
        }

        $this->render('interviews/index', [
            'title' => 'Entrevistas seleccion | e-talent',
            'currentPage' => 'interviews',
            'processes' => $this->interviews->all(),
        ]);
    }

    public function form(): void
    {
        require_company_interview_management();

        $id = request_secure_id('interview_process');
        $process = $id ? $this->interviews->find($id) : null;
        if ($id && !$process) {
            platform_error(404, 'Proceso de entrevistas no encontrado.');
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if ($this->saveProcess($id)) {
                return;
            }
        }

        $appointments = $id ? $this->interviews->appointments($id) : [];
        $jobProfile = $id ? ($this->interviews->jobProfile($id) ?: []) : [];
        $selectedCandidates = array_slice(array_map('intval', array_column($appointments, 'candidate_user_id')), 0, 1);
        $existingModeratorBrief = [];
        if ($appointments && (string) ($appointments[0]['moderator_brief_status'] ?? '') === 'ready') {
            $decodedBrief = json_decode((string) ($appointments[0]['moderator_brief_json'] ?? ''), true);
            $existingModeratorBrief = is_array($decodedBrief) ? $decodedBrief : [];
        }
        $candidateTestProcesses = $selectedCandidates ? $this->interviews->assessmentProcessesForCandidate((int) $selectedCandidates[0]) : [];
        $associatedTestProcessId = 0;
        foreach ($appointments as $appointment) {
            if ((int) ($appointment['test_process_id'] ?? 0) > 0) {
                $associatedTestProcessId = (int) $appointment['test_process_id'];
                break;
            }
        }
        $values = $_SERVER['REQUEST_METHOD'] === 'POST'
            ? array_merge($process ?: [], $_POST)
            : array_merge($process ?: [], [
                'name' => '',
                'interview_date' => date('Y-m-d'),
                'starts_at' => '09:00:00',
                'slot_duration_minutes' => 45,
                'break_minutes' => 10,
            'moderator_user_id' => (int) (current_user()['id'] ?? 0),
                'status' => 'draft',
                'test_process_id' => $associatedTestProcessId,
            ]);
        $profileCriteria = $values['evaluation_criteria'] ?? json_decode((string) ($jobProfile['evaluation_criteria_json'] ?? '[]'), true);
        $values['job_profile_title'] = (string) ($values['job_profile_title'] ?? $jobProfile['title'] ?? '');
        $values['job_profile_description'] = (string) ($values['job_profile_description'] ?? $jobProfile['description'] ?? '');
        $values['technical_requirements'] = (string) ($values['technical_requirements'] ?? $jobProfile['technical_requirements'] ?? '');
        $values['behavioral_requirements'] = (string) ($values['behavioral_requirements'] ?? $jobProfile['behavioral_requirements'] ?? '');
        $values['evaluation_criteria'] = is_array($profileCriteria) ? $profileCriteria : [];

        $this->render('interviews/processes/form', [
            'title' => ($id ? 'Editar proceso' : 'Nuevo proceso') . ' | e-talent',
            'currentPage' => 'interviews',
            'id' => $id,
            'values' => $values,
            'moderators' => $this->interviews->moderators(),
            'candidates' => $this->interviews->candidates(),
            'testProcesses' => $candidateTestProcesses,
            'selectedCandidates' => $selectedCandidates,
            'jobProfile' => $jobProfile,
            'processDocuments' => $id ? $this->interviews->processDocuments($id) : [],
            'existingModeratorBrief' => $existingModeratorBrief,
        ]);
    }

    public function show(): void
    {
        if (!is_company_admin_user()) {
            $this->requireAnyPermission(['manage_interview_processes', 'manage_company_interviews', 'conduct_selection_interviews', 'view_interview_reports']);
        }

        $id = request_secure_id('interview_process');
        $process = $this->interviews->find($id);
        if (!$process) {
            platform_error(404, 'Proceso de entrevistas no encontrado.');
        }

        $this->render('interviews/processes/show', [
            'title' => 'Agenda entrevistas | e-talent',
            'currentPage' => 'interviews',
            'process' => $process,
            'appointments' => $this->interviews->appointments($id),
            'moderators' => $this->interviews->moderators(),
            'jobProfile' => $this->interviews->jobProfile($id) ?: [],
            'processDocuments' => $this->interviews->processDocuments($id),
        ]);
    }

    public function delete(): void
    {
        require_company_interview_management();
        verify_csrf();

        $id = request_secure_id('interview_process');
        try {
            $this->interviews->deleteProcess($id);
            flash('success', 'Proceso de entrevistas eliminado correctamente.');
        } catch (Throwable $exception) {
            flash('warning', $exception->getMessage());
        }

        redirect(route_url('interviews'));
    }

    public function appointmentSchedule(): void
    {
        require_company_interview_management();
        verify_csrf();

        $id = request_secure_id('interview_appointment');
        $startAt = trim((string) ($_POST['scheduled_start_at'] ?? ''));
        $endAt = trim((string) ($_POST['scheduled_end_at'] ?? ''));
        $moderatorId = (int) ($_POST['moderator_user_id'] ?? 0);

        try {
            $this->interviews->updateAppointmentSchedule($id, $startAt, $endAt, $moderatorId);
            flash('success', 'Horario actualizado correctamente.');
        } catch (Throwable $exception) {
            flash('danger', $exception->getMessage());
        }

        redirect((string) ($_SERVER['HTTP_REFERER'] ?? route_url('interviews')));
    }

    public function room(): void
    {
        require_auth();

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['upload_document'])) {
            $this->uploadDocument();
            return;
        }

        $id = request_secure_id('interview_appointment');
        $appointment = $this->interviews->findAppointment($id, true);
        if (!$appointment) {
            platform_error(404, 'Entrevista no encontrada.');
        }

        $user = current_user() ?: [];
        $isCandidate = (int) ($user['id'] ?? 0) === (int) $appointment['candidate_user_id'];
        $isAssignedModerator = (int) ($user['id'] ?? 0) === (int) $appointment['moderator_user_id'];
        $isModerator = $isAssignedModerator || (has_permission('conduct_selection_interviews') && !$isCandidate);
        if (!$isModerator && !$isCandidate) {
            platform_error(403, 'No tienes permisos para acceder a esta entrevista.');
        }

        if ($isCandidate && !$isModerator && (string) ($appointment['meeting_status'] ?? '') !== 'in_progress') {
            flash('warning', 'La sala aun no esta disponible. Espera a que el moderador ingrese para habilitar la videollamada.');
            redirect(route_url('my-tests'));
        }

        $preflight = ['allowed' => true, 'checks' => [], 'report' => []];
        if ($isModerator) {
            $preflight = $this->interviews->moderatorPreflight($appointment);
            if ($this->interviews->moderatorBriefNeedsRefresh($appointment, $preflight)) {
                $this->interviews->invalidateModeratorBrief($id);
                $appointment = $this->interviews->findAppointment($id, true) ?: $appointment;
            }

            if (($appointment['moderator_brief_status'] ?? '') === 'pending' || trim((string) ($appointment['moderator_brief_json'] ?? '')) === '') {
                try {
                    $aiSettings = InterviewSettings::ai();
                    if (!empty($aiSettings['enabled']) && !empty($aiSettings['has_api_key']) && trim((string) ($aiSettings['model'] ?? '')) !== '') {
                        $this->interviews->retryJob($id, 'moderator_brief');
                    }
                    $this->interviews->queueJob($id, 'moderator_brief');
                    $this->processOneJob('moderator_brief');
                    $appointment = $this->interviews->findAppointment($id, true) ?: $appointment;
                } catch (Throwable $exception) {
                    security_log('Interview moderator brief failed for appointment ' . $id . ': ' . $exception->getMessage());
                    $appointment['moderator_brief_error'] = 'No se pudo preparar el brief automaticamente.';
                }
            }

            $preflight = $this->interviews->moderatorPreflight($appointment);
        }

        $roomBlocked = $isModerator && empty($preflight['allowed']);
        $payload = ['ok' => false, 'error' => 'La sala requiere validaciones previas.'];
        if (!$roomBlocked) {
            $dailySettings = InterviewSettings::daily();
            $daily = new DailyMeetingService($dailySettings);
            try {
                $payload = $daily->meetingPayload([
                    'room_slug' => 'e_talent-interview-' . $id,
                    'user_name' => (string) ($user['name'] ?? ($isModerator ? $appointment['moderator_name'] : $appointment['candidate_name'])),
                    'user_id' => 'user-' . (int) ($user['id'] ?? 0),
                    'is_owner' => $isModerator,
                    'transcription_enabled' => $isModerator,
                    'transcription_auto_start' => $isModerator,
                    'transcription_url' => $isModerator ? route_url('interview-appointment.transcription', $id) : '',
                    'transcription_snapshot_interval_seconds' => $dailySettings['transcription_snapshot_interval_seconds'] ?? 20,
                    'csrf_token' => csrf_token(),
                ]);
            } catch (Throwable $exception) {
                security_log('Interview Daily payload failed for appointment ' . $id . ': ' . $exception->getMessage());
                $payload = [
                    'ok' => false,
                    'error' => 'No se pudo preparar la videollamada. Revisa la configuracion Daily antes de iniciar la entrevista.',
                ];
            }
        }

        if ($isModerator && !$roomBlocked && !empty($payload['ok'])) {
            try {
                $this->interviews->markMeetingStarted($id, (string) ($payload['room_name'] ?? ''), (string) ($payload['url'] ?? ''));
                $appointment['meeting_status'] = 'in_progress';
            } catch (Throwable $exception) {
                security_log('Interview meeting status update failed for appointment ' . $id . ': ' . $exception->getMessage());
            }
        }

        $note = $this->interviews->noteFor($id, (int) ($user['id'] ?? 0));
        $brief = json_decode((string) ($appointment['moderator_brief_json'] ?? ''), true);
        $brief = is_array($brief) ? $brief : [];
        $brief = $this->ai->normalizeModeratorBrief($brief);

        $reportUrl = '';
        if (!empty($appointment['test_process_id']) && !empty($appointment['test_session_id'])) {
            $reportUrl = route_url('test-process.ranking-report', (int) $appointment['test_process_id'])
                . '?session=' . rawurlencode(secure_url_token((int) $appointment['test_session_id'], 'test_session'));
        }
        $reportViewUrl = $reportUrl !== '' ? $reportUrl . '&view=1' : '';
        $finalReportUrl = (string) ($appointment['final_report_status'] ?? '') === 'ready'
            ? route_url('interview-appointment.report', (int) $appointment['id'])
            : '';
        $finalReportViewUrl = $finalReportUrl !== '' ? $finalReportUrl . '?view=1' : '';
        $finalReportHtml = $this->displayFinalReportHtml($appointment);
        $jobProfile = $isModerator ? ($this->interviews->jobProfile((int) $appointment['process_id']) ?: []) : [];

        $this->render('interviews/appointments/room', [
            'title' => 'Sala entrevista | e-talent',
            'currentPage' => 'interviews',
            'appointment' => $appointment,
            'dailyPayload' => $payload,
            'preflight' => $preflight,
            'roomBlocked' => $roomBlocked,
            'isModerator' => $isModerator,
            'notes' => (string) ($note['notes'] ?? ''),
            'brief' => $brief,
            'reportUrl' => $reportUrl,
            'reportViewUrl' => $reportViewUrl,
            'finalReportUrl' => $finalReportUrl,
            'finalReportViewUrl' => $finalReportViewUrl,
            'finalReportHtml' => $finalReportHtml,
            'jobProfile' => $jobProfile,
            'documents' => $this->interviews->documents($id),
            'evaluation' => $this->interviews->evaluationFor($id, (int) ($user['id'] ?? 0)) ?: [],
        ]);
    }

    public function uploadDocument(): void
    {
        require_permission('conduct_selection_interviews');
        verify_csrf();
        $appointmentId = request_secure_id('interview_appointment');
        $appointment = $this->interviews->findAppointment($appointmentId);
        if (!$appointment) {
            platform_error(404, 'Entrevista no encontrada.');
        }

        $file = $_FILES['interview_document'] ?? [];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            flash('danger', 'Selecciona un documento valido para cargar.');
            redirect(route_url('interview-appointment.room', $appointmentId));
        }

        $maxBytes = 10 * 1024 * 1024;
        if ((int) ($file['size'] ?? 0) <= 0 || (int) $file['size'] > $maxBytes) {
            flash('danger', 'El documento debe pesar entre 1 byte y 10 MB.');
            redirect(route_url('interview-appointment.room', $appointmentId));
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
        $allowed = [
            'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'text/plain', 'text/csv', 'text/markdown', 'application/json',
        ];
        if (!in_array($mime, $allowed, true)) {
            flash('danger', 'Formato no permitido. Usa PDF, Word, Excel, CSV, TXT, MD o JSON.');
            redirect(route_url('interview-appointment.room', $appointmentId));
        }

        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $storedName = bin2hex(random_bytes(16)) . ($extension !== '' ? '.' . preg_replace('/[^a-z0-9]+/i', '', $extension) : '');
        $relativePath = 'storage/interviews/' . date('Y/m') . '/' . $storedName;
        $absoluteDir = BASE_PATH . '/storage/interviews/' . date('Y/m');
        if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0700, true) && !is_dir($absoluteDir)) {
            throw new RuntimeException('No se pudo preparar el almacenamiento privado.');
        }
        $absolutePath = $absoluteDir . '/' . $storedName;
        if (!move_uploaded_file((string) $file['tmp_name'], $absolutePath)) {
            throw new RuntimeException('No se pudo guardar el documento.');
        }

        $extraction = $this->initialDocumentExtraction($absolutePath, $mime);
        $this->interviews->addDocument($appointmentId, [
            'document_type' => in_array((string) ($_POST['document_type'] ?? ''), ['performance', 'psychological', 'job_profile', 'resume', 'reference', 'other'], true) ? (string) $_POST['document_type'] : 'other',
            'original_name' => mb_substr(basename((string) $file['name']), 0, 255),
            'stored_name' => $storedName,
            'storage_path' => $relativePath,
            'mime_type' => $mime,
            'file_size' => (int) $file['size'],
            'sha256' => hash_file('sha256', $absolutePath),
            'extracted_text' => $extraction['text'],
            'processing_status' => $extraction['status'],
            'processing_error' => $extraction['error'],
        ], (int) (current_user()['id'] ?? 0));

        flash('success', 'Documento asociado a la entrevista.');
        redirect(route_url('interview-appointment.room', $appointmentId));
    }

    public function downloadDocument(): void
    {
        require_auth();

        // Los administradores de empresa pueden revisar los antecedentes de las
        // entrevistas de su propia empresa. El modelo aplica el alcance por
        // company_id antes de devolver el documento, por lo que esta excepción
        // no habilita acceso cruzado entre empresas.
        if (!has_permission('conduct_selection_interviews')
            && !has_permission('view_interview_reports')
            && !is_company_admin_user()) {
            platform_error(403, 'No tienes permisos para acceder a este documento.', [
                'detailRows' => [
                    'Permiso requerido' => 'conduct_selection_interviews, view_interview_reports o administrador de empresa',
                ],
            ]);
        }

        $documentId = request_secure_id('interview_document');
        $document = $this->interviews->document($documentId);
        if (!$document) {
            platform_error(404, 'Documento no encontrado.');
        }
        $path = BASE_PATH . '/' . ltrim((string) $document['storage_path'], '/');
        if (!is_file($path)) {
            platform_error(404, 'Archivo no disponible.');
        }
        header('Content-Type: ' . $document['mime_type']);
        header('Content-Disposition: inline; filename="' . str_replace('"', '', basename((string) $document['original_name'])) . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        readfile($path);
    }

    public function deleteDocument(): void
    {
        require_company_interview_management();
        verify_csrf();

        $documentId = request_secure_id('interview_document');
        $document = $this->interviews->document($documentId);
        if (!$document) {
            platform_error(404, 'Documento no encontrado.');
        }

        try {
            $deletedDocument = $this->interviews->deleteDocument($documentId);
            $processId = (int) ($deletedDocument['scoped_process_id'] ?? 0);
            if ($processId > 0) {
                foreach ($this->interviews->appointments($processId) as $appointment) {
                    $this->interviews->invalidateModeratorBrief((int) ($appointment['id'] ?? 0));
                }
            }
            flash('success', 'Documento eliminado correctamente. La preparación IA quedó pendiente de regeneración.');
            redirect($processId > 0 ? route_url('interview-process.edit', $processId) : route_url('interviews'));
        } catch (Throwable $exception) {
            flash('danger', $exception->getMessage());
            $processId = (int) ($document['scoped_process_id'] ?? 0);
            redirect($processId > 0 ? route_url('interview-process.edit', $processId) : route_url('interviews'));
        }
    }

    public function uploadProcessDocument(): void
    {
        require_company_interview_management();
        verify_csrf();

        $processId = request_secure_id('interview_process');
        $process = $this->interviews->find($processId);
        if (!$process) {
            platform_error(404, 'Proceso de entrevistas no encontrado.');
        }

        $candidateId = max(0, (int) ($_POST['candidate_user_id'] ?? 0));
        if ($candidateId > 0 && !$this->interviews->candidateBelongsToProcess($processId, $candidateId)) {
            flash('danger', 'El postulante no pertenece a este proceso de entrevistas.');
            redirect(route_url('interview-process.show', $processId));
        }

        $file = $_FILES['interview_document'] ?? [];
        $redirect = route_url('interview-process.show', $processId);
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            flash('danger', 'Selecciona un documento válido para cargar.');
            redirect($redirect);
        }

        $maxBytes = 10 * 1024 * 1024;
        if ((int) ($file['size'] ?? 0) <= 0 || (int) $file['size'] > $maxBytes) {
            flash('danger', 'El documento debe pesar entre 1 byte y 10 MB.');
            redirect($redirect);
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
        $allowed = [
            'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'text/plain', 'text/csv', 'text/markdown', 'application/json',
        ];
        if (!in_array($mime, $allowed, true)) {
            flash('danger', 'Formato no permitido. Usa PDF, Word, Excel, CSV, TXT, MD o JSON.');
            redirect($redirect);
        }

        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $storedName = bin2hex(random_bytes(16)) . ($extension !== '' ? '.' . preg_replace('/[^a-z0-9]+/i', '', $extension) : '');
        $relativePath = 'storage/interviews/' . date('Y/m') . '/' . $storedName;
        $absoluteDir = BASE_PATH . '/storage/interviews/' . date('Y/m');
        if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0700, true) && !is_dir($absoluteDir)) {
            throw new RuntimeException('No se pudo preparar el almacenamiento privado.');
        }
        $absolutePath = $absoluteDir . '/' . $storedName;
        if (!move_uploaded_file((string) $file['tmp_name'], $absolutePath)) {
            throw new RuntimeException('No se pudo guardar el documento.');
        }

        $extraction = $this->initialDocumentExtraction($absolutePath, $mime);
        $this->interviews->addDocument(null, [
            'process_id' => $processId,
            'candidate_user_id' => $candidateId ?: null,
            'document_type' => in_array((string) ($_POST['document_type'] ?? ''), ['performance', 'psychological', 'job_profile', 'resume', 'reference', 'other'], true) ? (string) $_POST['document_type'] : 'other',
            'original_name' => mb_substr(basename((string) $file['name']), 0, 255),
            'stored_name' => $storedName,
            'storage_path' => $relativePath,
            'mime_type' => $mime,
            'file_size' => (int) $file['size'],
            'sha256' => hash_file('sha256', $absolutePath),
            'extracted_text' => $extraction['text'],
            'processing_status' => $extraction['status'],
            'processing_error' => $extraction['error'],
        ], (int) (current_user()['id'] ?? 0));

        flash('success', $candidateId > 0 ? 'Documento asociado al postulante dentro del proceso.' : 'Documento asociado al proceso.');
        redirect($redirect);
    }

    public function saveNotes(): void
    {
        [$id, $userId] = $this->requireInterviewModeratorAccess();

        try {
            $this->interviews->saveNotes($id, $userId, trim((string) ($_POST['notes'] ?? '')));
            $this->jsonResponse(['ok' => true, 'message' => 'Apuntes guardados.']);
        } catch (Throwable $exception) {
            $this->jsonResponse(['ok' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function saveEvaluation(): void
    {
        [$id, $userId, $appointment] = $this->requireInterviewModeratorAccess();

        try {
            $profile = $this->interviews->jobProfile((int) $appointment['process_id']);
            $this->interviews->saveEvaluation($id, $userId, [
                'status' => $_POST['status'] ?? 'draft',
                'technical_score' => $_POST['technical_score'] ?? null,
                'behavioral_score' => $_POST['behavioral_score'] ?? null,
                'overall_score' => $_POST['overall_score'] ?? null,
                'recommendation' => $_POST['recommendation'] ?? 'pending',
                'strengths' => $_POST['strengths'] ?? '',
                'risks' => $_POST['risks'] ?? '',
                'comments' => $_POST['comments'] ?? '',
                'criteria' => json_decode((string) ($profile['evaluation_criteria_json'] ?? '[]'), true) ?: [],
            ]);
            $this->jsonResponse(['ok' => true, 'message' => 'Evaluación guardada.']);
        } catch (Throwable $exception) {
            $this->jsonResponse(['ok' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function transcription(): void
    {
        require_auth();

        $id = request_secure_id('interview_appointment');
        $appointment = $this->interviews->findAppointment($id, true);
        $userId = (int) (current_user()['id'] ?? 0);
        $isAssignedModerator = $appointment
            && $userId > 0
            && $userId === (int) ($appointment['moderator_user_id'] ?? 0);
        if (!$isAssignedModerator && !has_permission('conduct_selection_interviews')) {
            platform_error(403, 'No tienes permisos para registrar la transcripcion.', [
                'detailRows' => [
                    'Permiso requerido' => 'ser entrevistador asignado o tener conduct_selection_interviews',
                ],
            ]);
        }

        verify_csrf();

        try {
            $this->interviews->recordTranscriptionEvent(
                $id,
                $userId,
                (string) ($_POST['transcription_action'] ?? ''),
                (string) ($_POST['transcription_status'] ?? 'recording'),
                (string) ($_POST['transcript_text'] ?? ''),
                (string) ($_POST['message'] ?? '')
            );
            $this->jsonResponse(['ok' => true, 'message' => 'Transcripcion registrada.']);
        } catch (Throwable $exception) {
            $this->jsonResponse(['ok' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function finish(): void
    {
        [$id] = $this->requireInterviewModeratorAccess();

        try {
            $this->interviews->finishAppointment($id);
            $this->jsonResponse(['ok' => true, 'message' => 'Entrevista finalizada. El reporte quedó en proceso.']);
        } catch (Throwable $exception) {
            $this->jsonResponse(['ok' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function processJob(): void
    {
        $id = request_secure_id('interview_appointment');
        if ($id > 0) {
            require_auth();
            verify_csrf();

            $appointment = $this->interviews->findAppointment($id, true);
            $canGenerate = $appointment
                && (is_company_admin_user()
                    || has_permission('view_interview_reports')
                    || has_permission('manage_interview_processes')
                    || has_permission('manage_company_interviews'));
            if (!$appointment) {
                platform_error(404, 'Entrevista no encontrada.');
            }
            if (!$canGenerate) {
                platform_error(403, 'No tienes permisos para generar el informe de esta entrevista.');
            }

            try {
                $status = $this->interviews->requestFinalReport($id);
                $message = $status === 'ready'
                    ? 'El informe ya está disponible en la agenda.'
                    : 'Informe en proceso. Actualiza la agenda para consultar su estado.';
                if (navigation_request_is_async()) {
                    $this->jsonResponse(['ok' => true, 'message' => $message]);
                    return;
                }
                flash('success', $message);
            } catch (Throwable $exception) {
                if (navigation_request_is_async()) {
                    $this->jsonResponse(['ok' => false, 'message' => $exception->getMessage()], 422);
                    return;
                }
                flash('danger', 'No se pudo generar el informe: ' . $exception->getMessage());
            }

            redirect(route_url('interview-process.show', (int) $appointment['process_id']));
            return;
        }

        require_permission('view_interview_reports');
        verify_csrf();
        $type = (string) ($_POST['job_type'] ?? 'final_report');
        $this->processOneJob($type === 'moderator_brief' ? 'moderator_brief' : 'final_report');
        $this->jsonResponse(['ok' => true, 'message' => 'Proceso de generacion revisado.']);
    }

    public function downloadReport(): void
    {
        require_auth();
        $id = request_secure_id('interview_appointment');
        $appointment = $this->interviews->findAppointment($id, true);
        $canViewReport = is_company_admin_user()
            || has_permission('view_interview_reports')
            || has_permission('manage_interview_processes')
            || has_permission('manage_company_interviews');
        if (!$appointment) {
            platform_error(404, 'Reporte final no disponible.');
        }
        if (!$canViewReport) {
            platform_error(403, 'No tienes permisos para acceder al informe de esta entrevista.');
        }
        if (!$appointment || (string) ($appointment['final_report_status'] ?? '') !== 'ready') {
            platform_error(404, 'Reporte final no disponible.');
        }

        $pdf = $this->pdf->render(
            $appointment,
            $this->displayFinalReportHtml($appointment),
            $this->finalReportDesign($appointment),
            $this->finalReportExecution($appointment)
        );
        $filename = $this->pdf->filename($appointment);
        $disposition = (string) ($_GET['view'] ?? '') === '1' ? 'inline' : 'attachment';

        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        echo $pdf;
    }

    public function settings(): void
    {
        require_permission('manage_interview_settings');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verify_csrf();
            $daily = DailySettings::fromPost($_POST, InterviewSettings::daily());
            $ai = [
                'enabled' => isset($_POST['ai_enabled']),
                'api_key' => trim((string) ($_POST['ai_api_key'] ?? '')) ?: InterviewSettings::ai()['api_key'],
                'model' => trim((string) ($_POST['ai_model'] ?? '')),
            ];
            $errors = InterviewSettings::validationErrors($daily, $ai);
            if ($errors) {
                flash('danger', implode(' ', $errors));
            } else {
                InterviewSettings::save($_POST);
                flash('success', 'Configuracion de entrevistas guardada.');
                redirect(route_url('interviews.settings'));
            }
        }

        $this->render('interviews/settings/index', [
            'title' => 'Configuracion Entrevistas | e-talent',
            'currentPage' => 'interviews.settings',
            'daily' => InterviewSettings::daily(),
            'ai' => InterviewSettings::ai(),
            'dailyPool' => $this->dailyPool->summary(InterviewSettings::daily()),
        ]);
    }

    public function candidateAssessmentPreview(): void
    {
        // Las consultas del stepper son AJAX. Evita que una sesión expirada
        // termine siguiendo una redirección HTML al inicio del cliente: el
        // navegador necesita recibir un JSON para mantener el postulante
        // seleccionado y mostrar el motivo real del error.
        if (!current_user()) {
            $this->jsonResponse([
                'available' => false,
                'message' => 'La sesión expiró. Recarga la página e inicia sesión nuevamente.',
            ], 401);
            return;
        }

        require_company_interview_management();

        $testProcessId = (int) ($_GET['test_process_id'] ?? 0);
        $candidateId = (int) ($_GET['candidate_user_id'] ?? 0);
        $preview = $this->interviews->assessmentPreview($testProcessId, $candidateId);
        if (!empty($preview['available'])) {
            $sessionId = $this->interviews->latestTestSessionId($testProcessId, $candidateId);
            $preview['report_url'] = $sessionId > 0
                ? route_url('test-process.ranking-report', $testProcessId) . '?session=' . rawurlencode(secure_url_token($sessionId, 'test_session'))
                : '';
        }
        $this->jsonResponse($preview);
    }

    public function parseJobProfile(): void
    {
        require_company_interview_management();
        verify_csrf();

        $text = trim((string) ($_POST['job_profile_text'] ?? ''));
        $file = $_FILES['job_profile_file'] ?? [];
        if ($text === '' && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            if ((int) ($file['size'] ?? 0) <= 0 || (int) $file['size'] > 10 * 1024 * 1024) {
                $this->jsonResponse(['ok' => false, 'message' => 'El perfil de cargo supera el máximo de 10 MB.'], 422);
                return;
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
            $allowed = ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'text/plain', 'text/markdown'];
            if (!in_array($mime, $allowed, true)) {
                $this->jsonResponse(['ok' => false, 'message' => 'Formato no permitido para el perfil de cargo.'], 422);
                return;
            }
            $extraction = (new InterviewDocumentTextExtractor())->extract((string) $file['tmp_name'], $mime);
            $text = trim((string) ($extraction['text'] ?? ''));
            if ($text === '') {
                $this->jsonResponse(['ok' => false, 'message' => 'No se pudo extraer texto del perfil. Puedes pegarlo manualmente.'], 422);
                return;
            }
        }

        $result = $this->ai->parseJobProfile($text);
        $this->jsonResponse([
            'ok' => true,
            'ai_used' => !empty($result['ok']),
            'pending' => !empty($result['pending']),
            'message' => (string) ($result['error'] ?? 'Perfil analizado correctamente.'),
            'data' => $result['data'] ?? [],
        ]);
    }

    public function preparePreview(): void
    {
        require_company_interview_management();
        verify_csrf();

        $candidateId = (int) ($_POST['candidate_user_id'] ?? 0);
        $candidate = $this->interviews->candidateById($candidateId);
        if (!$candidate) {
            $this->jsonResponse(['ok' => false, 'message' => 'Selecciona un postulante válido.'], 422);
            return;
        }

        $testProcessId = (int) ($_POST['test_process_id'] ?? 0);
        if ($testProcessId <= 0) {
            $testProcessId = $this->interviews->recommendedAssessmentProcessId($candidateId);
        }
        $assessment = $testProcessId > 0 ? $this->interviews->assessmentPreview($testProcessId, $candidateId) : ['available' => false, 'message' => 'No hay una evaluación finalizada asociada.'];
        $profile = [
            'title' => trim((string) ($_POST['job_profile_title'] ?? '')),
            'description' => trim((string) ($_POST['job_profile_description'] ?? '')),
            'technical_requirements' => trim((string) ($_POST['technical_requirements'] ?? '')),
            'behavioral_requirements' => trim((string) ($_POST['behavioral_requirements'] ?? '')),
            'evaluation_criteria' => $this->criteriaFromPost($_POST['evaluation_criteria'] ?? []),
        ];
        $documents = [];
        foreach (['resume' => 'Currículum vitae', 'performance' => 'Informe de desempeño', 'psychological' => 'Informe psicolaboral'] as $key => $label) {
            $text = trim((string) ($_POST['interview_document_text'][$key] ?? ''));
            $uploadedDocuments = $_FILES['interview_documents'] ?? [];
            $file = [
                'name' => $uploadedDocuments['name'][$key] ?? '',
                'tmp_name' => $uploadedDocuments['tmp_name'][$key] ?? '',
                'error' => $uploadedDocuments['error'][$key] ?? UPLOAD_ERR_NO_FILE,
                'size' => $uploadedDocuments['size'][$key] ?? 0,
            ];
            if ($text === '' && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
                if ((int) ($file['size'] ?? 0) > 10 * 1024 * 1024) {
                    $this->jsonResponse(['ok' => false, 'message' => $label . ' supera el máximo de 10 MB.'], 422);
                    return;
                }
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
                $allowed = ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'text/plain', 'text/markdown'];
                if (in_array($mime, $allowed, true)) {
                    $extraction = (new InterviewDocumentTextExtractor())->extract((string) $file['tmp_name'], $mime);
                    $text = trim((string) ($extraction['text'] ?? ''));
                }
            }
            if ($text !== '') {
                $documents[] = ['type' => $key, 'name' => $label, 'status' => 'ready', 'text' => mb_substr($text, 0, 18000)];
            }
        }

        $context = [
            'candidate' => ['name' => (string) $candidate['name'], 'email' => (string) $candidate['email'], 'rut' => (string) $candidate['rut']],
            'process' => ['job_profile' => $profile, 'test_process' => $assessment['candidate']['process_name'] ?? ''],
            'report' => $assessment,
            'documents' => $documents,
            'transcript' => '',
            'notes' => '',
            'evaluations' => [],
        ];
        $result = $this->ai->moderatorBrief($context);
        $this->jsonResponse([
            'ok' => true,
            'ai_used' => !empty($result['ok']),
            'pending' => !empty($result['pending']),
            'test_process_id' => $testProcessId,
            'assessment' => $assessment,
            'brief' => $this->ai->normalizeModeratorBrief($result['data'] ?? []),
            'message' => (string) ($result['error'] ?? 'Preparación generada correctamente.'),
        ]);
    }

    public function testAiConnection(): void
    {
        require_permission('manage_interview_settings');
        verify_csrf();

        $current = InterviewSettings::ai();
        $settings = [
            'enabled' => true,
            'provider' => trim((string) ($_POST['ai_provider'] ?? $current['provider'])) ?: $current['provider'],
            'base_url' => trim((string) ($_POST['ai_base_url'] ?? $current['base_url'])) ?: $current['base_url'],
            'api_key' => trim((string) ($_POST['ai_api_key'] ?? '')) !== '' ? trim((string) $_POST['ai_api_key']) : $current['api_key'],
            'model' => trim((string) ($_POST['ai_model'] ?? $current['model'])),
            'timeout_seconds' => max(10, min(180, (int) ($_POST['ai_timeout_seconds'] ?? $current['timeout_seconds']))),
            'prompt_version' => trim((string) ($_POST['ai_prompt_version'] ?? $current['prompt_version'])) ?: $current['prompt_version'],
        ];

        $result = (new InterviewAiService($settings))->testConnection();
        $this->jsonResponse($result, !empty($result['ok']) ? 200 : 422);
    }

    private function saveProcess(int $id): bool
    {
        verify_csrf();
        $data = [
            'name' => trim((string) ($_POST['name'] ?? '')),
            'interview_date' => trim((string) ($_POST['interview_date'] ?? '')),
            'starts_at' => trim((string) ($_POST['starts_at'] ?? '09:00')),
            'slot_duration_minutes' => max(5, (int) ($_POST['slot_duration_minutes'] ?? 45)),
            'break_minutes' => max(0, (int) ($_POST['break_minutes'] ?? 10)),
            'moderator_user_id' => (int) ($_POST['moderator_user_id'] ?? 0),
            'status' => in_array((string) ($_POST['status'] ?? 'draft'), ['draft', 'scheduled', 'in_progress', 'closed', 'cancelled'], true) ? (string) $_POST['status'] : 'draft',
            'test_process_id' => (int) ($_POST['test_process_id'] ?? 0),
            'job_profile_title' => trim((string) ($_POST['job_profile_title'] ?? '')),
            'job_profile_description' => trim((string) ($_POST['job_profile_description'] ?? '')),
            'technical_requirements' => trim((string) ($_POST['technical_requirements'] ?? '')),
            'behavioral_requirements' => trim((string) ($_POST['behavioral_requirements'] ?? '')),
            'evaluation_criteria' => $this->criteriaFromPost($_POST['evaluation_criteria'] ?? []),
        ];
        if (strlen($data['starts_at']) === 5) {
            $data['starts_at'] .= ':00';
        }
        $candidateId = (int) ($_POST['candidate_user_id'] ?? 0);
        $candidateIds = $candidateId > 0 ? [$candidateId] : [];

        // La entrevista reutiliza los resultados que el postulante ya tiene.
        // Si el navegador no envió una selección explícita, elegimos el
        // proceso finalizado más reciente dentro del alcance de la empresa.
        if ($data['test_process_id'] <= 0 && $candidateId > 0) {
            $data['test_process_id'] = $this->interviews->recommendedAssessmentProcessId($candidateId);
        }

        if ($data['name'] === '' || $data['interview_date'] === '' || $data['moderator_user_id'] <= 0 || $candidateId <= 0) {
            flash('danger', 'Completa nombre, fecha, entrevistador y postulante.');
            return false;
        }
        if ($id === 0 && (int) ($_POST['preparation_approved'] ?? 0) !== 1) {
            flash('danger', 'Debes generar y aprobar la preparación asistida por IA antes de agendar la entrevista.');
            return false;
        }

        try {
            if ($id) {
                $this->interviews->update($id, $data, $candidateIds, (int) (current_user()['id'] ?? 0));
                $processId = $id;
                flash('success', 'Proceso actualizado correctamente.');
            } else {
                $id = $this->interviews->create($data, $candidateIds, (int) (current_user()['id'] ?? 0));
                $processId = $id;
                flash('success', 'Proceso creado correctamente.');
            }
            $this->interviews->saveJobProfile($processId, [
                'title' => $data['job_profile_title'] !== '' ? $data['job_profile_title'] : $data['name'],
                'description' => $data['job_profile_description'],
                'technical_requirements' => $data['technical_requirements'],
                'behavioral_requirements' => $data['behavioral_requirements'],
                'evaluation_criteria' => $data['evaluation_criteria'],
            ], (int) (current_user()['id'] ?? 0));
            $documentResult = $this->storeRegistrationDocuments($processId, $candidateId, $_FILES['interview_documents'] ?? []);
            $textResult = $this->storeRegistrationTextDocuments($processId, $candidateId, $_POST['interview_document_text'] ?? [], $_FILES['interview_documents'] ?? []);
            $documentResult['count'] += $textResult['count'];
            $documentResult['errors'] = array_merge($documentResult['errors'], $textResult['errors']);
            if ($documentResult['count'] > 0) {
                flash('success', $documentResult['count'] . ' documento(s) asociado(s) al postulante.');
            }
            if ($documentResult['errors']) {
                flash('warning', implode(' ', $documentResult['errors']));
            }

            $appointment = $this->interviews->appointmentForCandidate($processId, $candidateId);
            if ($appointment) {
                $currentBrief = json_decode((string) ($appointment['moderator_brief_json'] ?? ''), true);
                $currentFingerprint = is_array($currentBrief) ? trim((string) ($currentBrief['_source_fingerprint'] ?? '')) : '';
                $newFingerprint = $this->interviews->moderatorBriefSourceFingerprint($appointment);
                $forcePreparation = (int) ($_POST['force_preparation'] ?? 0) === 1;
                $briefNeedsRefresh = $forcePreparation
                    || (string) ($appointment['moderator_brief_status'] ?? '') !== 'ready'
                    || $currentFingerprint === ''
                    || !hash_equals($currentFingerprint, $newFingerprint);

                if ($briefNeedsRefresh) {
                    // Solo invalidamos y consumimos IA cuando cambió alguno de
                    // los antecedentes que alimentan el brief.
                    $this->interviews->invalidateModeratorBrief((int) $appointment['id']);
                    $this->interviews->queueJob((int) $appointment['id'], 'moderator_brief');
                    // El primer intento deja preparado el brief inmediatamente
                    // en desarrollo y mantiene el job reintentable si la IA
                    // está temporalmente indisponible.
                    $this->processOneJob('moderator_brief');
                }
            }
            redirect(route_url('interview-process.show', $id));
        } catch (Throwable $exception) {
            flash('danger', $exception->getMessage());
        }

        return false;
    }

    private function storeRegistrationDocuments(int $processId, int $candidateId, array $files): array
    {
        $result = ['count' => 0, 'errors' => []];
        if ($processId <= 0 || $candidateId <= 0 || !is_array($files['name'] ?? null)) {
            return $result;
        }

        $allowedTypes = ['job_profile', 'resume', 'performance', 'psychological', 'reference', 'other'];
        $allowedMimes = [
            'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'text/plain', 'text/csv', 'text/markdown', 'application/json',
        ];
        foreach ($allowedTypes as $type) {
            $file = [
                'name' => $files['name'][$type] ?? '',
                'tmp_name' => $files['tmp_name'][$type] ?? '',
                'error' => $files['error'][$type] ?? UPLOAD_ERR_NO_FILE,
                'size' => $files['size'][$type] ?? 0,
            ];
            if ((int) $file['error'] === UPLOAD_ERR_NO_FILE || trim((string) $file['name']) === '') {
                continue;
            }
            if ((int) $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
                $result['errors'][] = 'No se pudo cargar ' . $type . '.';
                continue;
            }
            if ((int) $file['size'] <= 0 || (int) $file['size'] > 10 * 1024 * 1024) {
                $result['errors'][] = basename((string) $file['name']) . ' supera el máximo de 10 MB.';
                continue;
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
            if (!in_array($mime, $allowedMimes, true)) {
                $result['errors'][] = basename((string) $file['name']) . ' tiene un formato no permitido.';
                continue;
            }
            $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
            $storedName = bin2hex(random_bytes(16)) . ($extension !== '' ? '.' . preg_replace('/[^a-z0-9]+/i', '', $extension) : '');
            $relativePath = 'storage/interviews/' . date('Y/m') . '/' . $storedName;
            $absoluteDir = BASE_PATH . '/storage/interviews/' . date('Y/m');
            if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0700, true) && !is_dir($absoluteDir)) {
                $result['errors'][] = 'No se pudo preparar el almacenamiento de documentos.';
                continue;
            }
            $absolutePath = $absoluteDir . '/' . $storedName;
            if (!move_uploaded_file((string) $file['tmp_name'], $absolutePath)) {
                $result['errors'][] = 'No se pudo guardar ' . basename((string) $file['name']) . '.';
                continue;
            }
            $extraction = $this->initialDocumentExtraction($absolutePath, $mime);
            $this->interviews->addDocument(null, [
                'process_id' => $processId,
                'candidate_user_id' => $candidateId,
                'document_type' => $type,
                'original_name' => mb_substr(basename((string) $file['name']), 0, 255),
                'stored_name' => $storedName,
                'storage_path' => $relativePath,
                'mime_type' => $mime,
                'file_size' => (int) $file['size'],
                'sha256' => hash_file('sha256', $absolutePath),
                'extracted_text' => $extraction['text'],
                'processing_status' => $extraction['status'],
                'processing_error' => $extraction['error'],
            ], (int) (current_user()['id'] ?? 0));
            $result['count']++;
        }
        return $result;
    }

    private function storeRegistrationTextDocuments(int $processId, int $candidateId, array $texts, array $files = []): array
    {
        $result = ['count' => 0, 'errors' => []];
        if ($processId <= 0 || $candidateId <= 0 || !is_array($texts)) {
            return $result;
        }

        foreach (['job_profile' => 'Perfil de cargo', 'resume' => 'Currículum vitae'] as $type => $label) {
            if (trim((string) ($files['name'][$type] ?? '')) !== '') {
                continue;
            }
            $text = trim((string) ($texts[$type] ?? ''));
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > 500000) {
                $result['errors'][] = $label . ' supera el máximo de 500.000 caracteres.';
                continue;
            }

            $storedName = bin2hex(random_bytes(16)) . '.txt';
            $relativePath = 'storage/interviews/' . date('Y/m') . '/' . $storedName;
            $absoluteDir = BASE_PATH . '/storage/interviews/' . date('Y/m');
            if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0700, true) && !is_dir($absoluteDir)) {
                $result['errors'][] = 'No se pudo preparar el almacenamiento de texto.';
                continue;
            }
            $absolutePath = $absoluteDir . '/' . $storedName;
            if (file_put_contents($absolutePath, $text, LOCK_EX) === false) {
                $result['errors'][] = 'No se pudo guardar el texto de ' . strtolower($label) . '.';
                continue;
            }

            $this->interviews->addDocument(null, [
                'process_id' => $processId,
                'candidate_user_id' => $candidateId,
                'document_type' => $type,
                'original_name' => $label . ' (texto).txt',
                'stored_name' => $storedName,
                'storage_path' => $relativePath,
                'mime_type' => 'text/plain',
                'file_size' => strlen($text),
                'sha256' => hash('sha256', $text),
                'extracted_text' => $text,
                'processing_status' => 'ready',
                'processing_error' => null,
            ], (int) (current_user()['id'] ?? 0));
            $result['count']++;
        }
        return $result;
    }

    private function criteriaFromPost($criteria): array
    {
        if (!is_array($criteria)) {
            return [];
        }

        $normalized = [];
        foreach ($criteria as $criterion) {
            if (!is_array($criterion)) {
                continue;
            }
            $name = trim((string) ($criterion['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $normalized[] = [
                'name' => mb_substr($name, 0, 120),
                'type' => in_array(($criterion['type'] ?? 'behavioral'), ['technical', 'behavioral', 'general'], true) ? (string) $criterion['type'] : 'general',
                'weight' => max(0, min(100, (int) ($criterion['weight'] ?? 0))),
            ];
        }

        return array_values($normalized);
    }

    private function initialDocumentExtraction(string $path, string $mime): array
    {
        if ($mime === 'application/pdf') {
            return ['status' => 'pending', 'text' => '', 'error' => InterviewProcessModel::PDF_PENDING];
        }
        return (new InterviewDocumentTextExtractor())->extract($path, $mime);
    }

    public function processOnePdf(): bool
    {
        $doc = $this->interviews->claimPendingPdf();
        if (!$doc) {
            return false;
        }
        if ($doc['expired']) {
            return true;
        }

        $text = null;
        try {
            $root = realpath(BASE_PATH . '/storage/interviews');
            $path = realpath(BASE_PATH . '/' . $doc['storage_path']);
            if ($root && $path && str_starts_with($path, $root . DIRECTORY_SEPARATOR)
                && is_file($path) && is_readable($path) && filesize($path) === (int) $doc['file_size']
                && hash_equals($doc['sha256'], (string) hash_file('sha256', $path))) {
                $result = (new InterviewDocumentTextExtractor())->extract($path, 'application/pdf');
                if ($result['status'] === 'ready' && is_file($path)
                    && hash_equals($doc['sha256'], (string) hash_file('sha256', $path))) {
                    $text = $result['text'];
                }
            }
        } catch (Throwable $exception) {
            // La extracción no debe guardar mensajes del proveedor ni rutas privadas.
            $text = null;
        }
        $this->interviews->finishPdf($doc, $text);
        return true;
    }

    public function processOneJob(string $type, ?int $appointmentId = null): bool
    {
        $maxAttempts = InterviewProcessModel::MAX_JOB_ATTEMPTS;
        $job = $this->interviews->claimPendingJob($type, $maxAttempts, $appointmentId);
        if (!$job) {
            return false;
        }

        $appointment = $this->interviews->findAppointment((int) $job['appointment_id']);
        if (!$appointment) {
            $this->interviews->failFinalReport((int) $job['appointment_id'], (int) $job['id'], 'La cita asociada al trabajo no existe.', false, (int) $job['attempts'], (string) $job['locked_at']);
            return true;
        }

        $context = $this->interviews->reportContext($appointment);
        if ($type === 'moderator_brief') {
            if ($this->interviews->deferBriefIfChanged($job, $appointment, $context)) {
                return true;
            }
            $result = $this->ai->moderatorBrief($context);
            // Aunque la IA no esté configurada o esté temporalmente pendiente,
            // mostramos el brief base para que el entrevistador nunca quede
            // frente a una pestaña vacía. El brief puede regenerarse al
            // invalidarlo después de configurar el proveedor.
            if (!empty($result['ok']) || !empty($result['data'])) {
                $brief = is_array($result['data'] ?? null) ? $result['data'] : [];
                if ($this->interviews->deferBriefIfChanged($job, $appointment, $context)) {
                    return true;
                }
                $brief['_source_fingerprint'] = $this->interviews->moderatorBriefSourceFingerprint($appointment, $context);
                $this->interviews->completeBrief((int) $appointment['id'], (int) $job['id'], $brief);
            } else {
                $this->interviews->failBrief((int) $appointment['id'], (int) $job['id'], (string) $result['error'], !empty($result['pending']));
            }
            return true;
        }

        $configuredReport = $this->interviewReportFor($appointment);
        if ($configuredReport) {
            $result = $this->configuredInterviewReport($configuredReport, $appointment, $context);
        } else {
            $result = $this->ai->finalReport($context);
        }

        if (!empty($result['ok'])) {
            $html = (string) ($result['html'] ?? $this->finalReportHtml($result['data']));
            $this->interviews->completeFinalReport((int) $appointment['id'], (int) $job['id'], $result['data'], $html, (int) $job['attempts'], (string) $job['locked_at']);
        } else {
            $pending = !empty($result['pending']) && (int) $job['attempts'] < $maxAttempts;
            $this->interviews->failFinalReport((int) $appointment['id'], (int) $job['id'], (string) $result['error'], $pending, (int) $job['attempts'], (string) $job['locked_at']);
        }

        return true;
    }

    private function interviewReportFor(array $appointment): ?array
    {
        $companyId = (int) ($appointment['interview_company_id'] ?? 0);
        if ($companyId <= 0) {
            return null;
        }

        $reports = $this->reports->publishedAssignmentsForCompanyAndFunctionality($companyId, 'interviews');

        return $reports[0] ?? null;
    }

    private function configuredInterviewReport(array $report, array $appointment, array $interviewContext): array
    {
        $processId = (int) ($appointment['test_process_id'] ?? 0);
        $userId = (int) ($appointment['candidate_user_id'] ?? 0);
        $companyId = (int) ($appointment['interview_company_id'] ?? 0);

        try {
            $execution = $this->reportInterpreter->execute(
                (string) ($report['markdown_content'] ?? ''),
                $processId,
                $userId,
                $companyId,
                $interviewContext
            );

            $design = $this->reportDesign($report);
            if ($design !== null) {
                $execution['design'] = $design;
            }

            if (empty($execution['available'])) {
                return [
                    'ok' => false,
                    'pending' => false,
                    'error' => (string) ($execution['message'] ?? 'El informe configurado no está disponible para esta entrevista.'),
                ];
            }

            $specMetadata = $execution['spec']['metadata'] ?? [];
            $title = trim((string) ($specMetadata['title'] ?? $report['name'] ?? 'Informe final de entrevista'));

            return [
                'ok' => true,
                'data' => [
                    'source' => 'configured_report',
                    'title' => $title,
                'report_definition_id' => (int) ($report['id'] ?? 0),
                'report_version' => (int) ($report['version'] ?? 0),
                'design_template_key' => (string) ($design['template_key'] ?? ''),
                ],
                'html' => $this->reportRenderer->renderHtml($execution),
            ];
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'pending' => false,
                'error' => 'No fue posible ejecutar el informe configurado: ' . $exception->getMessage(),
            ];
        }
    }

    private function reportDesign(array $report): ?array
    {
        $content = trim((string) ($report['design_markdown_content'] ?? ''));
        if ($content === '') {
            return null;
        }

        try {
            $design = $this->reportDesignInterpreter->parse($content, false);
            return !empty($design['valid']) ? $design : null;
        } catch (Throwable $exception) {
            error_log('Interview report design load error: ' . $exception->getMessage());
            return null;
        }
    }

    private function finalReportDesign(array $appointment): ?array
    {
        $report = json_decode((string) ($appointment['final_report_json'] ?? ''), true);
        $reportId = (int) ($report['report_definition_id'] ?? 0);
        if ($reportId <= 0) {
            return null;
        }

        $definition = $this->reports->find($reportId);
        return $definition ? $this->reportDesign($definition) : null;
    }

    private function finalReportExecution(array $appointment): ?array
    {
        $stored = json_decode((string) ($appointment['final_report_json'] ?? ''), true);
        $reportId = (int) ($stored['report_definition_id'] ?? 0);
        if (($stored['source'] ?? '') !== 'configured_report' || $reportId <= 0) {
            return null;
        }

        $definition = $this->reports->find($reportId);
        if (!$definition) {
            return null;
        }

        try {
            return $this->reportInterpreter->execute(
                (string) ($definition['markdown_content'] ?? ''),
                (int) ($appointment['test_process_id'] ?? 0),
                (int) ($appointment['candidate_user_id'] ?? 0),
                (int) ($appointment['interview_company_id'] ?? 0),
                $this->interviews->reportContext($appointment)
            );
        } catch (Throwable $exception) {
            error_log('Interview report execution reload error: ' . $exception->getMessage());
            return null;
        }
    }

    private function finalReportHtml(array $report): string
    {
        $html = '<h2>' . e((string) ($report['title'] ?? 'Reporte final de entrevista')) . '</h2>';
        $html .= $this->reportTextSectionHtml('Resumen', (string) ($report['summary'] ?? ''));
        $html .= $this->reportEvidenceHtml($report['evidence'] ?? []);
        $html .= $this->reportListSectionHtml('Riesgos o puntos a profundizar', $report['risks'] ?? []);
        $html .= $this->reportTextSectionHtml('Recomendacion responsable', (string) ($report['recommendation'] ?? ''));
        $html .= $this->reportListSectionHtml('Siguientes pasos', $report['next_steps'] ?? []);

        return $html;
    }

    private function displayFinalReportHtml(array $appointment): string
    {
        if ((string) ($appointment['final_report_status'] ?? '') !== 'ready') {
            return '';
        }

        $report = json_decode((string) ($appointment['final_report_json'] ?? ''), true);
        if (is_array($report)) {
            if (($report['source'] ?? '') === 'configured_report') {
                return (string) ($appointment['final_report_html'] ?? '');
            }

            return $this->finalReportHtml($report);
        }

        return (string) ($appointment['final_report_html'] ?? '');
    }

    private function reportTextSectionHtml(string $title, string $content): string
    {
        $content = trim($content);

        return '<section class="interview-report-section"><h3>' . e($title) . '</h3><p>' . nl2br(e($content ?: 'Sin informacion registrada.')) . '</p></section>';
    }

    private function reportListSectionHtml(string $title, $value): string
    {
        $items = $this->normalizeTextItems($value);
        $html = '<section class="interview-report-section"><h3>' . e($title) . '</h3>';
        if (!$items) {
            return $html . '<p>Sin informacion registrada.</p></section>';
        }

        $html .= '<ul class="interview-report-list">';
        foreach ($items as $item) {
            $html .= '<li>' . e($item) . '</li>';
        }

        return $html . '</ul></section>';
    }

    private function reportEvidenceHtml($value): string
    {
        $items = $this->normalizeEvidenceItems($value);
        $html = '<section class="interview-report-section"><h3>Evidencia observada</h3>';
        if (!$items) {
            return $html . '<p>Sin informacion registrada.</p></section>';
        }

        $html .= '<div class="interview-evidence-list">';
        foreach ($items as $item) {
            $html .= '<article class="interview-evidence-card">';
            $html .= '<div class="interview-evidence-head">';
            $html .= '<span class="interview-evidence-source">' . e($item['source']) . '</span>';
            $html .= '<h4>' . e($item['finding']) . '</h4>';
            $html .= '</div>';
            $html .= '<dl class="interview-evidence-detail">';
            $html .= '<div><dt>Soporte</dt><dd>' . e($item['support']) . '</dd></div>';
            $html .= '<div><dt>Interpretacion prudente</dt><dd>' . e($item['interpretation']) . '</dd></div>';
            $html .= '<div><dt>Que profundizar</dt><dd>' . e($item['follow_up']) . '</dd></div>';
            $html .= '</dl>';
            $html .= '</article>';
        }

        return $html . '</div></section>';
    }

    private function normalizeEvidenceItems($value): array
    {
        if (!is_array($value)) {
            $text = trim((string) $value);
            return $text === '' ? [] : [[
                'source' => 'General',
                'finding' => $text,
                'support' => 'Reporte final',
                'interpretation' => 'Debe contrastarse con entrevista, apuntes y antecedentes del proceso.',
                'follow_up' => 'Profundizar con ejemplos laborales concretos antes de tomar decisiones.',
            ]];
        }

        $items = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                if (!$item) {
                    continue;
                }
                $labelValueText = $this->labelValueText($item);
                if ($labelValueText !== '') {
                    $items[] = [
                        'source' => 'Psicometria',
                        'finding' => 'Indicadores del informe psicometrico',
                        'support' => $labelValueText,
                        'interpretation' => 'Estos datos son indicadores contextuales del reporte; no deben leerse como conclusion absoluta ni como diagnostico.',
                        'follow_up' => 'Contrastar los indicadores con respuestas, ejemplos laborales y observaciones de la entrevista.',
                    ];
                    continue;
                }

                $finding = $this->firstText($item, ['finding', 'hallazgo', 'title', 'titulo', 'summary', 'resumen']);
                $support = $this->firstText($item, ['support', 'soporte', 'evidence', 'detalle', 'detail', 'quote']);
                $interpretation = $this->firstText($item, ['interpretation', 'interpretacion', 'meaning', 'lectura']);
                $followUp = $this->firstText($item, ['follow_up', 'followup', 'profundizar', 'next_step', 'question']);
                $source = $this->sourceLabel($this->firstText($item, ['source', 'origen', 'tipo']));
                $fallback = $this->compactArrayText($item);
                if ($finding === '' && $support === '' && $interpretation === '' && $followUp === '' && $fallback === '') {
                    continue;
                }

                $items[] = [
                    'source' => $source,
                    'finding' => $finding !== '' ? $finding : ($fallback ?: 'Evidencia registrada'),
                    'support' => $support !== '' ? $support : 'Informacion disponible en el reporte.',
                    'interpretation' => $interpretation !== '' ? $interpretation : 'Indicador contextual; no debe leerse como conclusion absoluta.',
                    'follow_up' => $followUp !== '' ? $followUp : 'Contrastar con ejemplos observables y antecedentes del proceso.',
                ];
                continue;
            }

            $text = trim((string) $item);
            if ($text !== '') {
                $items[] = [
                    'source' => 'General',
                    'finding' => $text,
                    'support' => 'Reporte final',
                    'interpretation' => 'Indicador contextual; requiere contraste con evidencia observable.',
                    'follow_up' => 'Solicitar un ejemplo concreto asociado a este punto.',
                ];
            }
        }

        return $items;
    }

    private function normalizeTextItems($value): array
    {
        if (!is_array($value)) {
            $text = trim((string) $value);
            return $text === '' ? [] : [$text];
        }

        $items = [];
        foreach ($value as $item) {
            $text = is_array($item) ? $this->compactArrayText($item) : trim((string) $item);
            if ($text !== '') {
                $items[] = $text;
            }
        }

        return $items;
    }

    private function firstText(array $item, array $keys): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $item)) {
                continue;
            }
            $value = $item[$key];
            if (is_scalar($value)) {
                return trim((string) $value);
            }
        }

        return '';
    }

    private function compactArrayText(array $item): string
    {
        $parts = [];
        foreach ($item as $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                $parts[] = trim((string) $value);
                continue;
            }
            if (is_array($value)) {
                $text = $this->labelValueText([$value]) ?: $this->compactArrayText($value);
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
        }

        return implode(' ', array_values(array_unique($parts)));
    }

    private function labelValueText(array $items): string
    {
        $parts = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $label = trim((string) ($item['label'] ?? ''));
            $value = $item['value'] ?? null;
            if ($label === '' || (!is_scalar($value) && $value !== null)) {
                continue;
            }
            $valueText = trim((string) $value);
            if ($valueText === '') {
                continue;
            }
            $parts[] = $label . ': ' . $valueText;
        }

        return implode('; ', $parts);
    }

    private function sourceLabel(string $source): string
    {
        $source = strtolower(trim($source));
        $labels = [
            'entrevista' => 'Entrevista',
            'apuntes' => 'Apuntes',
            'transcripcion' => 'Transcripcion',
            'psicometria' => 'Psicometria',
            'mixto' => 'Mixto',
        ];

        return $labels[$source] ?? 'General';
    }

    private function listText($value): string
    {
        if (is_array($value)) {
            return implode("\n", array_map(static fn($item): string => '- ' . (is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_UNICODE)), $value));
        }

        return (string) $value;
    }

    private function jsonResponse(array $payload, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    }

    private function requireInterviewModeratorAccess(): array
    {
        require_auth();
        $id = request_secure_id('interview_appointment');
        $appointment = $this->interviews->findAppointment($id, true);
        $userId = (int) (current_user()['id'] ?? 0);
        $isAssignedModerator = $appointment
            && $userId > 0
            && $userId === (int) ($appointment['moderator_user_id'] ?? 0);

        if (!$appointment) {
            platform_error(404, 'Entrevista no encontrada.');
        }
        if (!$isAssignedModerator && !has_permission('conduct_selection_interviews')) {
            platform_error(403, 'No tienes permisos para operar esta entrevista.', [
                'detailRows' => [
                    'Permiso requerido' => 'ser entrevistador asignado o tener conduct_selection_interviews',
                ],
            ]);
        }

        verify_csrf();

        return [$id, $userId, $appointment];
    }

    private function requireAnyPermission(array $permissions): void
    {
        require_auth();
        foreach ($permissions as $permission) {
            if (has_permission((string) $permission)) {
                return;
            }
        }

        platform_error(403, 'No tienes permisos para acceder a esta seccion.', [
            'detailRows' => [
                'Permisos requeridos' => implode(', ', $permissions),
            ],
        ]);
    }
}
