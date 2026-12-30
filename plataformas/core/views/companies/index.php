<section class="page-header">
    <div>
        <p class="text-uppercase text-primary fw-bold small mb-1">Administracion</p>
        <h1 class="fw-bold mb-1">Empresas</h1>
        <p class="text-muted mb-0">Controla las organizaciones asociadas a usuarios solicitantes.</p>
    </div>
    <a class="btn btn-primary" href="<?= e(route_url('company.new')) ?>"><i class="bi bi-building-add me-1"></i> Nueva empresa</a>
</section>

<section class="card content-panel">
    <div class="table-responsive company-list-scroll" role="region" aria-label="Listado de empresas" tabindex="0">
        <table class="table table-hover align-middle app-table app-data-table" data-export-title="Empresas">
            <thead>
                <tr>
                    <th>Empresa</th>
                    <th>Prefijo URL</th>
                    <th>RUT / Identificador</th>
                    <th>Usuarios</th>
                    <th>Administrador</th>
                    <th>Estado</th>
                    <th class="text-end no-sort no-export">Acciones</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($companies as $company): ?>
                    <tr>
                        <td class="fw-semibold"><?= e($company['name']) ?></td>
                        <td><code>/<?= e($company['url_prefix'] ?? 'pendiente') ?></code></td>
                        <td><?= e($company['tax_id'] ?? 'Sin dato') ?></td>
                        <td><?= (int) $company['users_count'] ?></td>
                        <td>
                            <?php if ((int) ($company['admins_count'] ?? 0) > 0): ?>
                                <span class="badge text-bg-success">Configurado</span>
                            <?php else: ?>
                                <span class="badge text-bg-warning">Pendiente</span>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge <?= (int) $company['is_active'] === 1 ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= (int) $company['is_active'] === 1 ? 'Activa' : 'Inactiva' ?></span></td>
                        <td class="text-end">
                            <a class="btn btn-sm btn-outline-primary" href="<?= e(route_url('company.edit', (int) $company['id'])) ?>"><i class="bi bi-pencil me-1"></i> Editar</a>
                            <a class="btn btn-sm btn-outline-warning" href="<?= e(route_url('company.cleanup-users', (int) $company['id'])) ?>"><i class="bi bi-person-x me-1"></i> Limpiar usuarios de prueba</a>
                            <form class="d-inline" method="post" action="<?= e(route_url('company.delete', (int) $company['id'])) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i> Revisar eliminación<span class="visually-hidden"> de <?= e($company['name']) ?></span></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<script>
(function () {
    const list = document.querySelector('.company-list-scroll');
    list.addEventListener('focusin', function (event) {
        const target = event.target;
        if (target !== list && !target.matches('tbody td:last-child :is(a,button)')) return;
        requestAnimationFrame(function () {
            if (target !== document.activeElement || !target.matches(':focus-visible')) return;
            // Reservar el espacio real de la cabecera y del pie fijo al navegar con Tab.
            const header = document.querySelector('.header-sticky');
            const footer = document.querySelector('.app-footer');
            const top = Math.max(0, header?.getBoundingClientRect().bottom ?? 0) + 8;
            const bottom = Math.min(innerHeight, footer?.getBoundingClientRect().top ?? innerHeight) - 8;
            const item = target.getBoundingClientRect();
            if (item.top < top || item.bottom > bottom) {
                const delta = item.top < top || item.height > bottom - top
                    ? item.top - top : item.bottom - bottom;
                window.scrollBy({top: delta, behavior: 'instant'});
            }
        });
    });
})();
</script>
