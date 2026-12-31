<?php
declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

final class UserImportFormula extends RuntimeException {}

/** Lee únicamente los valores de la hoja activa y el contrato de la plantilla. */
final class UserImportWorkbook
{
    private ZipArchive $zip;
    private string $active = '';
    private string $sheet = '';
    private string $metadata = '';
    private int $calendar = Date::CALENDAR_WINDOWS_1900;
    private array $formats = [];
    private $strings;
    private $offsets;
    private string $key;

    public function __construct(string $path)
    {
        $this->zip = new ZipArchive();
        if ($this->zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('No se pudo abrir el libro.');
        }
        $index = 0;
        $sheets = [];
        foreach ($this->elements('xl/workbook.xml') as $node) {
            switch ($node->localName) {
                case 'workbookPr':
                    if (in_array($node->getAttribute('date1904'), ['1', 'true'], true)) {
                        $this->calendar = Date::CALENDAR_MAC_1904;
                    }
                    break;
                case 'workbookView':
                    $index = (int) $node->getAttribute('activeTab');
                    break;
                case 'sheet':
                    $rel = $node->getAttribute('r:id') ?? $node->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                    $sheets[] = [$node->getAttribute('name'), $rel];
                    break;
            }
        }
        [$this->active, $id] = $sheets[$index] ?? $sheets[0] ?? ['', ''];
        $metaId = array_column($sheets, 1, 0)['_import_meta'] ?? null;
        foreach ($this->elements('xl/_rels/workbook.xml.rels') as $rel) {
            if ($rel->localName !== 'Relationship' || $rel->getAttribute('TargetMode') === 'External') {
                continue;
            }
            $target = (string) $rel->getAttribute('Target');
            $part = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
            if ($rel->getAttribute('Id') === $id) {
                $this->sheet = $part;
            }
            if ($metaId && $rel->getAttribute('Id') === $metaId) {
                $this->metadata = $part;
            }
            if (str_ends_with((string) $rel->getAttribute('Type'), '/styles')) {
                $this->readFormats($part);
            }
            if (str_ends_with((string) $rel->getAttribute('Type'), '/sharedStrings')) {
                $this->readStrings($part);
            }
        }
        if ($this->sheet === '') {
            throw new RuntimeException('El libro no tiene una hoja de datos.');
        }
    }

