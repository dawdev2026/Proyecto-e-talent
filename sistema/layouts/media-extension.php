<section class="card p-3 my-3" aria-label="Prórroga de evidencias" data-av-extension>
    <h2 class="h5">Envío de evidencias pendiente</h2>
    <dl class="row mb-2" data-extension-target>
        <dt class="col-sm-3">Proceso</dt>
        <dd class="col-sm-9"><?= e($extension['processLabel']) ?></dd>
        <dt class="col-sm-3"><?= $extension['target']['kind']==='test'?'Test':'Evaluación' ?></dt>
        <dd class="col-sm-9"><?= e($extension['activityLabel']) ?></dd>
    </dl>
    <p>La prórroga solo cubre este intento del participante. Las demás actividades conservan sus plazos.</p>
    <?php if ($extension['departure']): ?>
        <p>Se confirmó una solicitud de salida con el envío incompleto. El registro se conserva.</p>
    <?php endif; ?>
    <?php if ($extension['active']): ?>
        <p role="status">Prórroga vigente hasta <?= e($extension['active']) ?>. El postulante debe volver a Mis Evaluaciones en el mismo navegador.</p>
    <?php elseif ($extension['token']): ?>
        <p>Solo se podrán enviar los archivos que permanezcan en el navegador del postulante. La evaluación y la nota no cambian.</p>
        <p>Límite de conservación del material cifrado — <?= e($extension['deadline']) ?>.</p>
        <form method="post" action="<?= e(route_url('my-tests') . '/media-continuity') ?>">
            <?php if (($_GET['media_only']??'')==='1'): ?><input type="hidden" name="media_only" value="1"><?php endif; ?>
            <input type="hidden" name="operation"  value="extend">
            <input type="hidden" name="case" value="<?= e($extension['token']) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <label class="form-label d-block">Minutos adicionales desde ahora (máximo <?= (int)$extension['maximum'] ?>)
                <input class="form-control" name="minutes" type="number" min="1" max="<?= (int)$extension['maximum'] ?>" step="1" required>
            </label>
            <label class="form-label d-block">Motivo de la prórroga, sin datos personales
                <textarea class="form-control" name="reason" maxlength="240" required></textarea>
            </label>
            <button type="submit" class="btn btn-primary">Conceder prórroga de envío</button>
        </form>
    <?php else: ?>
        <p>Queda menos de un minuto de conservación. Ya no es posible conceder una prórroga.</p>
    <?php endif; ?>
</section>
