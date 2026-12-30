<?php
declare(strict_types=1);

/**
 * Solo fragmentos independientes. El receptor y el recuperador comparten
 * AssessmentMediaLock. El archivo no forma parte de la transacción InnoDB.
 */
final class PendingMediaChunk
{
    private static function root(bool $test): string
    {
        return BASE_PATH . '/storage/' . ($test ? 'test-evidence' : 'evaluation-evidence');
    }

    private static function key(bool $test, int $parent, int $id, int $number): string
    {
        $folder = $test ? "sessions/$parent/evidence-$id" : "attempts/$parent";
        return "$folder/chunks/chunk-$number.bin";
    }

    private static function directory(string $path): bool
    {
        if (is_dir($path)) {
            return realpath($path) === $path;
        }
        return $path !== BASE_PATH && self::directory(dirname($path))
            && (@mkdir($path, 0700) || is_dir($path)) && realpath($path) === $path;
    }

    private static function matches(string $path, int $bytes, string $hash): bool
    {
        clearstatcache(true, $path);
        return $bytes > 0 && is_file($path) && realpath($path) === $path
            && filesize($path) === $bytes && hash_file('sha256', $path) === $hash;
    }

    private static function identity(Database $db, bool $test, int $parent): ?array
    {
        $core = database_identifier('core');
        $sql = $test
            ? "SELECT e.id, e.user_id, e.segment_number, UNIX_TIMESTAMP(e.created_at) AS born,
                      e.instrument_id AS source_id, p.company_id, e.status, e.uploaded_bytes, e.mime_type
               FROM test_media_evidence e
               JOIN test_sessions s ON s.id=e.session_id AND s.user_id=e.user_id AND s.instrument_id=e.instrument_id
               JOIN test_instruments i ON i.id=s.instrument_id
               JOIN test_processes p ON p.id=s.process_id
               JOIN {$core}.users u ON u.id=e.user_id AND u.company_id=p.company_id
               WHERE e.session_id=? AND s.status<>'cancelled'
                 AND COALESCE(s.control_mode,i.control_mode)='supervised_audio_visual'"
            : "SELECT e.id, e.user_id, e.segment_number, UNIX_TIMESTAMP(e.created_at) AS born,
                      e.form_id AS source_id, f.company_id, e.status, e.uploaded_bytes, e.mime_type
               FROM evaluation_survey_media_evidence e
               JOIN evaluation_survey_attempts a ON a.id=e.attempt_id AND a.user_id=e.user_id AND a.form_id=e.form_id
               JOIN evaluation_survey_forms f ON f.id=a.form_id
               JOIN {$core}.users u ON u.id=e.user_id AND u.company_id=f.company_id
               WHERE e.attempt_id=? AND a.control_mode='supervised_audio_visual'";
        return $db->fetch($sql . ' ORDER BY e.segment_number DESC, e.id DESC LIMIT 1', [$parent]);
    }

    private static function receipt(string $file): ?array
    {
        if (!is_file($file) || realpath($file) !== $file || filesize($file) > 2048) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        $item = $data['chunk'] ?? null;
        if (!is_array($item) || ($data['checksum'] ?? '') !== hash('sha256', json_encode($item, JSON_THROW_ON_ERROR))) {
            return null;
        }
        return $item;
    }

