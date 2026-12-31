<?php
declare(strict_types=1);

final class InterviewDocumentTextExtractor
{
    public function extract(string $path, string $mime): array
    {
        if (in_array($mime, ['text/plain', 'text/csv', 'text/markdown', 'application/json'], true)) {
            if (!is_file($path) || !is_readable($path)) {
                return ['status' => 'failed', 'text' => '', 'error' => 'No se pudo leer el documento de texto.'];
            }
            $text = file_get_contents($path);
            if ($text === false) {
                return ['status' => 'failed', 'text' => '', 'error' => 'No se pudo leer el documento de texto.'];
            }
            if (trim($text) === '') {
                return ['status' => 'failed', 'text' => '', 'error' => 'El documento no contiene texto extraíble.'];
            }
            return ['status' => 'ready', 'text' => mb_substr($text, 0, 100000), 'error' => ''];
        }
        if ($mime === 'application/pdf') return $this->extractPdf($path);
        if (!class_exists('ZipArchive') || !in_array($mime, ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], true)) {
            return ['status' => 'unsupported', 'text' => '', 'error' => 'Formato registrado; falta extractor disponible para análisis automático.'];
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) return ['status' => 'failed', 'text' => '', 'error' => 'No se pudo abrir el documento Office.'];
        $xml = $mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ? $zip->getFromName('word/document.xml') : $this->spreadsheetXml($zip);
        $zip->close();
        if (!is_string($xml) || trim($xml) === '') return ['status' => 'failed', 'text' => '', 'error' => 'El documento no contiene texto extraíble.'];
        $dom = new DOMDocument();
        if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return ['status' => 'failed', 'text' => '', 'error' => 'El documento no contiene texto extraíble.'];
        }
        $text = trim(preg_replace('/\s+/u', ' ', (string) $dom->textContent));
        return $text === '' ? ['status' => 'failed', 'text' => '', 'error' => 'El documento no contiene texto extraíble.'] : ['status' => 'ready', 'text' => mb_substr($text, 0, 100000), 'error' => ''];
    }

    private function extractPdf(string $path): array
    {
        if (class_exists('Smalot\\PdfParser\\Parser')) {
            try {
                $pdf = (new \Smalot\PdfParser\Parser())->parseFile($path);
                $text = trim((string) $pdf->getText());
                if ($text !== '') return ['status' => 'ready', 'text' => mb_substr($text, 0, 100000), 'error' => ''];
            } catch (Throwable $exception) {
                return ['status' => 'failed', 'text' => '', 'error' => $exception->getMessage()];
            }
        }
        return $this->extractScannedPdf($path);
    }

    private function extractScannedPdf(string $path): array
    {
        $url = trim((string) getenv('OCR_SERVICE_URL'));
        if ($url === '') return ['status' => 'unsupported', 'text' => '', 'error' => 'OCR no configurado para este ambiente.'];
        if (!function_exists('curl_init') || !is_file($path) || filesize($path) === false || filesize($path) > 10 * 1024 * 1024) {
            return ['status' => 'failed', 'text' => '', 'error' => 'No se pudo preparar el PDF para OCR.'];
        }
        $data = file_get_contents($path);
        if ($data === false) return ['status' => 'failed', 'text' => '', 'error' => 'No se pudo leer el PDF para OCR.'];
        $curl = curl_init($url);
        if ($curl === false) return ['status' => 'failed', 'text' => '', 'error' => 'No se pudo conectar al servicio OCR.'];
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_HTTPHEADER => ['Content-Type: application/pdf', 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        unset($curl);
        $decoded = is_string($response) ? json_decode($response, true) : null;
        if ($status !== 200 || !is_array($decoded) || !isset($decoded['text']) || !is_string($decoded['text'])) {
            return ['status' => 'failed', 'text' => '', 'error' => 'OCR no disponible o PDF fuera de los límites permitidos.'];
        }
        $text = trim($decoded['text']);
        return $text === ''
            ? ['status' => 'unsupported', 'text' => '', 'error' => 'OCR no encontró texto en el PDF.']
            : ['status' => 'ready', 'text' => mb_substr($text, 0, 100000), 'error' => ''];
    }

    private function spreadsheetXml(ZipArchive $zip): string
    {
        $shared = (string) $zip->getFromName('xl/sharedStrings.xml');
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        return '<root>' . preg_replace('/<\?xml[^>]*>/', '', $shared) . preg_replace('/<\?xml[^>]*>/', '', $sheet) . '</root>';
    }
}
