<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

date_default_timezone_set('America/Santiago');

/** Compare filesystem identity, not a path that could have been replaced. */
function reportCleanupSameDirectory($expected, $actual): bool
{
    return is_array($expected) && is_array($actual)
        && $expected['dev'] === $actual['dev'] && $expected['ino'] === $actual['ino']
        && ($actual['mode'] & 0170000) === 0040000;
}

function reportCleanupLstat(string $path)
{
    clearstatcache(true, $path);
    return @lstat($path);
}

/** Distinguish a missing path from an inaccessible or unverified directory. */
function reportCleanupConfirmedAbsent(string $path): bool
{
    $parent = dirname($path);
    if ($parent === $path) {
        return false;
    }
    $parentIdentity = reportCleanupLstat($parent);
    if ($parentIdentity === false) {
        return reportCleanupConfirmedAbsent($parent);
    }
    if (($parentIdentity['mode'] & 0170000) !== 0040000) {
        return false;
    }
    $items = @scandir($parent);
    if (!is_array($items) || !reportCleanupSameDirectory($parentIdentity, reportCleanupLstat($parent))) {
        return false;
    }
    return !in_array(basename($path), $items, true);
}

function reportCleanupRestore(string $path, array $identity): void
{
    if (!@chdir($path)) {
        throw new RuntimeException('No se pudo volver al directorio anterior.');
    }
    clearstatcache(true, '.');
    if (!reportCleanupSameDirectory($identity, @stat('.'))) {
        throw new RuntimeException('El directorio anterior cambió durante la limpieza.');
    }
}

/** Enter and verify each directory; delete children relative to that directory. */
function reportCleanupTree(string $name, array $identity): bool
{
    $parent = getcwd();
    $parentIdentity = @stat('.');
    if (!is_string($parent) || !is_array($parentIdentity) || !@chdir($name)) {
        return false;
    }

    $ok = true;
    try {
        clearstatcache(true, '.');
        if (!reportCleanupSameDirectory($identity, @stat('.'))) {
            return false;
        }
        $items = @scandir('.');
        if (!is_array($items)) {
            return false;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = reportCleanupLstat($item);
            if (!is_array($child)) {
                $ok = false;
                continue;
            }
            $type = $child['mode'] & 0170000;
            if ($type === 0040000) {
                $ok = reportCleanupTree($item, $child) && $ok;
            } elseif ($type === 0100000 || $type === 0120000) {
                // unlink removes a link itself; it does not traverse its target.
                $ok = @unlink($item) && $ok;
            } else {
                $ok = false;
            }
        }
    } finally {
        reportCleanupRestore($parent, $parentIdentity);
    }

    if (!reportCleanupSameDirectory($identity, reportCleanupLstat($name))) {
        return false;
    }
    return @rmdir($name) && $ok;
}

$baseDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'ranking_reports';
$daemon = in_array('--daemon', $argv, true);
$interval = 60;
foreach ($argv as $argument) {
    if (strpos($argument, '--interval=') === 0) {
        $interval = max(30, min(3600, (int) substr($argument, 11)));
    }
}

do {
    $removed = 0;
    $failed = 0;
    $fatalRestore = false;
    $todayStart = strtotime('today');
    $baseParentIdentity = reportCleanupLstat(dirname($baseDir));
    $baseIdentity = reportCleanupLstat($baseDir);
    if ($baseIdentity === false) {
        if (!reportCleanupConfirmedAbsent($baseDir)) {
            ++$failed;
        }
    } else {
        $origin = getcwd();
        $originIdentity = @stat('.');
        if (!is_array($baseParentIdentity) || ($baseParentIdentity['mode'] & 0170000) !== 0040000
            || ($baseIdentity['mode'] & 0170000) !== 0040000 || !is_string($origin)
            || !is_array($originIdentity) || !@chdir($baseDir)) {
            ++$failed;
        } else {
            try {
                clearstatcache(true, '.');
                clearstatcache(true, '..');
                if (!reportCleanupSameDirectory($baseIdentity, @stat('.'))
                    || !reportCleanupSameDirectory($baseParentIdentity, @stat('..'))) {
                    ++$failed;
                } else {
                    $items = @scandir('.');
                    if (!is_array($items)) {
                        ++$failed;
                    } else {
                        foreach ($items as $item) {
                            if (!preg_match('/^[0-9]{8}_[0-9]{6}_[a-f0-9]{8}$/', $item)) {
                                continue;
                            }
                            $entry = reportCleanupLstat($item);
                            if (!is_array($entry) || ($entry['mode'] & 0170000) === 0120000) {
                                continue;
                            }
                            if ($entry['mtime'] < $todayStart) {
                                if (reportCleanupTree($item, $entry)) {
                                    ++$removed;
                                } else {
                                    ++$failed;
                                }
                            }
                        }
                    }
                }
            } catch (RuntimeException $exception) {
                ++$failed;
            } finally {
                try {
                    reportCleanupRestore($origin, $originIdentity);
                } catch (RuntimeException $exception) {
                    ++$failed;
                    $fatalRestore = true;
                }
            }
        }
    }

    fwrite(STDOUT, json_encode(['ok' => $failed === 0, 'removed' => $removed, 'failed' => $failed, 'checked_at' => date('c')], JSON_UNESCAPED_UNICODE) . PHP_EOL);
    if ($fatalRestore) {
        // No subsequent cycle may run with an unverified working directory.
        exit(1);
    }
    if ($daemon) {
        sleep($interval);
    } elseif ($failed > 0) {
        exit(1);
    }
} while ($daemon);
