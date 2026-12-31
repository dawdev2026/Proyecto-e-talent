<?php
$fieldErrors = $row['field_errors'] ?? [];
$data = $row['data'] ?? [];
?>
<form class="import-row-drawer-content" method="post" action="<?= e($saveUrl) ?>" data-import-row-correction-form>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="row_index" value="<?= (int) $index ?>">
    <div class="drawer-detail-heading">
        <p class="text-uppercase text-primary fw-bold small mb-1">Correccion de fila</p>
        <h3 class="h5 fw-bold mb-0">Fila <?= (int) $row['row_number'] ?></h3>
    </div>
    <?php if (!empty($row['errors'])): ?>
        <div class="alert alert-warning" data-inline-alert>
            <div class="fw-semibold mb-1">Problemas detectados</div>
            <ul class="mb-0">
                <?php foreach ($row['errors'] as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <div class="row g-3">
        <div class="col-12 col-lg-4">
            <label for="import-row-rut" class="form-label">RUT</label>
            <input class="form-control <?= isset($fieldErrors['rut']) ? 'is-invalid' : '' ?>" id="import-row-rut"<?php if (!empty($fieldErrors['rut'])): ?> aria-invalid="true" aria-describedby="import-row-rut-error"<?php endif; ?> name="data[rut]" value="<?= e($data['rut'] ?? '') ?>" maxlength="12" data-rut-input>
            <div id="import-row-rut-error"><?php foreach (($fieldErrors['rut'] ?? []) as $error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endforeach; ?></div>
        </div>
        <div class="col-12 col-lg-4">
            <label for="import-row-first_names" class="form-label">Nombres</label>
            <input class="form-control <?= isset($fieldErrors['first_names']) ? 'is-invalid' : '' ?>" id="import-row-first_names"<?php if (!empty($fieldErrors['first_names'])): ?> aria-invalid="true" aria-describedby="import-row-first_names-error"<?php endif; ?> name="data[first_names]" value="<?= e($data['first_names'] ?? '') ?>">
            <div id="import-row-first_names-error"><?php foreach (($fieldErrors['first_names'] ?? []) as $error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endforeach; ?></div>
        </div>
        <div class="col-12 col-lg-4">
            <label for="import-row-last_names" class="form-label">Apellidos</label>
            <input class="form-control <?= isset($fieldErrors['last_names']) ? 'is-invalid' : '' ?>" id="import-row-last_names"<?php if (!empty($fieldErrors['last_names'])): ?> aria-invalid="true" aria-describedby="import-row-last_names-error"<?php endif; ?> name="data[last_names]" value="<?= e($data['last_names'] ?? '') ?>">
            <div id="import-row-last_names-error"><?php foreach (($fieldErrors['last_names'] ?? []) as $error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endforeach; ?></div>
        </div>
        <div class="col-12 col-lg-6">
            <label for="import-row-email" class="form-label">Correo</label>
            <input class="form-control <?= isset($fieldErrors['email']) ? 'is-invalid' : '' ?>" id="import-row-email"<?php if (!empty($fieldErrors['email'])): ?> aria-invalid="true" aria-describedby="import-row-email-error"<?php endif; ?> name="data[email]" value="<?= e($data['email'] ?? '') ?>">
            <div id="import-row-email-error"><?php foreach (($fieldErrors['email'] ?? []) as $error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endforeach; ?></div>
        </div>
        <div class="col-12 col-lg-3">
            <label for="import-row-sex" class="form-label">Sexo</label>
            <select class="form-select <?= isset($fieldErrors['sex']) ? 'is-invalid' : '' ?>" id="import-row-sex"<?php if (!empty($fieldErrors['sex'])): ?> aria-invalid="true" aria-describedby="import-row-sex-error"<?php endif; ?> name="data[sex]">
                <option value="masculino" <?= ($data['sex'] ?? '') === 'masculino' ? 'selected' : '' ?>>Masculino</option>
                <option value="femenino" <?= ($data['sex'] ?? '') === 'femenino' ? 'selected' : '' ?>>Femenino</option>
                <option value="no_informado" <?= ($data['sex'] ?? '') === 'no_informado' ? 'selected' : '' ?>>No informado</option>
            </select>
            <div id="import-row-sex-error"><?php foreach (($fieldErrors['sex'] ?? []) as $error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endforeach; ?></div>
        </div>
        <div class="col-12 col-lg-3">
            <label for="import-row-birth_date" class="form-label">Fecha nacimiento</label>
            <input class="form-control <?= isset($fieldErrors['birth_date']) ? 'is-invalid' : '' ?>" type="date" max="<?= e(date('Y-m-d')) ?>" id="import-row-birth_date"<?php if (!empty($fieldErrors['birth_date'])): ?> aria-invalid="true" aria-describedby="import-row-birth_date-error"<?php endif; ?> name="data[birth_date]" value="<?= e($data['birth_date'] ?? '') ?>">
            <div id="import-row-birth_date-error"><?php foreach (($fieldErrors['birth_date'] ?? []) as $error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endforeach; ?></div>
        </div>
        <div class="col-12 col-lg-3">
            <label for="import-row-age" class="form-label">Edad</label>
            <input class="form-control <?= isset($fieldErrors['age']) ? 'is-invalid' : '' ?>" type="number" min="0" max="120" id="import-row-age"<?php if (!empty($fieldErrors['age'])): ?> aria-invalid="true" aria-describedby="import-row-age-error"<?php endif; ?> name="data[age]" value="<?= e((string) ($data['age'] ?? '')) ?>" data-age-input>
            <div id="import-row-age-error"><?php foreach (($fieldErrors['age'] ?? []) as $error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endforeach; ?></div>
        </div>
        <div class="col-12 col-lg-6">
            <label for="import-row-company_name" class="form-label">Empresa</label>
            <input class="form-control <?= isset($fieldErrors['company_name']) ? 'is-invalid' : '' ?>" id="import-row-company_name"<?php if (!empty($fieldErrors['company_name'])): ?> aria-invalid="true" aria-describedby="import-row-company_name-error"<?php endif; ?> name="data[company_name]" value="<?= e($data['company_name'] ?? '') ?>">
            <div id="import-row-company_name-error"><?php foreach (($fieldErrors['company_name'] ?? []) as $error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endforeach; ?></div>
        </div>
        <div class="col-12 col-lg-3">
            <label for="import-row-password" class="form-label">Contrasena</label>
            <input class="form-control <?= isset($fieldErrors['password']) ? 'is-invalid' : '' ?>" id="import-row-password"<?php if (!empty($fieldErrors['password'])): ?> aria-invalid="true" aria-describedby="import-row-password-error import-row-password-hint"<?php else: ?> aria-describedby="import-row-password-hint"<?php endif; ?> name="data[password]" value="<?= e($data['password'] ?? '') ?>">
            <div id="import-row-password-hint" class="form-text">Si queda vacia, se usaran los ultimos 4 digitos del RUT.</div>
            <div id="import-row-password-error"><?php foreach (($fieldErrors['password'] ?? []) as $error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endforeach; ?></div>
        </div>
        <div class="col-12 col-lg-3">
            <label for="import-row-is_active" class="form-label">Activo</label>
            <select class="form-select" id="import-row-is_active" name="data[is_active]">
                <option value="1" <?= (int) ($data['is_active'] ?? 1) === 1 ? 'selected' : '' ?>>Si</option>
                <option value="0" <?= (int) ($data['is_active'] ?? 1) === 0 ? 'selected' : '' ?>>No</option>
            </select>
        </div>
        <?php foreach ($fieldDefinitions as $field): ?>
            <?php
            $fieldId = (int) $field['id'];
            $errorKey = 'field_' . $fieldId;
            $value = $row['field_values'][$fieldId] ?? '';
            ?>
            <div class="col-12 col-lg-6">
                <label for="import-row-custom-<?= $fieldId ?>" class="form-label"><?= e($field['label']) ?></label>
                <?php if ($field['field_type'] === 'checkbox'): ?>
                    <select class="form-select <?= isset($fieldErrors[$errorKey]) ? 'is-invalid' : '' ?>" id="import-row-custom-<?= $fieldId ?>"<?php if (!empty($fieldErrors[$errorKey])): ?> aria-invalid="true" aria-describedby="import-row-custom-<?= $fieldId ?>-error"<?php endif; ?> name="field_values[<?= $fieldId ?>]">
                        <option value="1" <?= $value === '1' ? 'selected' : '' ?>>Si</option>
                        <option value="0" <?= $value !== '1' ? 'selected' : '' ?>>No</option>
                    </select>
                <?php else: ?>
                    <input class="form-control <?= isset($fieldErrors[$errorKey]) ? 'is-invalid' : '' ?>" id="import-row-custom-<?= $fieldId ?>"<?php if (!empty($fieldErrors[$errorKey])): ?> aria-invalid="true" aria-describedby="import-row-custom-<?= $fieldId ?>-error"<?php endif; ?> name="field_values[<?= $fieldId ?>]" value="<?= e($value) ?>">
                <?php endif; ?>
                <div id="import-row-custom-<?= $fieldId ?>-error"><?php foreach (($fieldErrors[$errorKey] ?? []) as $error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endforeach; ?></div>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="import-drawer-actions">
        <button class="btn btn-outline-secondary" type="button" data-app-drawer-close>Cerrar</button>
        <button class="btn btn-primary" type="submit"><i class="bi bi-arrow-repeat me-1"></i> Guardar y revalidar</button>
    </div>
</form>
