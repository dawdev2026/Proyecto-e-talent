<?php
declare(strict_types=1);

/**
 * Un manifiesto SQL por segmento. El offset confirmado está en uploaded_bytes.
 * Los clientes anteriores siguen enviando multipart y el número de fragmento.
 */
final class ProgressiveMedia
{
    public static function enabled(): bool
    {
        return getenv('APP_ENV') === 'local' && getenv('MEDIA_PROGRESSIVE') === '1';
    }

    public static function outbox(Database $db, bool $test, int $parent, array $evidence): array
    {
        if (!self::enabled()) {
            return [];
        }
        $user = current_user();
        $id = (int) $evidence['id'];
        if (!$user || (int) $evidence['user_id'] !== (int) $user['id']) {
            throw new RuntimeException('La evidencia pertenece a otra sesión.');
        }
        if (MediaContinuity::enabled()) {
            [$key, $scope] = MediaContinuity::initialize($test, $parent, $id);
        } else {
            $_SESSION['av_secret'] ??= random_bytes(32);
            $context = implode('/', [$user['company_id'], $user['id'], $test ? 'test' : 'evaluation', $parent, $id]);
            $key = hash_hmac('sha256', $context, $_SESSION['av_secret'], true);
            $scope = hash('sha256', $key);
        }
        $table = $test ? 'test_screen_captures' : 'evaluation_survey_screen_captures';
        $column = $test ? 'session_id' : 'attempt_id';
        $captures = $db->fetch("SELECT MAX(capture_number) AS last_number, MAX(evidence_id=?) AS started
            FROM $table WHERE $column=?", [$id, $parent]);
        $offset = (int) ($evidence['uploaded_bytes'] ?? 0);
        header('Cache-Control: no-store');
        return ['outbox' => [
            'scope' => $scope, 'key' => base64_encode($key),
            'offset' => $offset, 'started' => $offset > 0 || !empty($captures['started']),
            'recovery' => MediaContinuity::enabled() ? MediaContinuity::envelope($key, $scope) : null,
            'firstCapture' => $test ? 0 : (int) ($captures['last_number'] ?? -1) + 1,
        ]];
    }

    /** La deduplicación comparte solo bytes, nunca eventos ni referencias entre usuarios. */
    public static function capture(Database $db, bool $test, string $root, int $company, int $user,
        int $parent, int $id, string $state, string $source, int $number, string $tmp, string $mime,
        ?int $question, ?int $block, string $event, ?int $capturedAt): array
    {
        if ($company < 1 || $user < 1 || $id < 1 || $parent < 1 || $number < 0) {
            return self::failed('invalid_media_session');
        }
        $table = $test ? 'test_screen_captures' : 'evaluation_survey_screen_captures';
        $lookup = $test ? 'evidence_id' : 'attempt_id';
        $details = $test ? 'item_id,block_number' : 'question_id AS item_id,NULL AS block_number';
        $old = $db->fetch("SELECT evidence_id,storage_key,sha256,capture_source,event_type,$details
            FROM $table WHERE $lookup=? AND capture_number=? LIMIT 1", [$test ? $id : $parent, $number]);
        $hash = hash_file('sha256', $tmp);
        $event = substr(preg_replace('/[^a-z0-9_]/', '', strtolower($event)) ?: 'periodic', 0, 80);
        if (!$hash) {
            return self::failed('invalid_screen_capture');
        }
        $ack = ['ok' => true, 'capture_number' => $number, 'sha256' => $hash, 'source' => $source];
        if ($old) {
            $path = $root . '/' . $old['storage_key'];
            if ((int) $old['evidence_id'] !== $id || $old['capture_source'] !== $source
                || $old['event_type'] !== $event || (int) $old['item_id'] !== (int) $question
                || (int) $old['block_number'] !== (int) $block || $old['sha256'] !== $hash
                || !is_file($path) || hash_file('sha256', $path) !== $hash) {
                return self::failed('capture_conflict');
            }
            return $ack + ['duplicate' => true];
        }
        if (!in_array($state, ['recording', 'uploading'], true)) {
            return self::failed('evidence_closed');
        }
        $filename = getenv('MEDIA_DEDUP') === '1' ? $hash : 'capture-' . $number . '-' . $hash;
        $key = ($test ? 'sessions/' : 'attempts/') . $parent . '/company-' . $company
            . '/user-' . $user . '/evidence-' . $id . '/screens/' . $filename
            . ($mime === 'image/webp' ? '.webp' : '.jpg');
        $path = $root . '/' . $key;
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            return self::failed('screen_capture_storage_failed');
        }
        $size = filesize($tmp);
        if (!is_file($path)) {
            $partial = $path . '.pending';
            if (!move_uploaded_file($tmp, $partial) || hash_file('sha256', $partial) !== $hash
                || !rename($partial, $path)) {
                return self::failed('screen_capture_storage_failed');
            }
        } elseif (filesize($path) !== $size || hash_file('sha256', $path) !== $hash) {
            return self::failed('capture_conflict');
        }
        $columns = $test ? 'session_id,evidence_id,capture_source,capture_number,item_id,block_number'
            : 'attempt_id,evidence_id,capture_source,capture_number,question_id';
        $params = [$parent, $id, $source, $number, $question ?: null];
        if ($test) {
            $params[] = $block ?: null;
        }
        $now = time();
        $instant = $capturedAt !== null && $capturedAt >= $now - 300 && $capturedAt <= $now ? $capturedAt : $now;
        array_push($params, $event, $mime, $key, $size, $hash, date('Y-m-d H:i:s', $instant));
        $values = implode(',', array_fill(0, count($params), '?'));
        // Si falla SQL, la imagen puede estar compartida. El inventario detecta huérfanos.
        $db->execute("INSERT INTO $table ($columns,event_type,mime_type,storage_key,file_size,sha256,captured_at)
            VALUES ($values)", $params);
        return $ack + ['duplicate' => false];
    }

    public static function isStream(string $key): bool
    {
        return (bool) preg_match('~^(sessions|attempts)/[1-9][0-9]*/company-[1-9][0-9]*/user-[1-9][0-9]*/stream-[1-9][0-9]*\.(webm|mp4)$~D', $key);
    }

    private static function failed(string $reason, int $offset = 0): array
    {
        return ['ok' => false, 'reason' => $reason, 'offset' => $offset];
    }

    /** null selecciona el receptor anterior para una carga ya iniciada. */
    public static function receive(Database $db, bool $test, string $root, int $parent, int $user,
        int $company, int $id, int $number, string $tmp, string $mime, int $chunkLimit, int $totalLimit,
        ?int $clientOffset): ?array
    {
        if ($company <= 0 || $user <= 0 || $parent <= 0 || $id <= 0 || $number < 0) {
            return self::failed('invalid_media_session');
        }
        $type = strtolower(trim(explode(';', $mime)[0]));
        if (!in_array($type, ['video/webm', 'video/mp4'], true)) {
            return self::failed('unsupported_media_type');
        }
        $size = filesize($tmp);
        if (!$size || $size > $chunkLimit) {
            return self::failed('chunk_too_large');
        }
        $hash = hash_file('sha256', $tmp);
        if (!$hash) {
            return self::failed('chunk_read_failed');
        }
        $prefix = $test ? 'test_media' : 'evaluation_survey_media';
        $column = $test ? 'session_id' : 'attempt_id';
        $key = ($test ? 'sessions/' : 'attempts/') . $parent . '/company-' . $company
            . '/user-' . $user . '/stream-' . $id . ($type === 'video/mp4' ? '.mp4' : '.webm');
        $path = $root . '/' . $key;
        return $db->transaction(static function (Database $db) use (
            $id, $prefix, $column, $user, $parent, $number, $size, $hash, $key, $path, $tmp,
            $totalLimit, $mime, $clientOffset
        ): ?array {
            $row = $db->fetch("SELECT status, uploaded_bytes FROM {$prefix}_evidence
                WHERE id=? AND user_id=? AND $column=? FOR UPDATE", [$id, $user, $parent]);
            if (!$row) {
                return self::failed('evidence_not_found');
            }
            $offset = (int) $row['uploaded_bytes'];
            $last = $db->fetch("SELECT chunk_number, storage_key FROM {$prefix}_chunks
                WHERE evidence_id=? ORDER BY chunk_number DESC LIMIT 1", [$id]);
            if ($last && !self::isStream($last['storage_key'])) {
                return in_array($row['status'], ['uploading','recording'], true) ? null : self::failed('evidence_closed');
            }
            if (!$last && !self::enabled()) {
                return null;
            }
            if ($last && $key !== $last['storage_key']) {
                return self::failed('segment_mismatch', $offset);
            }
            $next = $last ? (int) $last['chunk_number'] + 1 : 0;
            $ack = ['ok' => true, 'chunk_number' => $number, 'size_bytes' => $size, 'sha256' => $hash];
            if ($number < $next) {
                $old = $db->fetch("SELECT size_bytes, sha256 FROM {$prefix}_chunks
                    WHERE evidence_id=? AND chunk_number=?", [$id, $number]);
                $stored = is_file($path) ? $path : $path . '.upload';
                if (!$old || (int) $old['size_bytes'] !== $size || !hash_equals($old['sha256'], $hash)
                    || !is_file($stored) || filesize($stored) < $offset) {
                    return self::failed('chunk_conflict', $offset);
                }
                return $ack + ['offset' => $offset, 'next_chunk' => $next, 'duplicate' => true];
            }
            if (!in_array($row['status'], ['recording','uploading'], true) || is_file($path)) {
                return self::failed('evidence_closed', $offset);
            }
            if ($number !== $next || ($clientOffset !== null && $clientOffset !== $offset)) {
                return self::failed('offset_mismatch', $offset) + ['next_chunk' => $next];
            }
            if ($offset + $size > $totalLimit) {
                return self::failed('evidence_too_large', $offset);
            }
            $dir = dirname($path);
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
                return self::failed('chunk_storage_failed', $offset);
            }
            $file = fopen($path . '.upload', 'c+b');
            if (!$file) {
                return self::failed('chunk_storage_failed', $offset);
            }
            try {
                if (!flock($file, LOCK_EX)) {
                    return self::failed('chunk_storage_failed', $offset);
                }
                $length = (int) fstat($file)['size'];
                // Solo descartar la cola de una escritura que nunca llegó a commit.
                if ($length < $offset || ($length > $offset && !ftruncate($file, $offset))
                    || fseek($file, $offset) !== 0) {
                    return self::failed('segment_inconsistent', $offset);
                }
                $input = fopen($tmp, 'rb');
                if (!$input) {
                    return self::failed('chunk_read_failed', $offset);
                }
                try {
                    if (stream_copy_to_stream($input, $file) !== $size || !fflush($file)
                        || (function_exists('fsync') && !fsync($file))) {
                        return self::failed('chunk_storage_failed', $offset);
                    }
                } finally {
                    fclose($input);
                }
                $db->execute("INSERT INTO {$prefix}_chunks
                    (evidence_id, chunk_number, storage_key, size_bytes, sha256) VALUES (?,?,?,?,?)",
                    [$id, $number, $key, $size, $hash]);
                $db->execute("UPDATE {$prefix}_evidence SET uploaded_bytes=?, status='uploading', mime_type=?,
                    recording_started_at=COALESCE(recording_started_at,NOW()),
                    upload_started_at=COALESCE(upload_started_at,NOW()), updated_at=NOW() WHERE id=?",
                    [$offset + $size, $mime, $id]);
            } finally {
                fclose($file);
            }
            return $ack + ['offset' => $offset + $size, 'next_chunk' => $next + 1, 'duplicate' => false];
        });
    }

    /** Comprobar el manifiesto en una sola lectura antes de publicar o recuperar. */
    public static function publish(Database $db, bool $test, int $id, string $root, string $key, bool $partial = false): array
    {
        $prefix = $test ? 'test_media' : 'evaluation_survey_media';
        if (!self::isStream($key)) {
            throw new RuntimeException('Identificador de segmento inválido.');
        }
        $chunks = $db->fetchAll("SELECT chunk_number, size_bytes, sha256, storage_key FROM {$prefix}_chunks
            WHERE evidence_id=? ORDER BY chunk_number", [$id]);
        $path = $root . '/' . $key;
        $source = is_file($path) ? $path : $path . '.upload';
        if (!$chunks || !($input = fopen($source, 'rb'))) {
            throw new RuntimeException('Falta el segmento o su manifiesto.');
        }
        $digest = hash_init('sha256');
        $size = 0;
        try {
            if (!flock($input, LOCK_EX)) {
                throw new RuntimeException('No se pudo reservar el segmento.');
            }
            $head = fread($input, 16);
            if (!rewind($input) || (substr($key, -4) === '.mp4'
                ? substr($head, 4, 4) !== 'ftyp' : substr($head, 0, 4) !== "\x1a\x45\xdf\xa3")) {
                throw new RuntimeException('Contenedor audiovisual inválido.');
            }
            foreach ($chunks as $n => $row) {
                $remaining = (int) $row['size_bytes'];
                if ((int) $row['chunk_number'] !== $n || $row['storage_key'] !== $key || $remaining < 1) {
                    throw new RuntimeException('Secuencia audiovisual incompleta.');
                }
                // OpenSSL puede aprovechar la aceleración del procesador.
                // Limitar la memoria por worker y procesar piezas mayores por bloques.
                if ($remaining <= 2 * 1024 * 1024 && function_exists('openssl_digest')) {
                    $bytes = stream_get_contents($input, $remaining);
                    if ($bytes === false || strlen($bytes) !== $remaining) {
                        throw new RuntimeException('Segmento incompleto.');
                    }
                    $actual = openssl_digest($bytes, 'sha256');
                    if ($actual === false || !hash_equals($row['sha256'], $actual)) {
                        throw new RuntimeException('El contenido del fragmento no coincide.');
                    }
                    hash_update($digest, $bytes);
                    $size += $remaining;
                    unset($bytes);
                    continue;
                }
                $piece = hash_init('sha256');
                while ($remaining > 0) {
                    $bytes = fread($input, min($remaining, 262144));
                    if ($bytes === false || $bytes === '') {
                        throw new RuntimeException('Segmento incompleto.');
                    }
                    hash_update($piece, $bytes);
                    hash_update($digest, $bytes);
                    $remaining -= strlen($bytes);
                    $size += strlen($bytes);
                }
                if (!hash_equals($row['sha256'], hash_final($piece))) {
                    throw new RuntimeException('El contenido del fragmento no coincide.');
                }
            }
            if ($size !== fstat($input)['size'] || ($source !== $path && !rename($source, $path))) {
                throw new RuntimeException('No se pudo publicar el segmento íntegro.');
            }
        } finally {
            fclose($input);
        }
        return ['file_size' => $size, 'sha256' => hash_final($digest), 'chunks_total' => count($chunks),
            'processor' => 'mediarecorder_stream_v1', 'partial' => $partial];
    }
}
