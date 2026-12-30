<?php
declare(strict_types=1);

/** Solo una referencia en la sesión. Cada registro se autentica con su posición. */
final class UserImportStore
{
    private $file;
    private array $buckets = [];
    private bool $keep = false;
    private int $count = 0;
    private int $limit;

    private function __construct(private string $id, private string $key, bool $new)
    {
        $this->limit = ini_parse_quantity(ini_get('memory_limit'));
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('Vista previa inválida.');
        }
        $path = self::directory() . '/' . $id;
        $this->file = fopen($path, $new ? 'x+b' : 'rb');
        $this->keep = !$new;
        if (!$this->file || !flock($this->file, $new ? LOCK_EX : LOCK_SH)) {
            throw new RuntimeException('Vista previa no disponible.');
        }
        if ($new) {
            if (!chmod($path, 0600)) {
                throw new RuntimeException('No se pudo proteger la vista previa.');
            }
        } else {
            $stat = fstat($this->file);
            if (!$stat || self::expired($stat['mtime']) || !touch($path)) {
                throw new RuntimeException('Vista previa vencida.');
            }
        }
    }

    private static function directory(): string
    {
        $path = sys_get_temp_dir() . '/user-import-' . substr(hash('sha256', BASE_PATH), 0, 16);
        if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
            throw new RuntimeException('Almacenamiento temporal no disponible.');
        }
        if (is_link($path) || (fileperms($path) & 0077) !== 0) {
            throw new RuntimeException('Almacenamiento no privado.');
        }
        return $path;
    }

    private static function expired(int $mtime): bool
    {
        return $mtime + (int) ini_get('session.gc_maxlifetime') <= time();
    }

    private static function owner(): array
    {
        $user = current_user();
        if (empty($user['id'])) {
            throw new RuntimeException('Se requiere una sesión vigente.');
        }
        return [(int) $user['id'], (int) ($user['company_id'] ?? 0), (int) ($user['profile_id'] ?? 0), (string) ($user['role'] ?? '')];
    }

    public static function create(): self
    {
        self::collect();
        return new self(bin2hex(random_bytes(16)), sodium_crypto_secretbox_keygen(), true);
    }

    public static function open(array $ticket): self
    {
        if (($ticket['owner'] ?? null) !== self::owner() || empty($ticket['count'])) {
            throw new RuntimeException('Previsualización no disponible.');
        }
        $store = new self($ticket['id'], $ticket['key'], false);
        $store->count = $ticket['count'];
        return $store;
    }

    public static function remove(array $ticket): void
    {
        if (($ticket['owner'] ?? null) === self::owner() && preg_match('/^[a-f0-9]{32}$/D', $ticket['id'] ?? '')) {
            self::removeFile(self::directory() . '/' . $ticket['id'], false);
        }
    }

    private static function removeFile(string $path, bool $expiredOnly): void
    {
        if (is_link($path) || !is_file($path)) {
            return;
        }
        $file = @fopen($path, 'rb');
        if ($file) {
            try {
                if (flock($file, LOCK_EX | LOCK_NB) && (!$expiredOnly || self::expired(fstat($file)['mtime']))) {
                    unlink($path);
                }
            } finally {
                fclose($file);
            }
        }
    }

    public static function collect(): void
    {
        foreach (new DirectoryIterator(self::directory()) as $entry) {
            if (preg_match('/^[a-f0-9]{32}$/D', $entry->getFilename()) && self::expired($entry->getMTime())) {
                self::removeFile($entry->getPathname(), true);
            }
        }
    }

    /** Índice de coincidencias de uso exclusivo de esta petición, sin RUT ni correos en claro. */
    public function duplicate(string $type, string $value): bool
    {
        $digest = sodium_crypto_generichash($type . ':' . $value, $this->key, 32);
        $bucket = ord($digest[0]) % 64;
        $file = $this->buckets[$bucket] ??= tmpfile();
        if (!$file || !rewind($file)) {
            throw new RuntimeException('Índice temporal no disponible.');
        }
        while (!feof($file)) {
            $data = fread($file, 8192);
            if ($data === false || strlen($data) % 32) {
                throw new RuntimeException('No se pudo verificar el índice.');
            }
            for ($offset = 0; $offset < strlen($data); $offset += 32) {
                if (substr($data, $offset, 32) === $digest) {
                    return true;
                }
            }
        }
        if (fseek($file, 0, SEEK_END) !== 0 || fwrite($file, $digest) !== 32 || !fflush($file)) {
            throw new RuntimeException('No se pudo actualizar el índice.');
        }
        return false;
    }

    public function add(array $row): void
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = $nonce . sodium_crypto_secretbox(json_encode([$this->count, $row], JSON_THROW_ON_ERROR), $nonce, $this->key);
        $record = pack('N', strlen($box)) . $box;
        if (($this->limit > 0 && ftell($this->file) + strlen($record) > $this->limit)
            || fwrite($this->file, $record) !== strlen($record)) {
            throw new RuntimeException('Espacio de previsualización insuficiente.');
        }
        ++$this->count;
    }

    public function seal(): array
    {
        if (!$this->count || !fflush($this->file)) {
            throw new RuntimeException('Previsualización incompleta.');
        }
        $ticket = ['id' => $this->id, 'key' => $this->key, 'count' => $this->count, 'owner' => self::owner()];
        $this->keep = true;
        return $ticket;
    }

    public function rows(): Generator
    {
        if (!rewind($this->file)) {
            throw new RuntimeException('Vista previa no disponible.');
        }
        for ($i = 0; $i < $this->count; ++$i) {
            $header = fread($this->file, 4);
            if (strlen($header) !== 4) {
                throw new RuntimeException('Previsualización incompleta.');
            }
            $size = unpack('N', $header)[1];
            $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
            if ($size <= $n || $size > fstat($this->file)['size'] - ftell($this->file)) {
                throw new RuntimeException('Longitud de registro incorrecta.');
            }
            $box = fread($this->file, $size);
            $plain = sodium_crypto_secretbox_open(substr($box, $n), substr($box, 0, $n), $this->key);
            if ($plain === false) {
                throw new RuntimeException('Registro no verificable.');
            }
            [$index, $row] = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
            if ($i !== $index || !is_array($row)) {
                throw new RuntimeException('Orden de filas incorrecto.');
            }
            yield $index => $row;
        }
    }

    public function __destruct()
    {
        if (is_resource($this->file)) {
            $path = stream_get_meta_data($this->file)['uri'];
            fclose($this->file);
            if (!$this->keep && is_file($path)) {
                unlink($path);
            }
        }
    }
}
