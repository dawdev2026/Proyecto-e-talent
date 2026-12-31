<?php
$resetTarget = (new TestProcessModel())->resetTarget($resetTest, $resetId);
if (!$resetTarget) return;
$resetTicket = bin2hex(random_bytes(16));
$resetProcess = (int)$resetTarget['process_id'];
$resetURL = app_url('tests/processes/' . secure_url_token($resetProcess,'test_process') . '/'
    . ($resetTest ? 'reset-session' : 'reset-evaluation-assignment'));
$_SESSION['reset_review'] = array_slice(array_filter($_SESSION['reset_review'] ?? [],
    static fn(array $review): bool => $review['expires'] > time()), -15, null, true);
$_SESSION['reset_review'][$resetTicket] = [
    'test'=>$resetTest, 'attempt'=>$resetId, 'process'=>$resetProcess, 'expires'=>time()+600,
    'snapshot'=>hash('sha256',json_encode($resetTarget,JSON_THROW_ON_ERROR)),
];
?>
<details class="card content-panel my-3" data-attempt-reset>
    <summary class="fw-bold">Eliminar respuestas de este intento</summary>
    <form method="post" action="<?= e($resetURL) ?>" class="mt-3">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="reset_ticket" value="<?= e($resetTicket) ?>">
        <p><strong><?= e($resetTarget['participant']) ?></strong> · <?= e($resetTarget['process_name']) ?>
            · <?= e($resetName) ?> · <?= e($resetTarget['completed_at'] ?? $resetTarget['created_at'] ?? '') ?></p>
        <p>Se eliminarán las respuestas, los puntajes y resultados, el registro de actividad del intento,
            sus videos, audios, capturas de pantalla y fragmentos asociados. La asignación se mantendrá.
            <strong>Esta acción es irreversible. No podrás recuperar lo eliminado.</strong></p>
        <label class="d-block mb-2">
            <input type="checkbox" required name="irreversible" value="yes">
            Confirmo que quiero eliminar todos estos datos del intento seleccionado.
        </label>
        <button type="reset" class="btn btn-light" data-cancel-reset>Cancelar</button>
        <button type="submit" name="decision" value="delete" class="btn btn-danger">Eliminar definitivamente</button>
    </form>
</details>
