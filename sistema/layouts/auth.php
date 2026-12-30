<?php
$authTitle = $title ?? 'e-talent';
$isLogin = isset($loginSettings) && !isset($validToken);
$globalAccess = !function_exists('current_company_context_id') || !current_company_context_id();
$metricIdentity = in_array(strtolower(trim((string) ($loginSettings['login_title'] ?? ''))), ['', 'e-talent', 'metricatest'], true)
    && in_array((string) ($loginSettings['login_logo_path'] ?? ''), ['', 'assets/img/branding/metricatest_logo_login_20260915.svg', 'assets/img/branding/metricatest_logo_completo_20260915.svg'], true);
$metricAccess = $metricIdentity && ($globalAccess || (!$isLogin && isset($loginSettings)));
$metricConfigured = $isLogin && $metricAccess && !empty($loginSettings['login_logo_path'])
    && $loginSettings['login_form_position'] === 'right';
$metricStyle = '';
if ($metricConfigured) {
    $metricStyle = sprintf(
        '--login-bg:%s;--login-form-bg:%s;--login-title-color:%s;--login-button-color:%s;',
        e($loginSettings['login_background_color']),
        e($loginSettings['login_form_background_color']),
        e($loginSettings['login_title_color']),
        e($loginSettings['login_button_color'])
    );
    if (!empty($loginSettings['login_background_path'])) {
        $metricStyle .= '--login-bg-image:url(' . e(url($loginSettings['login_background_path'])) . ');';
    }
} elseif ($metricAccess) {
    $metricAccess = empty($loginSettings['login_background_path']);
    foreach (PlatformSettingsModel::LOGIN_DEFAULTS as $key => $default) {
        if ((str_ends_with($key, '_color') || str_ends_with($key, '_size') || in_array($key, ['login_subtitle', 'login_form_position'], true))
            && ($loginSettings[$key] ?? $default) !== $default) {
            $metricAccess = false;
            break;
        }
    }
}
if ($metricAccess) {
    $authTitle = str_ireplace('e-talent', 'Metricatest', $authTitle);
}
$metricApprovedLogin = $isLogin && $globalAccess && $metricAccess
    && ($loginSettings['login_form_position'] ?? '') === 'right';
$authTheme = $_COOKIE['corePlatformTheme'] ?? 'light';
if (!in_array($authTheme, ['light', 'dark'], true)) {
    $authTheme = 'light';
}
?>
<!doctype html>
<html lang="es" data-theme="<?= e($authTheme) ?>" data-coreui-theme="<?= e($authTheme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="e-talent">
    <title><?= e($authTitle) ?></title>
    <link href="<?= e(url('assets/coreui/css/style.min.css')) ?>" rel="stylesheet">
    <link href="<?= e(url('assets/coreui/css/vendors/simplebar.css')) ?>" rel="stylesheet">
    <link href="<?= e(url('assets/coreui/vendors/@coreui/icons/css/free.min.css')) ?>" rel="stylesheet">
    <link href="<?= e(url('assets/css/coreui-adapter.css')) ?>" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?= e(url('assets/css/app.css?v=' . (string) filemtime(__DIR__ . '/../../public/assets/css/app.css'))) ?>" rel="stylesheet">
<?php if ($metricApprovedLogin): ?><link href="<?= e(url('assets/css/metricatest-login.css?v=33300835bc3a')) ?>" rel="stylesheet"><?php endif; ?>
    <script>
        const savedTheme = localStorage.getItem('corePlatformTheme') || '<?= e($authTheme) ?>';
        document.documentElement.setAttribute('data-theme', savedTheme);
        document.documentElement.setAttribute('data-coreui-theme', savedTheme);
    </script>
</head>
<body class="auth-body<?= $metricAccess ? ' mt-access' : '' ?><?= $metricConfigured ? ' mt-configured' : '' ?><?= $metricApprovedLogin ? ' mt-approved' : '' ?>"<?php if ($metricConfigured): ?> style="<?= $metricStyle ?>"<?php endif; ?>>
<main class="auth-shell">
    <?php if ($metricAccess): ?>
