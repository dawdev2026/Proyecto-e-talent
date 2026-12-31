<?php
declare(strict_types=1);

/** Reserva de trabajos compatible con MySQL 5.7, sin bloquear el rango de la cola. */
final class MediaProcessingQueue
{
    public static function claimTest(Database $db, int $maxAttempts): ?array
    {
        return self::claim($db, 'test_media', $maxAttempts);
    }

    public static function claimEvaluation(Database $db, int $maxAttempts): ?array
    {
        return self::claim($db, 'evaluation_survey_media', $maxAttempts);
    }

    private static function claim(Database $db, string $prefix, int $maxAttempts): ?array
    {
        $jobs = $prefix . '_processing_jobs';
        $evidence = $prefix . '_evidence';
        // Una reserva vencida en el último intento ya no puede reclamarse.
        // Registrar el fallo sin alterar archivos ni respuestas del postulante.
        $expired = $db->fetchAll(
            "SELECT id, evidence_id FROM $jobs WHERE status = 'processing' AND locked_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE) AND attempts >= ? ORDER BY id LIMIT 10",
            [$maxAttempts]
        );
        foreach ($expired as $row) {
            $db->retryableTransaction(static function (Database $db) use ($jobs, $evidence, $row, $maxAttempts): void {
                $message = 'La reserva de procesamiento venció al agotarse los intentos. Requiere revisión administrativa.';
                $changed = $db->execute(
                    "UPDATE $jobs SET status = 'failed', locked_at = NULL, last_error = ?, updated_at = NOW() WHERE id = ? AND status = 'processing' AND locked_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE) AND attempts >= ?",
                    [$message, (int) $row['id'], $maxAttempts]
                );
                if ($changed === 1) {
                    $db->execute(
                        "UPDATE $evidence SET processing_status = 'failed', processing_error = ?, updated_at = NOW() WHERE id = ?",
                        [$message, (int) $row['evidence_id']]
                    );
                }
            });
        }
        $eligible = '(status = "queued" OR (status = "processing" AND locked_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)))';
        // La lista es orientativa. Si otro worker gana la reserva, intentar el
        // siguiente candidato sin esperar a que procese el archivo.
        $candidates = $db->fetchAll(
            "SELECT id FROM $jobs WHERE $eligible AND attempts < ? ORDER BY id LIMIT 5",
            [$maxAttempts]
        );
        foreach ($candidates as $candidate) {
            $id = (int) $candidate['id'];
            $job = $db->retryableTransaction(static function (Database $db) use ($jobs, $evidence, $eligible, $id, $maxAttempts): ?array {
                // La condición se revalida al tomar el bloqueo por clave primaria.
                // El contador devuelto ya incluye este intento.
                $changed = $db->execute(
                    "UPDATE $jobs SET status = 'processing', attempts = attempts + 1,
                        locked_at = NOW(), started_at = COALESCE(started_at, NOW()), updated_at = NOW()
                     WHERE id = ? AND $eligible AND attempts < ?",
                    [$id, $maxAttempts]
                );
                if (!$changed) {
                    return null;
                }
                $row = $db->fetch(
                    "SELECT j.id, j.evidence_id, j.attempts, j.locked_at, e.storage_key, e.file_size,
                            e.sha256, e.mime_type, e.status AS evidence_status
                     FROM $jobs j JOIN $evidence e ON e.id = j.evidence_id WHERE j.id = ?",
                    [$id]
                );
                if (!$row) {
                    throw new RuntimeException('El trabajo no tiene evidencia audiovisual asociada.');
                }
                return $row;
            });
            if ($job !== null) {
                return $job;
            }
        }
        return null;
    }
}
