<?php
declare(strict_types=1);

final class AttemptResetReview extends RuntimeException {}
final class AttemptResetCancelled extends RuntimeException {}

/** Retiro individual ya autorizado. El controlador retiene AssessmentMediaLock hasta el final. */
final class AttemptResetStorage
{
    private string $source;
    private string $pending;
    private bool $moved = false;
    private ?array $single = null;

    private function __construct(private readonly bool $test, private readonly int $id)
    {
        if ($id < 1) throw new InvalidArgumentException('Intento inválido.');
        $parent = BASE_PATH . '/storage/' . ($test ? 'test-evidence/sessions' : 'evaluation-evidence/attempts');
        $this->source = $parent . '/' . $id;
        $this->pending = $parent . '/.reset-' . $id . '.pending';
    }

    public static function transaction(Database $db, bool $test, int $id, Closure $operation): bool
    {
        // Un savepoint no confirma la transacción exterior.
        if ($db->pdo()->inTransaction()) throw new AttemptResetCancelled();
        $files = new self($test, $id);
        $committing = false;
        try {
            $ok = $db->transaction(static function (Database $db) use ($operation, $files, &$committing): bool {
                $result = $operation($db, $files);
                if (!$result && $files->moved) throw new AttemptResetCancelled();
                $committing = true;
                return $result;
            });
        } catch (Throwable $failure) {
            if ($failure instanceof AttemptResetReview) throw $failure;
            // Ante un COMMIT incierto no decidir por inferencia ni tocar otra rendición.
            if ($committing || !$files->restore()) {
                throw new AttemptResetReview('Retiro sin conciliar.', 0, $failure);
            }
            throw new AttemptResetCancelled('Reinicio interrumpido.', 0, $failure);
        }
        if ($ok && $files->moved) {
            try {
                $files->finish();
            } catch (Throwable $failure) {
                throw new AttemptResetReview('Retiro físico incompleto.', 0, $failure);
            }
        }
        return $ok;
    }

    /** Una transacción raíz para ambas bases del mismo MySQL. El llamante conserva los bloqueos. */
    public static function group(Database $db, Closure $operation): void
    {
        if ($db->pdo()->inTransaction()) throw new AttemptResetCancelled();
        $staged = [];
        $committing = false;
        try {
            $db->transaction(static function (Database $db) use ($operation, &$staged, &$committing): void {
                $reserve = static function (?bool $test, int $id, array $expected=[], array $attachments=[]) use ($db, &$staged): void {
                    if ($test===null) {
                        foreach ($attachments as $relative=>$info) {
                            if (self::attachmentInfo($relative)!==$info) throw new AttemptResetCancelled();
                            $file=new self(false,$id);
                            $file->single=$info;
                            $file->source=BASE_PATH.'/'.$relative;
                            $file->pending=self::attachmentReserve($file->source);
                            $staged[]=$file;
                            if (!is_writable(dirname($file->source)) || !@rename($file->source,$file->pending)) throw new AttemptResetCancelled();
                            $file->moved=true;
                            if (!$file->matchesFile()) throw new AttemptResetReview();
                        }
                        $files = new self(false,$id);
                        $files->source=BASE_PATH.'/public/uploads/branding/company/'.$id;
                        $files->pending=BASE_PATH.'/storage/.company-'.$id.'.pending';
                        if (self::brandingInventory($id)!==$expected) throw new AttemptResetCancelled();
                        if (!is_dir($files->source)) return;
                        $staged[]=$files;
                        if (stat($files->source)['dev']!==stat(dirname($files->pending))['dev']
                            || !@rename($files->source,$files->pending)) throw new AttemptResetCancelled();
                        $files->moved=true;
                        return;
                    }
                    $files = new self($test, $id);
                    $staged[] = $files;
                    $files->withdraw($db);
                };
                $operation($db, $reserve);
                $committing = true;
            });
        } catch (Throwable $failure) {
            if ($committing) throw new AttemptResetReview('Confirmación pendiente.', 0, $failure);
            $ok = true;
            foreach (array_reverse($staged) as $files) {
                try {
                    if (!$files->restore()) $ok = false;
                } catch (Throwable) {
                    $ok = false;
                }
            }
            if (!$ok) throw new AttemptResetReview('Reserva pendiente.', 0, $failure);
            throw $failure;
        }
        foreach ($staged as $files) {
            if (!$files->moved) continue;
            try {
                $files->finish();
            } catch (Throwable $failure) {
                throw new AttemptResetReview('Retiro físico incompleto.', 0, $failure);
            }
        }
    }

    /** Solo formatos producidos por los tres almacenamientos privados de la aplicación. */
    public static function attachmentInfo(string $relative): array
    {
        if (!preg_match('~\A(?:storage/interviews/[0-9]{4}/(?:0[1-9]|1[0-2])/[a-f0-9]{32}(?:\.[a-z0-9]+)?|storage/evaluation-question-media/form_[0-9]+/question_[0-9]+_[a-f0-9]{64}\.[a-z0-9]+|tmp/report_batches/[0-9]+/(?:pdf/[A-Z0-9_-]+_[0-9]+\.pdf|reportes_[0-9]+\.zip))\z~D',$relative)) {
            throw new JointRemovalBlocked('El inventario contiene una ubicación sin verificar. No se eliminó nada.');
        }
        $path=BASE_PATH.'/'.$relative;
        $pending=self::attachmentReserve($path);
        clearstatcache(true,$path);
        if (file_exists($pending)||is_link($pending)) throw new AttemptResetReview();
        if (!is_file($path)||realpath($path)!==$path||!is_readable($path)||fileinode($path)===false
            ||stat($path)['nlink']!==1||filesize($path)<=0) {
            throw new JointRemovalBlocked('Falta un archivo o su propiedad es incierta. No se eliminó nada.');
        }
        $hash=hash_file('sha256',$path);
        if (!$hash) throw new AttemptResetCancelled();
        return ['sha'=>$hash,'size'=>filesize($path),'inode'=>fileinode($path),'mtime'=>filemtime($path)];
    }

