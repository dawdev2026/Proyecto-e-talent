<?php
declare(strict_types=1);

/** Serializa los cambios de una grabación sin retener el archivo de sesión de PHP. */
final class AssessmentMediaLock
{
    private $handle;

    public function __construct(string $module, int $id)
    {
        if (!in_array($module, ['test', 'evaluation'], true) || $id <= 0) {
            throw new InvalidArgumentException('Identificador de grabación inválido.');
        }
        // Número acotado de archivos. Todos los receptores comparten TMP_PATH.
        $path = TMP_PATH . '/assessment-' . $module . '-' . ($id % 4096) . '.lock';
        $this->handle = fopen($path, 'c');
        if (!$this->handle || !flock($this->handle, LOCK_EX)) {
            throw new RuntimeException('No se pudo reservar la grabación.');
        }
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }
}