    /** La solicitud ya ha validado usuario, modalidad, MIME y archivo multipart. */
    public static function receive(Database $db, bool $test, int $parent, int $user, int $id, int $number,
        string $tmp, string $mime, int $chunkLimit, int $totalLimit): array
    {
        $fail = ['ok' => false, 'reason' => 'chunk_inconsistent'];
        $owner = self::identity($db, $test, $parent);
        if (!$owner || (int) $owner['id'] !== $id || (int) $owner['user_id'] !== $user
            || !in_array($owner['status'], ['recording', 'uploading'], true)) {
            return ['ok' => false, 'reason' => 'evidence_not_found'];
        }
        $bytes = filesize($tmp);
        if (!$bytes || $bytes > $chunkLimit) {
            return ['ok' => false, 'reason' => 'chunk_too_large'];
        }
        $hash = hash_file('sha256', $tmp);
        if (!$hash || $number < 0 || $number > 4294967295 || $db->pdo()->inTransaction()
            || ($owner['mime_type'] && $owner['mime_type'] !== $mime)) {
            return $fail;
        }
        $uploaded = (int) $owner['uploaded_bytes'];
        unset($owner['status'], $owner['uploaded_bytes'], $owner['mime_type']);
        $key = self::key($test, $parent, $id, $number);
        $item = compact('test', 'parent', 'id', 'number', 'owner', 'key', 'bytes', 'hash', 'mime');
        $root = self::root($test);
        $path = "$root/$key";
        $pending = "$root/.pending-v1/$parent-$id-$number.json";
        if (!self::directory(dirname($pending)) || !self::directory(dirname($path))) {
            return ['ok' => false, 'reason' => 'chunk_storage_failed'];
        }
        $prefix = $test ? 'test_media' : 'evaluation_survey_media';
        $recorded = $db->fetch("SELECT id FROM {$prefix}_chunks WHERE evidence_id=? AND chunk_number=?", [$id, $number]);
        if (!$recorded && $uploaded + $bytes > $totalLimit) {
            return ['ok' => false, 'reason' => 'evidence_too_large'];
        }
        $hasReceipt = file_exists($pending) || is_link($pending);
        if ($hasReceipt && self::receipt($pending) !== $item) {
            return $fail;
        }
        if (file_exists($path) || is_link($path)) {
            if ((!$recorded && !$hasReceipt) || !self::matches($path, $bytes, $hash)) {
                return $fail;
            }
        } else {
            if ($recorded) {
                return $fail;
            }
            if (!$hasReceipt) {
                $body = json_encode(['chunk' => $item, 'checksum' => hash('sha256', json_encode($item, JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR);
                $out = @fopen($pending, 'xb');
                if (!$out) {
                    return $fail;
                }
                try {
                    if (fwrite($out, $body) !== strlen($body) || !fflush($out)) {
                        return $fail;
                    }
                } finally {
                    fclose($out);
                }
            }
            if (!move_uploaded_file($tmp, $path) || !self::matches($path, $bytes, $hash)) {
                return ['ok' => false, 'reason' => 'chunk_storage_failed'];
            }
        }
        if (!self::register($db, $item, $totalLimit, $hasReceipt || $recorded !== null)) {
            return $fail;
        }
        self::retire($pending, $item);
        return ['ok' => true, 'chunk_number' => $number, 'size_bytes' => $bytes, 'sha256' => $hash];
    }

    /** Retirar únicamente el recibo propio tras confirmar el registro. Nunca tocar el contenido. */
    private static function retire(string $pending, array $item): void
    {
        if ((is_link($pending) || file_exists($pending))
            && (self::receipt($pending) !== $item || !@unlink($pending))) {
            throw new RuntimeException('No se pudo retirar el recibo confirmado.');
        }
    }

    public static function pending(bool $test, int $parent, int $id): bool
    {
        $dir = self::root($test) . '/.pending-v1';
        if (!file_exists($dir) && !is_link($dir)) {
            return false;
        }
        return !is_dir($dir) || !is_readable($dir) || realpath($dir) !== $dir
            || glob("$dir/$parent-$id-*.json", GLOB_NOSORT) !== [];
    }

    /** Cotejar el manifiesto antes de encolar, sin volver a leer todo el video en la solicitud. */
    public static function completeSet(bool $test, int $parent, int $id, array $chunks, int $uploaded): bool
    {
        $total = 0;
        foreach ($chunks as $number => $chunk) {
            $key = self::key($test, $parent, $id, $number);
            $path = self::root($test) . '/' . $key;
            if ((int) $chunk['chunk_number'] !== $number || $chunk['storage_key'] !== $key
                || (int) $chunk['size_bytes'] <= 0 || !preg_match('/^[a-f0-9]{64}$/D', (string) $chunk['sha256'])
                || realpath($path) !== $path || !is_file($path) || filesize($path) !== (int) $chunk['size_bytes']) {
                return false;
            }
            $total += (int) $chunk['size_bytes'];
        }
        return $total > 0 && $total === $uploaded;
    }

    /** Un recibo nunca autoriza completar la evaluación ni publicar el video. */
    private static function recover(bool $test, int $parent, int $id, int $number, string $file): bool
    {
        $lock = new AssessmentMediaLock($test ? 'test' : 'evaluation', $parent);
        clearstatcache(true, $file);
        $item = self::receipt($file);
        $key = self::key($test, $parent, $id, $number);
        if (!$item || ($item['test'] ?? null) !== $test || ($item['parent'] ?? null) !== $parent
            || ($item['id'] ?? null) !== $id || ($item['number'] ?? null) !== $number
            || ($item['key'] ?? null) !== $key || !is_int($item['bytes'] ?? null)
            || !is_string($item['hash'] ?? null) || !is_string($item['mime'] ?? null)
            || !in_array(strtolower(trim(explode(';', $item['mime'])[0])), ['video/webm','video/mp4'], true)) {
            return false;
        }
        $db = database($test ? 'tests' : 'evaluaciones_encuestas');
        if ($db->pdo()->inTransaction() || !is_array($item['owner'] ?? null)) {
            return false;
        }
        $limits = (new PlatformSettingsModel())->operationalSettings();
        if ($item['bytes'] > $limits['test_evidence_chunk_size_mb'] * 1048576
            || !self::matches(self::root($test) . '/' . $key, $item['bytes'], $item['hash'])
            || !self::register($db, $item, $limits['test_evidence_max_size_mb'] * 1048576, true)) {
            return false;
        }
        self::retire($file, $item);
        return true;
    }

    /** Solo los recibos nuevos del receptor. Los archivos históricos no son candidatos. */
    public static function drain(int $budget): array
    {
        $counts = ['reconciled' => 0, 'pending' => 0];
        static $cursors = [];
        foreach ([true,false] as $test) {
            $dir = self::root($test) . '/.pending-v1';
            if (!is_dir($dir) || realpath($dir) !== $dir) {
                continue;
            }
            try {
                $cursor = $cursors[$dir] ??= new FilesystemIterator($dir);
                for ($i = 0; $i < $budget && $cursor->valid(); $i++) {
                    $name = $cursor->getFilename();
                    $cursor->next();
                    if (!preg_match('/^([1-9][0-9]*)-([1-9][0-9]*)-(0|[1-9][0-9]*)\.json$/D', $name, $m)) {
                        continue;
                    }
                    try {
                        $ok = self::recover($test, (int) $m[1], (int) $m[2], (int) $m[3], "$dir/$name");
                        $counts[$ok ? 'reconciled' : 'pending']++;
                    } catch (Throwable $error) {
                        $counts['pending']++;
                    }
                }
                if (!$cursor->valid()) {
                    unset($cursors[$dir]);
                }
            } catch (Throwable $error) {
                unset($cursors[$dir]);
                $counts['pending']++;
            }
        }
        return $counts;
    }

    private static function register(Database $db, array $item, int $limit, bool $replay): bool
    {
        $test = $item['test'];
        $prefix = $test ? 'test_media' : 'evaluation_survey_media';
        $column = $test ? 'session_id' : 'attempt_id';
        return $db->retryableTransaction(static function (Database $db) use ($item, $prefix, $column, $limit, $replay): bool {
            $id = $item['id'];
            $number = $item['number'];
            $row = $db->fetch("SELECT id, user_id, segment_number, UNIX_TIMESTAMP(created_at) AS born,
                status, uploaded_bytes, mime_type FROM {$prefix}_evidence WHERE id=? AND $column=? FOR UPDATE",
                [$id, $item['parent']]);
            if (!$row || (int) $row['id'] !== $id || !in_array($row['status'], ['recording','uploading'], true)
                || ($row['mime_type'] && $row['mime_type'] !== $item['mime'])) {
                return false;
            }
            foreach (['user_id','segment_number','born'] as $field) {
                if ($row[$field] !== ($item['owner'][$field] ?? null)) {
                    return false;
                }
            }
            if ($replay) {
                $current = self::identity($db, $item['test'], $item['parent']);
                if (!$current || (int) $current['id'] !== $id) {
                    return false;
                }
                unset($current['status'], $current['uploaded_bytes'], $current['mime_type']);
                if ($current !== $item['owner']) {
                    return false;
                }
                // Nunca reconstruir contadores a ciegas ni mezclar dos modos de almacenamiento.
                $sum = $db->fetch("SELECT COALESCE(SUM(size_bytes),0) AS bytes,
                    MAX(storage_key LIKE '%/stream-%') AS progressive FROM {$prefix}_chunks WHERE evidence_id=?", [$id]);
                if (!$sum || $sum['progressive'] || (int) $sum['bytes'] !== (int) $row['uploaded_bytes']) {
                    return false;
                }
            }
            $prior = $db->fetch("SELECT storage_key,size_bytes,sha256 FROM {$prefix}_chunks WHERE evidence_id=? AND chunk_number=?", [$id,$number]);
            if ($prior) {
                return $prior['storage_key'] === $item['key'] && $prior['sha256'] === $item['hash']
                    && (int) $prior['size_bytes'] === $item['bytes'];
            }
            $size = $item['bytes'];
            if ((int) $row['uploaded_bytes'] + $size > $limit) {
                return false;
            }
            $db->execute("INSERT INTO {$prefix}_chunks (evidence_id,chunk_number,storage_key,size_bytes,sha256)
                VALUES (?,?,?,?,?)", [$id,$number,$item['key'],$size,$item['hash']]);
            $db->execute("UPDATE {$prefix}_evidence SET uploaded_bytes=uploaded_bytes+?,status='uploading',
                mime_type=?,recording_started_at=COALESCE(recording_started_at,NOW()),
                upload_started_at=COALESCE(upload_started_at,NOW()),updated_at=NOW() WHERE id=?", [$size,$item['mime'],$id]);
            return true;
        });
    }
}