    private function elements(string $part): Generator
    {
        $stream = $this->zip->getStream($part);
        if (!$stream) {
            throw new RuntimeException('Falta un componente del libro.');
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            // En libxml anterior a 2.13 no se publica LIBXML_NO_XXE.
            $flags = LIBXML_NONET | (defined('LIBXML_NO_XXE') ? LIBXML_NO_XXE : 0);
            $xml = XMLReader::fromStream($stream, null, $flags);
            foreach ([XMLReader::LOADDTD, XMLReader::DEFAULTATTRS, XMLReader::VALIDATE, XMLReader::SUBST_ENTITIES] as $option) {
                if (!$xml->setParserProperty($option, false) || $xml->getParserProperty($option)) {
                    throw new RuntimeException('No se pudo configurar la lectura del libro.');
                }
            }
            while ($xml->read()) {
                if ($xml->nodeType === XMLReader::DOC_TYPE) {
                    throw new RuntimeException('Formato no admitido.');
                }
                if ($xml->nodeType === XMLReader::ELEMENT) {
                    yield $xml;
                }
                if (libxml_get_last_error()) {
                    throw new RuntimeException('XML no válido.');
                }
            }
            if (libxml_get_last_error()) {
                throw new RuntimeException('Lectura incompleta.');
            }
        } finally {
            if (isset($xml)) {
                $xml->close();
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function readFormats(string $part): void
    {
        $custom = [];
        $section = '';
        foreach ($this->elements($part) as $node) {
            if ($node->depth === 1) {
                $section = $node->localName;
            } elseif ($section === 'numFmts' && $node->localName === 'numFmt') {
                $custom[(int) $node->getAttribute('numFmtId')] = $node->getAttribute('formatCode');
            } elseif ($section === 'cellXfs' && $node->localName === 'xf') {
                $id = (int) $node->getAttribute('numFmtId');
                $this->formats[] = $custom[$id] ?? (NumberFormat::builtInFormatCode($id) ?: NumberFormat::FORMAT_GENERAL);
            }
        }
    }

    private static function text(DOMElement $item): string
    {
        $value = '';
        foreach ($item->getElementsByTagNameNS('*', 't') as $run) {
            if ($run->parentNode->localName !== 'rPh') {
                $value .= $run->textContent;
            }
        }
        return StringHelper::controlCharacterOOXML2PHP($value);
    }

    /** Los textos compartidos se consultan por desplazamiento, sin mantenerlos todos en PHP. */
    private function readStrings(string $part): void
    {
        $this->strings = tmpfile();
        $this->offsets = tmpfile();
        $this->key = sodium_crypto_secretbox_keygen();
        if (!$this->strings || !$this->offsets) {
            throw new RuntimeException('Espacio temporal no disponible.');
        }
        foreach ($this->elements($part) as $node) {
            if ($node->localName !== 'si') {
                continue;
            }
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $record = $nonce . sodium_crypto_secretbox(self::text($node->expand()), $nonce, $this->key);
            if (fwrite($this->offsets, pack('JN', ftell($this->strings), strlen($record))) !== 12
                || fwrite($this->strings, $record) !== strlen($record)) {
                throw new RuntimeException('No se pudo guardar la cadena.');
            }
        }
        if (!fflush($this->strings) || !fflush($this->offsets)) {
            throw new RuntimeException('Índice de textos incompleto.');
        }
    }

    private function shared(int $index): string
    {
        if (!$this->offsets || $index < 0 || fseek($this->offsets, $index * 12) !== 0
            || strlen($offset = fread($this->offsets, 12)) !== 12) {
            throw new RuntimeException('Índice de texto inválido.');
        }
        [$position, $length] = array_values(unpack('Jpos/Nlen', $offset));
        if (fseek($this->strings, $position) !== 0 || strlen($data = fread($this->strings, $length)) !== $length) {
            throw new RuntimeException('Cadena incompleta.');
        }
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $value = sodium_crypto_secretbox_open(substr($data, $n), substr($data, 0, $n), $this->key);
        if ($value === false) {
            throw new RuntimeException('No se pudo leer el texto.');
        }
        return $value;
    }

    private function value(DOMElement $cell, string $location): string
    {
        if ($cell->getElementsByTagNameNS('*', 'f')->length) {
            throw new UserImportFormula($location);
        }
        $raw = $cell->getElementsByTagNameNS('*', 'v')->item(0)?->textContent ?? '';
        $value = match ($cell->getAttribute('t')) {
            's' => $this->shared((int) $raw),
            'inlineStr' => self::text($cell),
            'b' => $raw === '1' || strtolower($raw) === 'true',
            'd' => Date::convertIsoDate($raw, $this->calendar),
            'n', '' => is_numeric($raw) ? 0 + $raw : $raw,
            default => $raw,
        };
        $format = $this->formats[(int) $cell->getAttribute('s')] ?? NumberFormat::FORMAT_GENERAL;
        return trim(NumberFormat::toFormattedString($value, $format));
    }

    public function rows(bool $meta = false): Generator
    {
        if ($meta && $this->metadata === '') {
            return;
        }
        $section = '';
        $number = $column = 0;
        $row = [];
        $calendar = Date::getExcelCalendar();
        try {
            Date::setExcelCalendar($this->calendar);
            foreach ($this->elements($meta ? $this->metadata : $this->sheet) as $node) {
                if ($node->depth === 1) {
                    $section = $node->localName;
                }
                if ($section !== 'sheetData') {
                    continue;
                }
                if ($node->localName === 'row' && $node->depth === 2) {
                    if ($number) {
                        yield $number => $row;
                    }
                    $row = [];
                    $next = (int) ($node->getAttribute('r') ?? $number + 1);
                    if ($next <= $number) {
                        throw new RuntimeException('Orden de filas no válido.');
                    }
                    $number = $next;
                    $column = 0;
                    continue;
                }
                if ($node->localName !== 'c' || $node->depth !== 3 || !$number) {
                    continue;
                }
                $coordinate = $node->getAttribute('r') ?? Coordinate::stringFromColumnIndex($column + 1) . $number;
                [$letters, $rowId] = Coordinate::coordinateFromString($coordinate);
                $column = Coordinate::columnIndexFromString($letters);
                if ((int) $rowId !== $number || $column > 16384) {
                    throw new RuntimeException('Coordenada no válida.');
                }
                if ($meta && ($number > 10 || $column > 2)) {
                    continue;
                }
                $row[$column - 1] = $this->value($node->expand(), ($meta ? '_import_meta' : $this->active) . '!' . $coordinate);
            }
            if ($number) {
                yield $number => $row;
            }
        } finally {
            Date::setExcelCalendar($calendar);
        }
    }
}