<?php if ($metricApprovedLogin): ?>
    <aside class="mt-intro" aria-label="Metricatest">
        <div class="mt-brand"><svg class="symbol" viewBox="0 0 160 160" aria-hidden="true"><g transform="translate(8 8)">    <rect width="144" height="144" rx="38" fill="#536B49"/>    <rect x="12" y="12" width="120" height="120" rx="31" fill="#3F5237" opacity=".35"/>    <path d="M36 93V66c0-6 5-11 11-11h8v38H36Z" fill="#FFFFFF"/>    <path d="M62 93V48c0-6 5-11 11-11h8v56H62Z" fill="#D7E3CD"/>    <path d="M88 93V29c0-6 5-11 11-11h8v75H88Z" fill="#FFFFFF"/>    <path d="m27 88 33 32 63-65" fill="none" stroke="#FFFFFF" stroke-width="13" stroke-linecap="round" stroke-linejoin="round"/>  </g></svg><span>Metricatest</span></div>
        <div class="mt-promise">
            <p>Tus evaluaciones,<br><strong>en un solo lugar</strong></p>
            <p class="mt-description">Accede a tus evaluaciones y sigue el avance de tus actividades desde un solo lugar.</p>
            <ul>
                <li><svg class="mt-icon" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18M8 15v-4M13 15V7M18 15V4"/></svg><div class="mt-feature"><strong>Seguimiento claro</strong><span>Consulta el avance de tus evaluaciones.</span></div></li>
                <li><svg class="mt-icon" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2 3 6v5c0 5 4 9 9 11 5-2 9-6 9-11V6zM8 12l3 3 5-6"/></svg><div class="mt-feature"><strong>Estado de tus envíos</strong><span>Revisa la recepción de tus actividades.</span></div></li>
                <li><svg class="mt-icon" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0M12 6v6l4 2"/></svg><div class="mt-feature"><strong>Plazos visibles</strong><span>Revisa los plazos de cada actividad.</span></div></li>
            </ul>
        </div>
        <small>Metricatest · Plataforma de evaluación</small>
    </aside>
<?php else: ?>
    <aside class="mt-intro" aria-label="Metricatest">
        <?php if ($metricConfigured): ?>
        <img class="mt-brand-logo" src="<?= e(url($loginSettings['login_logo_path'])) ?>" alt="Metricatest" width="720" height="160">
        <?php else: ?>
        <div class="mt-brand"><svg class="symbol" viewBox="0 0 160 160" aria-hidden="true"><g transform="translate(8 8)">    <rect width="144" height="144" rx="38" fill="#536B49"/>    <rect x="12" y="12" width="120" height="120" rx="31" fill="#3F5237" opacity=".35"/>    <path d="M36 93V66c0-6 5-11 11-11h8v38H36Z" fill="#FFFFFF"/>    <path d="M62 93V48c0-6 5-11 11-11h8v56H62Z" fill="#D7E3CD"/>    <path d="M88 93V29c0-6 5-11 11-11h8v75H88Z" fill="#FFFFFF"/>    <path d="m27 88 33 32 63-65" fill="none" stroke="#FFFFFF" stroke-width="13" stroke-linecap="round" stroke-linejoin="round"/>  </g></svg><span>Metricatest</span></div>
        <?php endif; ?>
        <div class="mt-promise">
            <p>Tus evaluaciones,<br><strong>en un solo lugar</strong></p>
            <ul>
                <li><svg class="mt-icon mt-chart" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18M8 15v-4M13 15V7M18 15V4"/></svg>Sigue el avance de tus evaluaciones.</li>
                <li><svg class="mt-icon mt-save" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2 3 6v5c0 5 4 9 9 11 5-2 9-6 9-11V6zM8 12l3 3 5-6"/></svg>Consulta el estado de tus envíos.</li>
                <li><svg class="mt-icon mt-clock" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0M12 6v6l4 2"/></svg>Revisa los plazos de cada actividad.</li>
            </ul>
        </div>
        <small>Metricatest · Plataforma de evaluación</small>
    </aside>
<?php endif; ?>
    <?php endif; ?>
    <div class="container-fluid p-0">
        <?= $content ?>
    </div>
</main>
<?php if (MediaContinuity::enabled()): ?>
<script defer data-av-maintain src="<?= e(url('assets/js/assessment-outbox.js?v=' . (string) filemtime(__DIR__ . '/../../public/assets/js/assessment-outbox.js'))) ?>"></script>
<?php endif; ?>
<script src="<?= e(url('assets/js/vendor/jquery-3.7.1.min.js')) ?>" integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo="></script>
<script src="<?= e(url('assets/coreui/vendors/@coreui/coreui/js/coreui.bundle.min.js')) ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="<?= e(url('assets/js/vendor/jquery.rut.local.js')) ?>"></script>
<script src="<?= e(url('assets/js/app.js?v=' . (string) filemtime(__DIR__ . '/../../public/assets/js/app.js'))) ?>"></script>
</body>
</html>
