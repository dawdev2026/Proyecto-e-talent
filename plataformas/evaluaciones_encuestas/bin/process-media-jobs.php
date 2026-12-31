<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__, 3) . '/sistema/bootstrap.php';

$maxJobs = 5;
$daemon = in_array('--daemon', $argv, true);
foreach ($argv as $argument) {
    if (strpos($argument, '--max-jobs=') === 0) {
        $maxJobs = max(1, min(50, (int) substr($argument, 11)));
    }
}

$queues = [
    'evaluations' => new EvaluationSurveyMediaProcessingService(),
    'tests' => new TestMediaProcessingService(),
];
$next = 'evaluations';
$nextRecovery = 0;
$keyCursors = [0, 0];
$nextRetirement = 0;

do {
    $recovery = null;
    if (getenv('APP_ENV') === 'local' && time() >= $nextRecovery) {
        $recovery = PendingMediaChunk::drain(min($maxJobs, 5));
        $nextRecovery = time() + 5;
    }
    $counts = ['evaluations' => 0, 'tests' => 0];
    $empty = [];
    $processed = 0;
    // Conservar el turno entre lotes, incluso con --max-jobs=1. Si una cola
    // se agota, la otra puede consumir el cupo restante sin sondeos extra.
    while ($processed < $maxJobs && count($empty) < count($queues)) {
        $current = $next;
        $next = $current === 'evaluations' ? 'tests' : 'evaluations';
        if (isset($empty[$current])) {
            continue;
        }
        if (!$queues[$current]->processNext()) {
            $empty[$current] = true;
            continue;
        }
        $counts[$current]++;
        $processed++;
    }
    $retirement = null;
    if (getenv('APP_ENV') === 'local' && getenv('AV_KEY_RETIREMENT') === '1' && time() >= $nextRetirement) {
        $nextRetirement = time() + 30;
        $retirement = 0;
        try {
            foreach ([true, false] as $kind) {
                $retirement += MediaContinuity::retireBatch($kind, $keyCursors[(int)$kind], 20);
            }
        } catch (Throwable $failure) {
            // Retention is independent of job completion. Preserve the key on any uncertainty.
            $retirement = 'pending';
            fwrite(STDERR, "Revisión pendiente del retiro de llaves audiovisuales.\n");
        }
    }
    fwrite(STDOUT, json_encode([
        'ok' => true,
        'processed' => $processed,
        'max_jobs' => $maxJobs,
        'by_queue' => $counts,
    ] + ($retirement === null ? [] : ['retired_attempt_keys' => $retirement]) + ($recovery === null ? [] : ['chunk_recovery' => $recovery]), JSON_UNESCAPED_UNICODE) . PHP_EOL);
    // Un lote lleno puede tener trabajo pendiente. Esperar solo en reposo.
    if ($daemon && $processed === 0) {
        sleep(2);
    }
} while ($daemon);