    private static function attachmentReserve(string $path): string
    {
        return dirname($path).'/.company-file-'.hash('sha256',basename($path)).'.pending';
    }

    private function matchesFile(): bool
    {
        clearstatcache(true,$this->pending);
        return realpath($this->pending)===$this->pending && is_file($this->pending)
            && stat($this->pending)['nlink']===1 && fileinode($this->pending)===$this->single['inode']
            && filesize($this->pending)===$this->single['size']
            && hash_file('sha256',$this->pending)===$this->single['sha'];
    }

    public static function brandingInventory(int $id): array
    {
        if ($id<1) throw new AttemptResetCancelled();
        $root=BASE_PATH.'/public/uploads/branding/company/'.$id;
        $reserve=BASE_PATH.'/storage/.company-'.$id.'.pending';
        clearstatcache();
        if (is_link($reserve)||file_exists($reserve)||is_link($root)||realpath(dirname($reserve))!==dirname($reserve)) throw new AttemptResetReview();
        if (!file_exists($root)) return [];
        if (!is_dir($root)||realpath($root)!==$root||!is_writable($root)) throw new AttemptResetCancelled();
        $result=[];
        foreach (self::entries($root) as $entry) {
            if ($entry->isLink()) throw new AttemptResetCancelled();
            if ($entry->isDir() && $entry->isWritable()) continue;
            if (!$entry->isFile()) throw new AttemptResetCancelled();
            $result[substr($entry->getPathname(),strlen($root))]=[$entry->getSize(),$entry->getMTime(),$entry->getInode()];
        }
        ksort($result);
        return $result;
    }

    public function withdraw(Database $db): void
    {
        $id = $this->id;
        $column = $this->test ? 'session_id' : 'attempt_id';
        $type = $this->test ? 'test' : database_identifier('evaluaciones_encuestas') . '.evaluation_survey';
        $prefix = ($this->test ? 'sessions/' : 'attempts/') . $id . '/';
        clearstatcache();
        if (file_exists($this->pending) || is_link($this->pending)) throw new AttemptResetReview();
        $parent = dirname($this->source);
        if (is_link($this->source) || is_link($parent) || is_link(dirname($parent))) throw new AttemptResetReview();
        $rows = $db->fetchAll("SELECT storage_key FROM {$type}_media_evidence WHERE $column=?
            UNION SELECT storage_key FROM {$type}_screen_captures WHERE $column=?
            UNION SELECT c.storage_key FROM {$type}_media_chunks c
                JOIN {$type}_media_evidence e ON e.id=c.evidence_id WHERE e.$column=?", [$id,$id,$id]);
        $hasFiles = false;
        foreach ($rows as $row) {
            $key = (string)$row['storage_key'];
            if ($key === '') continue;
            if (!str_starts_with($key, $prefix) || str_contains($key, '..') || str_contains($key, chr(92))) {
                throw new AttemptResetReview();
            }
            $hasFiles = true;
        }
        if (!is_dir($this->source)) {
            if ($hasFiles || file_exists($this->source)) throw new AttemptResetReview();
        } else {
            if (realpath($this->source) !== $this->source || !is_writable($parent) || !is_writable($this->source)) {
                throw new AttemptResetCancelled();
            }
            foreach (self::entries($this->source) as $item) {
                if ($item->isLink() || (!$item->isDir() && !$item->isFile())) throw new AttemptResetReview();
                if ($item->isDir() && !$item->isWritable()) throw new AttemptResetCancelled();
            }
            // Cambio de nombre en el mismo directorio. Ningún unlink antes del COMMIT.
            if (!@rename($this->source, $this->pending)) throw new AttemptResetCancelled();
            $this->moved = true;
        }
        $db->execute("DELETE FROM {$type}_screen_captures WHERE $column=?", [$id]);
        $db->execute("DELETE FROM {$type}_media_evidence WHERE $column=?", [$id]);
    }

    private static function entries(string $dir): RecursiveIteratorIterator
    {
        return new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
    }

    private function restore(): bool
    {
        if (!$this->moved) return true;
        clearstatcache();
        return !file_exists($this->source) && !is_link($this->source)
            && !is_link($this->pending) && ($this->single!==null?$this->matchesFile():is_dir($this->pending)) && @rename($this->pending, $this->source);
    }

    private function finish(): void
    {
        if ($this->single!==null) {
            if (!$this->matchesFile() || file_exists($this->source) || is_link($this->source) || !@unlink($this->pending)) {
                throw new AttemptResetReview();
            }
            return;
        }
        if (is_link($this->pending) || realpath($this->pending) !== $this->pending) throw new AttemptResetReview();
        foreach (self::entries($this->pending) as $item) {
            if ($item->isLink()) throw new AttemptResetReview();
            $path = $item->getPathname();
            if (!($item->isDir() ? @rmdir($path) : ($item->isFile() && @unlink($path)))) {
                throw new AttemptResetReview();
            }
        }
        if (!@rmdir($this->pending)) throw new AttemptResetReview();
    }
}
