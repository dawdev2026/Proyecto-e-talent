<section class="card content-panel" aria-labelledby="removal-heading" data-joint-preview style="overflow-wrap:anywhere">
    <h1 tabindex="-1" autofocus id="removal-heading" class="h4"><?= e($label) ?></h1>
    <p class="fw-bold"><?= e($scope) ?></p>
    <p id="removal-warning">Esta acción es irreversible. Se eliminarán los datos indicados a continuación, incluidas las grabaciones con su audio, las capturas y los fragmentos asociados. No podrás recuperar lo eliminado.</p>
    <?php if ($kind==='company'): ?>
        <p>Se eliminará la empresa completa con las cuentas, procesos, formularios, ajustes, entrevistas e informes incluidos en el inventario. También se retirarán los documentos de entrevista, PDF, ZIP y archivos de preguntas exclusivos de esta empresa que se cuentan abajo.</p>
    <?php elseif ($kind==='cleanup'): ?>
        <p>Se conservan la empresa, sus administradores, procesos y formularios. Se eliminan las cuentas de usuario indicadas y sus datos vinculados.</p>
    <?php elseif ($kind==='process'): ?>
        <p>También se eliminarán la configuración del proceso y sus relaciones de administración.</p>
    <?php elseif ($kind==='form'): ?>
        <p>Se eliminarán el formulario, sus preguntas y las opciones de respuesta vinculadas.</p>
    <?php elseif ($kind==='move'): ?>
        <p>Se conservará la cuenta y se generarán las asignaciones que correspondan en el destino.</p>
    <?php else: ?>
        <p>Las cuentas de los participantes se conservarán.</p>
    <?php endif; ?>
    <h2 class="h5">Datos que se eliminarán</h2>
    <ul data-joint-counts>
        <?php foreach ($totals as $name=>$total): ?>
            <li><?= e($name) ?> <strong><?= (int)$total ?></strong></li>
        <?php endforeach; ?>
    </ul>
    <?php foreach ($items as $item): ?>
        <details class="my-2">
            <summary><?= $item['test']?'Test':'Evaluación' ?> #<?= (int)$item['activity'] ?> · Intento #<?= (int)$item['id'] ?> · Participante #<?= (int)$item['user'] ?> · <?= $item['process'] ? 'Proceso #'.(int)$item['process'] : 'Sin proceso' ?></summary>
            <ul>
                <?php foreach ($item['counts'] as $name=>$total): ?>
                    <li><?= e($name) ?> <strong><?= (int)$total ?></strong></li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endforeach; ?>
    <p>La constancia administrativa se conserva. Si cambia la selección, deberás revisar el inventario otra vez.</p>
    <form method="post" aria-labelledby="removal-heading" aria-describedby="removal-warning">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="review_token" value="<?= e($token) ?>">
        <?php foreach ($fields as $name=>$value): ?>
            <input type="hidden" name="<?= e($name) ?>" value="<?= e((string)$value) ?>">
        <?php endforeach; ?>
        <label for="removal-confirm" class="d-block mb-3"><input class="form-check-input" id="removal-confirm" type="checkbox" name="irreversible" value="yes" required aria-describedby="removal-warning"> Revisé el inventario y confirmo la eliminación irreversible de esta selección.</label>
        <button type="submit" class="btn btn-secondary" name="joint_decision" value="cancel" formnovalidate>Cancelar</button>
        <button type="submit" class="btn btn-danger" name="joint_decision" value="confirm">Eliminar definitivamente</button>
    </form>
</section>
