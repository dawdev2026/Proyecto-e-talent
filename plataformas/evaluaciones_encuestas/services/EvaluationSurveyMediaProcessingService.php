<?php
declare(strict_types=1);

final class EvaluationSurveyMediaProcessingService
{
    private Database $db;
    private string $storageRoot;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: database('evaluaciones_encuestas');
        $this->storageRoot = BASE_PATH . '/storage/evaluation-evidence';
    }

    public function enqueue(int $evidenceId): bool
    {
        if ($evidenceId <= 0) {
            return false;
        }

        return (bool) $this->db->transaction(function (Database $db) use ($evidenceId): bool {
            $evidence = $db->fetch('SELECT id, status FROM evaluation_survey_media_evidence WHERE id = ? LIMIT 1', [$evidenceId]);
            if (!$evidence || !in_array((string) ($evidence['status'] ?? ''), ['processing', 'saved'], true)) {
                return false;
            }
            $db->execute('INSERT INTO evaluation_survey_media_processing_jobs (evidence_id, status, attempts, last_error) VALUES (?, "queued", 0, NULL) ON DUPLICATE KEY UPDATE status="queued", attempts=0, locked_at=NULL, completed_at=NULL, last_error=NULL, updated_at=CURRENT_TIMESTAMP', [$evidenceId]);
            $db->execute('UPDATE evaluation_survey_media_evidence SET processing_status="queued", processing_error=NULL, processed_at=NULL, updated_at=NOW() WHERE id=?', [$evidenceId]);
            return true;
        });
    }

    public function processNext(int $maxAttempts = 3): bool
    {
        $maxAttempts = max(1, min(10, $maxAttempts));
        $job = MediaProcessingQueue::claimEvaluation($this->db, $maxAttempts);
        if (!$job) {
            return false;
        }

        try {
            $result = $this->inspectEvidence($job);
            $summary = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->db->transaction(function (Database $db) use ($job, $summary, $result): void {
                $changed = $db->execute('UPDATE evaluation_survey_media_processing_jobs SET status="completed", completed_at=NOW(), last_error=NULL, updated_at=NOW() WHERE id=? AND status="processing" AND attempts=? AND locked_at=?', [(int) $job['id'], (int) $job['attempts'], $job['locked_at']]);
                if ($changed !== 1) return;
                $db->execute('UPDATE evaluation_survey_media_evidence SET status="saved", file_size=?, sha256=?, processing_status="completed", processing_error=NULL, processing_summary_json=?, processed_at=NOW(), updated_at=NOW() WHERE id=?', [(int) ($result['file_size'] ?? 0), (string) ($result['sha256'] ?? ''), $summary, (int) $job['evidence_id']]);
            });
            return true;
        } catch (Throwable $exception) {
            $message = mb_substr($exception->getMessage(), 0, 500);
            $retry = (int) $job['attempts'] < $maxAttempts;
            $this->db->transaction(function (Database $db) use ($job, $message, $retry): void {
                $changed = $db->execute('UPDATE evaluation_survey_media_processing_jobs SET status=?, locked_at=NULL, last_error=?, updated_at=NOW() WHERE id=? AND status="processing" AND attempts=? AND locked_at=?', [$retry ? 'queued' : 'failed', $message, (int) $job['id'], (int) $job['attempts'], $job['locked_at']]);
                if ($changed !== 1) return;
                $db->execute('UPDATE evaluation_survey_media_evidence SET processing_status=?, processing_error=?, updated_at=NOW() WHERE id=?', [$retry ? 'queued' : 'failed', $message, (int) $job['evidence_id']]);
            });
            return true;
        }
    }

    /** Processes one evidence item from an administrative recovery action. */
    public function processEvidenceNow(int $evidenceId, int $maxAttempts = 3): array
    {
        if ($evidenceId <= 0) {
            return ['ok' => false, 'reason' => 'evidence_not_found'];
        }
        $maxAttempts = max(1, min(10, $maxAttempts));
        $job = $this->claimEvidence($evidenceId, $maxAttempts);
        if (!$job) {
            return ['ok' => false, 'reason' => 'job_not_available'];
        }

        try {
            $result = $this->inspectEvidence($job);
            $summary = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $committed = $this->db->transaction(function (Database $db) use ($job, $summary, $result): bool {
                $changed = $db->execute('UPDATE evaluation_survey_media_processing_jobs SET status="completed", completed_at=NOW(), last_error=NULL, updated_at=NOW() WHERE id=? AND status="processing" AND attempts=? AND locked_at=?', [(int) $job['id'], (int) $job['attempts'], $job['locked_at']]);
                if ($changed !== 1) return false;
                $db->execute('UPDATE evaluation_survey_media_evidence SET status="saved", file_size=?, sha256=?, processing_status="completed", processing_error=NULL, processing_summary_json=?, processed_at=NOW(), updated_at=NOW() WHERE id=?', [(int) ($result['file_size'] ?? 0), (string) ($result['sha256'] ?? ''), $summary, (int) $job['evidence_id']]);
                return true;
            });
            if (!$committed) return ['ok' => false, 'reason' => 'reservation_expired'];
            return ['ok' => true, 'status' => 'saved', 'file_size' => (int) ($result['file_size'] ?? 0)];
        } catch (Throwable $exception) {
            $message = mb_substr($exception->getMessage(), 0, 500);
            $retry = (int) $job['attempts'] < $maxAttempts;
            $this->db->transaction(function (Database $db) use ($job, $message, $retry): void {
                $changed = $db->execute('UPDATE evaluation_survey_media_processing_jobs SET status=?, locked_at=NULL, last_error=?, updated_at=NOW() WHERE id=? AND status="processing" AND attempts=? AND locked_at=?', [$retry ? 'queued' : 'failed', $message, (int) $job['id'], (int) $job['attempts'], $job['locked_at']]);
                if ($changed !== 1) return;
                $db->execute('UPDATE evaluation_survey_media_evidence SET processing_status=?, processing_error=?, updated_at=NOW() WHERE id=?', [$retry ? 'queued' : 'failed', $message, (int) $job['evidence_id']]);
            });
            return ['ok' => false, 'reason' => 'processing_failed', 'message' => $message, 'retryable' => $retry];
        }
    }

    private function claimEvidence(int $evidenceId, int $maxAttempts): ?array
    {
        return $this->db->retryableTransaction(function (Database $db) use ($evidenceId, $maxAttempts): ?array {
            $evidence = $db->fetch('SELECT id, status FROM evaluation_survey_media_evidence WHERE id=? LIMIT 1', [$evidenceId]);
            if (!$evidence || !in_array($evidence['status'], ['processing', 'saved'], true)) {
                return null;
            }
            // La recuperación manual puede reabrir un fallo, pero no retirar
            // la reserva vigente de otro worker ni reprocesar un trabajo terminado.
            $db->execute('
                INSERT INTO evaluation_survey_media_processing_jobs (evidence_id, status, attempts)
                VALUES (?, "queued", 0)
                ON DUPLICATE KEY UPDATE evidence_id = VALUES(evidence_id)
            ', [$evidenceId]);
            $db->execute('
                UPDATE evaluation_survey_media_processing_jobs
                SET status="queued", attempts=0, locked_at=NULL, completed_at=NULL, last_error=NULL
                WHERE evidence_id=? AND (
                    status="failed" OR (status="queued" AND attempts>=?)
                    OR (status="processing" AND locked_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE))
                )
            ', [$evidenceId, $maxAttempts]);
            $changed = $db->execute('
                UPDATE evaluation_survey_media_processing_jobs
                SET status="processing", attempts=attempts+1, locked_at=NOW(),
                    started_at=COALESCE(started_at,NOW()), updated_at=NOW()
                WHERE evidence_id=? AND status="queued" AND attempts < ?
            ', [$evidenceId, $maxAttempts]);
            if (!$changed) {
                return null;
            }
            return $db->fetch('
                SELECT j.id, j.evidence_id, j.attempts, j.locked_at, e.storage_key, e.file_size,
                       e.sha256, e.mime_type, e.status AS evidence_status
                FROM evaluation_survey_media_processing_jobs j
                JOIN evaluation_survey_media_evidence e ON e.id=j.evidence_id
                WHERE j.evidence_id=? FOR UPDATE
            ', [$evidenceId]);
        });
    }

    private function inspectEvidence(array $job): array
    {
        if (!in_array((string) ($job['evidence_status'] ?? ''), ['processing', 'saved'], true)) {
            throw new RuntimeException('La evidencia no está en estado guardado.');
        }
        $relative = ltrim(str_replace('..', '', (string) ($job['storage_key'] ?? '')), '/');
        $path = $this->storageRoot . '/' . $relative;
        if ($relative === '') {
            throw new RuntimeException('La evidencia no tiene una ruta de almacenamiento válida.');
        }
        $verified = null;
        if (ProgressiveMedia::isStream($relative)) {
            $verified = ProgressiveMedia::publish($this->db, false, (int) $job['evidence_id'], $this->storageRoot, $relative);
        } else if (!is_file($path)) {
            $this->consolidateChunks($job, $path);
        }
        $size = (int) filesize($path);
        $sha256 = $verified['sha256'] ?? (hash_file('sha256', $path) ?: '');
        if ($size <= 0 || ($job['file_size'] !== null && $size !== (int) $job['file_size']) || ($job['sha256'] && !hash_equals((string) $job['sha256'], $sha256))) {
            throw new RuntimeException('La integridad del archivo audiovisual no coincide con sus metadatos.');
        }
        if (!$this->looksLikeMedia($path, (string) ($job['mime_type'] ?? ''))) {
            throw new RuntimeException('La evidencia no tiene un contenedor audiovisual válido.');
        }
        $chunks = $this->db->fetch('SELECT COUNT(*) AS total, COALESCE(SUM(size_bytes), 0) AS bytes FROM evaluation_survey_media_chunks WHERE evidence_id=?', [(int) $job['evidence_id']]) ?: [];
        if ((int) ($chunks['bytes'] ?? 0) !== $size) {
            throw new RuntimeException('El tamaño consolidado no coincide con los fragmentos recibidos.');
        }
        $risks = $this->db->fetch('SELECT COUNT(*) AS total, SUM(severity="risk") AS risk_total, SUM(severity="attention") AS attention_total, SUM(severity="info") AS info_total FROM evaluation_survey_media_risk_events WHERE evidence_id=?', [(int) $job['evidence_id']]) ?: [];
        return [
            'processor' => 'mediarecorder_metadata_risk_v1',
            'provider' => 'browser_media_recorder',
            'mime_type' => (string) ($job['mime_type'] ?? ''),
            'file_size' => $size,
            'sha256' => $sha256,
            'chunks_total' => (int) ($chunks['total'] ?? 0),
            'chunks_bytes' => (int) ($chunks['bytes'] ?? 0),
            'risk_events_total' => (int) ($risks['total'] ?? 0),
            'risk_events' => [
                'risk' => (int) ($risks['risk_total'] ?? 0),
                'attention' => (int) ($risks['attention_total'] ?? 0),
                'info' => (int) ($risks['info_total'] ?? 0),
            ],
            // Daily pertenece exclusivamente al modulo de entrevistas. Este
            // worker procesa archivos MediaRecorder de evaluaciones y no llama
            // APIs de entrevistas ni intenta convertir el archivo mediante el
            // sistema operativo.
            'transcription' => ['status' => 'not_applicable', 'provider' => 'evaluation_mediarecorder'],
        ];
    }

    private function consolidateChunks(array $job, string $path): void
    {
        $chunks = $this->db->fetchAll('SELECT chunk_number, storage_key FROM evaluation_survey_media_chunks WHERE evidence_id=? ORDER BY chunk_number ASC', [(int) $job['evidence_id']]);
        if (!$chunks) {
            throw new RuntimeException('No se encontraron fragmentos para consolidar.');
        }
        $this->ensureDirectory(dirname($path));
        $partial = $path . '.part-' . bin2hex(random_bytes(12));
        $output = fopen($partial, 'xb');
        if ($output === false) {
            throw new RuntimeException('No se pudo abrir el archivo temporal audiovisual.');
        }
        try {
            $expected = 0;
            try {
                foreach ($chunks as $chunk) {
                    if ((int) $chunk['chunk_number'] !== $expected) {
                        throw new RuntimeException('Falta un fragmento audiovisual.');
                    }
                    $input = fopen($this->absolutePath((string) $chunk['storage_key']), 'rb');
                    if ($input === false) {
                        throw new RuntimeException('No se pudo leer un fragmento audiovisual.');
                    }
                    try {
                        while (!feof($input)) {
                            $buffer = fread($input, 1024 * 1024);
                            if ($buffer === false) throw new RuntimeException('No se pudo leer un fragmento audiovisual.');
                            if ($buffer === '') break;
                            $written = fwrite($output, $buffer);
                            if ($written !== strlen($buffer)) throw new RuntimeException('No se pudo consolidar la evidencia audiovisual.');
                        }
                    } finally {
                        fclose($input);
                    }
                    $expected++;
                }
            } finally {
                fclose($output);
            }
            $this->publishConsolidated($job, $partial, $path);
        } finally {
            if (is_file($partial)) @unlink($partial);
        }
    }

    private function publishConsolidated(array $job, string $partial, string $path): void
    {
        $published = $this->db->transaction(static function (Database $db) use ($job, $partial, $path): bool {
            $current = $db->fetch('SELECT status, attempts, locked_at FROM evaluation_survey_media_processing_jobs WHERE id=? FOR UPDATE', [(int) $job['id']]);
            if (!$current || $current['status'] !== 'processing' || (int) $current['attempts'] !== (int) $job['attempts'] || (string) $current['locked_at'] !== (string) $job['locked_at']) return false;
            if (is_link($path)) throw new RuntimeException('El destino audiovisual requiere revisión administrativa.');
            if (file_exists($path)) {
                $existing = is_file($path) ? hash_file('sha256', $path) : false;
                $candidate = hash_file('sha256', $partial);
                if (!is_string($existing) || !is_string($candidate) || !hash_equals($existing, $candidate)) throw new RuntimeException('Ya existe una evidencia diferente; requiere revisión administrativa.');
            } elseif (!rename($partial, $path)) throw new RuntimeException('No se pudo publicar la evidencia audiovisual consolidada.');
            return true;
        });
        if (!$published) throw new RuntimeException('La reserva audiovisual cambió antes de publicar.');
    }

    private function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('No se pudo preparar el almacenamiento audiovisual.');
        }
    }

    private function looksLikeMedia(string $path, string $mime): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $header = fread($handle, 16);
        fclose($handle);
        return is_string($header) && ((strpos($mime, 'webm') !== false && substr($header, 0, 4) === "\x1A\x45\xDF\xA3") || (strpos($mime, 'mp4') !== false && strpos($header, 'ftyp') !== false));
    }

    private function absolutePath(string $relative): string
    {
        return $this->storageRoot . '/' . ltrim(str_replace('..', '', $relative), '/');
    }
}
