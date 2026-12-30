<?php
declare(strict_types=1);

final class ReportBatchService
{
    private Database $db;
    private Database $testsDb;
    private string $coreSchema;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: database('core');
        $this->testsDb = database('tests');
        $this->coreSchema = database_identifier('core');
    }

    public function queue(int $reportId, int $companyId, ?int $processId, string $format, int $requestedBy, array $userIds): int
    {
        if ($format !== 'pdf') {
            throw new InvalidArgumentException('Los lotes masivos solo están disponibles en formato PDF.');
        }
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn(int $id): bool => $id > 0)));
        if (!$userIds) {
            throw new InvalidArgumentException('El lote debe contener al menos un usuario.');
        }
        $this->assertUsersBelongToCompany($companyId, $userIds, $processId);
        return $this->db->transaction(function () use ($reportId, $companyId, $processId, $format, $requestedBy, $userIds): int {
            $batchId = $this->db->insert(
                'INSERT INTO report_generation_batches (report_id, company_id, process_id, requested_by, format, total_items) VALUES (?, ?, ?, ?, ?, ?)',
                [$reportId, $companyId, $processId ?: null, $requestedBy, $format, count($userIds)]
            );
            foreach (array_chunk($userIds, 500) as $chunk) {
                $params = [];
                foreach ($chunk as $userId) {
                    $params[] = $batchId;
                    $params[] = $userId;
                }
                $this->db->execute(
                    'INSERT INTO report_generation_batch_items (batch_id, user_id) VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?)')),
                    $params
                );
            }
            return $batchId;
        });
    }

    public function status(int $batchId): ?array
    {
        return $this->db->fetch(
            'SELECT b.*, r.name AS report_name, c.name AS company_name,
                    SUM(i.status = \'completed\') AS completed_items,
                    SUM(i.status = \'failed\') AS failed_items,
                    SUM(i.status = \'processing\') AS processing_items
             FROM report_generation_batches b
             INNER JOIN report_definitions r ON r.id = b.report_id
             INNER JOIN companies c ON c.id = b.company_id
             LEFT JOIN report_generation_batch_items i ON i.batch_id = b.id
             WHERE b.id = ?
             GROUP BY b.id
             LIMIT 1',
            [$batchId]
        );
    }

    public function processNext(int $maxAttempts = 3): bool
    {
        $item = $this->claimNext($maxAttempts);
        if (!$item) {
            return false;
        }

        try {
            if ((string) $item['format'] !== 'pdf') {
                throw new RuntimeException('El worker masivo actualmente procesa PDF.');
            }

            $report = (new ReportDefinitionModel())->find((int) $item['report_id']);
            if (!$report || (string) ($report['status'] ?? '') !== 'active') {
                throw new RuntimeException('El informe no está disponible.');
            }

            $execution = (new ReportMarkdownInterpreter())->execute(
                (string) ($report['markdown_content'] ?? ''),
                (int) $item['process_id'],
                (int) $item['user_id'],
                (int) $item['company_id']
            );
            if (empty($execution['available'])) {
                throw new RuntimeException((string) ($execution['message'] ?? 'El informe no está disponible para este postulante.'));
            }

            $pdf = (new ReportDocumentRenderer())->renderPdf($execution);
            $batchDir = BASE_PATH . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'report_batches' . DIRECTORY_SEPARATOR . (string) $item['batch_id'];
            $pdfDir = $batchDir . DIRECTORY_SEPARATOR . 'pdf';
            if (!is_dir($pdfDir) && !mkdir($pdfDir, 0775, true)) {
                throw new RuntimeException('No se pudo crear el almacenamiento temporal del lote.');
            }

            $filename = $this->safeFilename((string) ($execution['payload']['candidate']['rut'] ?? 'postulante')) . '_' . (int) $item['user_id'] . '.pdf';
            $absolutePath = $pdfDir . DIRECTORY_SEPARATOR . $filename;
            $temporaryPath = $absolutePath . '.part-' . bin2hex(random_bytes(12));
            $output = fopen($temporaryPath, 'xb');
            if ($output === false) throw new RuntimeException('No se pudo abrir el PDF temporal.');
            try {
                try {
                    $size = strlen($pdf);
                    $written = 0;
                    if ($size === 0) throw new RuntimeException('El PDF generado está vacío.');
                    while ($written < $size) {
                        $count = fwrite($output, substr($pdf, $written));
                        if ($count === false || $count === 0) throw new RuntimeException('No se pudo guardar el PDF temporal.');
                        $written += $count;
                    }
                } finally {
                    fclose($output);
                }
                $relativeKey = 'report_batches/' . (int) $item['batch_id'] . '/pdf/' . $filename;
                // La reserva se verifica antes de publicar: un worker tardío no
                // puede reemplazar el archivo de un resultado ya finalizado.
                $published = $this->db->transaction(function (Database $db) use ($item, $temporaryPath, $absolutePath, $relativeKey, $pdf): bool {
                    $current = $db->fetch('SELECT status, attempts, locked_at FROM report_generation_batch_items WHERE id = ? FOR UPDATE', [(int) $item['id']]);
                    if (!$current || $current['status'] !== 'processing' || (int) $current['attempts'] !== (int) $item['attempts'] || (string) $current['locked_at'] !== (string) $item['locked_at']) return false;
                    if (is_link($absolutePath)) throw new RuntimeException('El destino de informe requiere revisión administrativa.');
                    if (file_exists($absolutePath)) {
                        $existing = is_file($absolutePath) ? hash_file('sha256', $absolutePath) : false;
                        if (!is_string($existing) || !hash_equals($existing, hash('sha256', $pdf))) {
                            throw new RuntimeException('Ya existe un informe diferente; requiere revisión administrativa.');
                        }
                    } elseif (!rename($temporaryPath, $absolutePath)) {
                        throw new RuntimeException('No se pudo publicar el PDF temporal.');
                    }
                    $size = filesize($absolutePath);
                    if ($size === false) throw new RuntimeException('No se pudo verificar el PDF publicado.');
                    $changed = $db->execute(
                        'UPDATE report_generation_batch_items SET status = "completed", storage_key = ?, mime_type = ?, file_size = ?, completed_at = CURRENT_TIMESTAMP, locked_at = NULL WHERE id = ? AND status = "processing" AND attempts = ? AND locked_at = ?',
                        [$relativeKey, 'application/pdf', $size, (int) $item['id'], (int) $item['attempts'], $item['locked_at']]
                    );
                    if ($changed !== 1) throw new RuntimeException('La reserva de informe cambió antes de finalizar.');
                    return true;
                });
                if ($published) $this->refreshBatch((int) $item['batch_id']);
            } finally {
                if (is_file($temporaryPath)) @unlink($temporaryPath);
            }
            return true;
        } catch (Throwable $exception) {
            $this->failItem((int) $item['id'], (int) $item['attempts'], (string) $item['locked_at'], (string) $exception->getMessage(), (int) $item['attempts'] < $maxAttempts);
            return true;
        }
    }

    private function claimNext(int $maxAttempts): ?array
    {
        // Los intentos agotados requieren revisión; no crear un cuarto intento.
        $expired = $this->db->fetchAll('SELECT id, batch_id FROM report_generation_batch_items WHERE status = "processing" AND locked_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE) AND attempts >= ? ORDER BY id LIMIT 10', [$maxAttempts]);
        foreach ($expired as $row) {
            $this->db->retryableTransaction(function (Database $db) use ($row, $maxAttempts): void {
                $changed = $db->execute(
                    'UPDATE report_generation_batch_items SET status = "failed", locked_at = NULL, error_message = ? WHERE id = ? AND status = "processing" AND locked_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE) AND attempts >= ?',
                    ['La reserva de procesamiento venció al agotarse los intentos. Requiere revisión administrativa.', (int) $row['id'], $maxAttempts]
                );
                if ($changed === 1) {
                    $this->refreshBatch((int) $row['batch_id']);
                }
            });
        }
        $this->db->execute('UPDATE report_generation_batch_items SET status = "queued", locked_at = NULL WHERE status = "processing" AND locked_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE) AND attempts < ?', [$maxAttempts]);
        $item = $this->db->fetch(
            'SELECT i.*, b.report_id, b.company_id, b.process_id, b.format
             FROM report_generation_batch_items i
             INNER JOIN report_generation_batches b ON b.id = i.batch_id
             WHERE i.status = "queued" AND i.attempts < ? AND b.status IN ("queued", "running")
             ORDER BY i.created_at ASC, i.id ASC LIMIT 1',
            [$maxAttempts]
        );
        if (!$item) {
            return null;
        }

        $changed = $this->db->execute(
            'UPDATE report_generation_batch_items SET status = "processing", attempts = attempts + 1, locked_at = NOW(), started_at = COALESCE(started_at, NOW()) WHERE id = ? AND status = "queued" AND attempts < ?',
            [(int) $item['id'], $maxAttempts]
        );
        if ($changed !== 1) {
            return null;
        }

        $this->db->execute('UPDATE report_generation_batches SET status = "running", started_at = COALESCE(started_at, CURRENT_TIMESTAMP) WHERE id = ? AND status = "queued"', [(int) $item['batch_id']]);
        $item['attempts'] = (int) $item['attempts'] + 1;
        $lease = $this->db->fetch('SELECT locked_at FROM report_generation_batch_items WHERE id = ? AND status = "processing" AND attempts = ?', [(int) $item['id'], $item['attempts']]);
        if (!$lease || empty($lease['locked_at'])) return null;
        $item['locked_at'] = $lease['locked_at'];
        return $item;
    }

    private function failItem(int $itemId, int $attempt, string $lockedAt, string $error, bool $retry): void
    {
        $changed = $this->db->execute(
            'UPDATE report_generation_batch_items SET status = ?, error_message = ?, locked_at = NULL WHERE id = ? AND status = "processing" AND attempts = ? AND locked_at = ?',
            [$retry ? 'queued' : 'failed', mb_substr($error, 0, 500), $itemId, $attempt, $lockedAt]
        );
        if ($changed !== 1) return;
        $item = $this->db->fetch('SELECT batch_id FROM report_generation_batch_items WHERE id = ? LIMIT 1', [$itemId]);
        if (!$retry && $item) {
            $this->refreshBatch((int) $item['batch_id']);
        }
    }

    private function refreshBatch(int $batchId): void
    {
        $counts = $this->db->fetch('SELECT SUM(status = "queued") AS queued_items, SUM(status = "processing") AS processing_items, SUM(status = "completed") AS completed_items, SUM(status = "failed") AS failed_items FROM report_generation_batch_items WHERE batch_id = ?', [$batchId]) ?: [];
        $queued = (int) ($counts['queued_items'] ?? 0);
        $processing = (int) ($counts['processing_items'] ?? 0);
        $completed = (int) ($counts['completed_items'] ?? 0);
        $failed = (int) ($counts['failed_items'] ?? 0);
        $batch = $this->db->fetch('SELECT total_items, status FROM report_generation_batches WHERE id = ? LIMIT 1', [$batchId]);
        if (!$batch || $queued > 0 || $processing > 0) {
            $this->db->execute('UPDATE report_generation_batches SET completed_items = ?, failed_items = ? WHERE id = ?', [$completed, $failed, $batchId]);
            return;
        }

        // Un lote con un elemento fallido nunca debe producir un ZIP final.
        // También evita efectos de archivo durante la transacción de reservas.
        if ($failed === 0 && $completed === (int) $batch['total_items']) {
            $this->createZip($batchId);
            return;
        }
        $this->db->execute('UPDATE report_generation_batches SET status = "failed", completed_items = ?, failed_items = ?, completed_at = CURRENT_TIMESTAMP WHERE id = ?', [$completed, $failed, $batchId]);
    }

    private function createZip(int $batchId): void
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('ZipArchive no está disponible.');
        }
        $batchDir = BASE_PATH . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'report_batches' . DIRECTORY_SEPARATOR . $batchId;
        $zipFilename = 'reportes_' . $batchId . '.zip';
        $zipPath = $batchDir . DIRECTORY_SEPARATOR . $zipFilename;
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el ZIP del lote.');
        }
        foreach ($this->db->fetchAll('SELECT storage_key FROM report_generation_batch_items WHERE batch_id = ? AND status = "completed"', [$batchId]) as $item) {
            $absolute = BASE_PATH . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . (string) $item['storage_key'];
            if (is_file($absolute)) {
                $zip->addFile($absolute, basename($absolute));
            }
        }
        $zip->close();
        $token = bin2hex(random_bytes(32));
        $this->db->execute('UPDATE report_generation_batches SET status = "completed", completed_items = total_items, storage_key = ?, zip_filename = ?, download_token = ?, expires_at = DATE_ADD(CURRENT_DATE, INTERVAL 1 DAY), completed_at = CURRENT_TIMESTAMP WHERE id = ?', ['report_batches/' . $batchId . '/' . $zipFilename, $zipFilename, $token, $batchId]);
    }

    private function safeFilename(string $value): string
    {
        $value = strtoupper(trim($value));
        $value = preg_replace('/[^A-Z0-9_-]+/', '_', $value) ?: 'POSTULANTE';
        return trim($value, '_-') ?: 'POSTULANTE';
    }

    private function assertUsersBelongToCompany(int $companyId, array $userIds, ?int $processId): void
    {
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $params = array_merge([$companyId], $userIds);
        $sql = "SELECT COUNT(*) AS total FROM users WHERE company_id = ? AND is_active = 1 AND id IN ({$placeholders})";
        if ($processId) {
            $sql = "SELECT COUNT(DISTINCT pu.user_id) AS total
                    FROM test_process_users pu
                    INNER JOIN {$this->coreSchema}.users u ON u.id = pu.user_id AND u.company_id = ? AND u.is_active = 1
                    WHERE pu.process_id = ? AND pu.user_id IN ({$placeholders})";
            $params = array_merge([$companyId, $processId], $userIds);
        }
        $row = $processId ? $this->testsDb->fetch($sql, $params) : $this->db->fetch($sql, $params);
        if ((int) ($row['total'] ?? 0) !== count($userIds)) {
            throw new InvalidArgumentException('Todos los usuarios del lote deben pertenecer a la empresa y proceso indicados.');
        }
    }
}
