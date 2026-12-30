<?php
declare(strict_types=1);

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    static $user = null;
    if ($user !== null) {
        return $user;
    }

    // En el esquema actual basta una lectura. Consultar metadatos solo si
    // MySQL detecta una columna ausente en una instalación anterior.
    try {
        $stmt = prepare_current_user_query(true, true);
    } catch (PDOException $error) {
        if ((int) ($error->errorInfo[1] ?? 0) !== 1054) {
            throw $error;
        }
        $stmt = prepare_current_user_query(
            auth_column_exists('users', 'last_login_at'),
            auth_column_exists('role_profiles', 'home_route')
        );
    }
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch() ?: null;

    if (!$user || (int) $user['is_active'] !== 1) {
        logout();
        return null;
    }

    return $user;
}

function prepare_current_user_query(bool $hasLastLogin, bool $hasHomeRoute): PDOStatement
{
    $lastLoginSelect = $hasLastLogin ? 'u.last_login_at' : 'NULL AS last_login_at';
    $profileHomeSelect = $hasHomeRoute ? 'p.home_route AS profile_home_route' : "'dashboard' AS profile_home_route";
    return db()->prepare('
        SELECT u.id, u.name, u.email, u.role, u.profile_id, u.company_id, u.is_active, ' . $lastLoginSelect . ',
               c.name AS company_name,
               c.url_prefix AS company_url_prefix,
               p.name AS profile_name,
               p.role_key AS profile_key,
               p.permissions AS profile_permissions,
               ' . $profileHomeSelect . '
        FROM users u
        LEFT JOIN companies c ON c.id = u.company_id
        LEFT JOIN role_profiles p ON p.id = u.profile_id
        WHERE u.id = ?
        LIMIT 1
    ');
}

function auth_column_exists(string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        $stmt = db()->prepare('
            SELECT COUNT(*) AS total
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ');
        $stmt->execute([$table, $column]);
        $row = $stmt->fetch() ?: [];
        $cache[$key] = (int) ($row['total'] ?? 0) > 0;
    } catch (Throwable $exception) {
        error_log('Auth schema check error: ' . $exception->getMessage());
        $cache[$key] = false;
    }

    return $cache[$key];
}

function profile_home_route(?array $user = null): string
{
    $user = $user ?: current_user();
    if (!$user) {
        return 'dashboard';
    }

    if ((string) ($user['role'] ?? '') === 'company_admin') {
        return 'client-admin.dashboard';
    }

    $route = (string) ($user['profile_home_route'] ?? 'dashboard');
    if ((string) ($user['profile_key'] ?? '') === 'usuario' && $route === 'dashboard') {
        $route = 'my-tests';
    }
    $permissions = json_decode($user['profile_permissions'] ?? '[]', true);
    $permissions = is_array($permissions) ? $permissions : [];

    return ProfileModel::homeRouteIsAllowed($route, $permissions) ? $route : 'dashboard';
}

function profile_home_url(?array $user = null): string
{
    return route_url(profile_home_route($user));
}

function current_permissions(): array
{
    $user = current_user();
    if (!$user) {
        return [];
    }

    if ((string) ($user['role'] ?? '') === 'company_admin' && (int) ($user['company_id'] ?? 0) <= 0) {
        return [];
    }

    $permissions = json_decode($user['profile_permissions'] ?? '[]', true);
    if (is_array($permissions) && $permissions) {
        if ((string) ($user['role'] ?? '') === 'company_admin') {
            $companyPermissions = [
                'manage_company_users',
                'manage_company_user_fields',
                'manage_company_processes',
                'manage_evaluation_surveys',
                'manage_company_branding',
                'view_company_results',
                'view_evaluation_dashboard',
                'view_company_client_portal',
            ];
            $permissions = array_values(array_unique(array_intersect($permissions, $companyPermissions)));
            $permissions[] = 'view_company_client_portal';
        }
        if ((string) ($user['role'] ?? '') === 'company_admin' && !in_array('manage_company_branding', $permissions, true)) {
            $permissions[] = 'manage_company_branding';
        }
        if ((string) ($user['role'] ?? '') === 'company_admin' && !in_array('manage_evaluation_surveys', $permissions, true)) {
            $permissions[] = 'manage_evaluation_surveys';
        }
        if ((string) ($user['role'] ?? '') === 'admin') {
            $permissions[] = 'manage_facial_recognition';
            $permissions[] = 'validate_facial_identity';
        }
        return $permissions;
    }

    $fallback = [
        'admin' => ['manage_profiles', 'manage_platform_settings', 'manage_user_fields', 'manage_users', 'manage_companies', 'manage_facial_recognition', 'validate_facial_identity'],
        'agente' => ['manage_users', 'manage_companies'],
        'company_admin' => ['manage_company_users', 'manage_company_processes', 'manage_evaluation_surveys', 'view_company_results', 'manage_company_branding', 'view_evaluation_dashboard', 'view_company_client_portal'],
        'usuario' => [],
    ];

    return $fallback[$user['role']] ?? [];
}

function has_permission(string $permission): bool
{
    return in_array($permission, current_permissions(), true);
}

function is_company_admin_user(?array $user = null): bool
{
    $user = $user ?: current_user();
    return (string) ($user['role'] ?? '') === 'company_admin';
}

function is_general_admin(?array $user = null): bool
{
    $user = $user ?: current_user();
    if (!$user) {
        return false;
    }

    return (string) ($user['role'] ?? '') === 'admin'
        || (string) ($user['profile_key'] ?? '') === 'admin';
}

function has_result_access(): bool
{
    return has_permission('view_test_results') || has_permission('view_company_results');
}

function require_result_access(): void
{
    require_auth();
    if (!has_result_access()) {
        platform_error(403, 'No tienes permisos para consultar resultados.', [
            'detailRows' => ['Permiso requerido' => 'view_test_results o view_company_results'],
        ]);
    }
}

function require_permission(string $permission): void
{
    require_auth();
    if (!has_permission($permission)) {
        platform_error(403, 'No tienes permisos para acceder a esta seccion.', [
            'detailRows' => [
                'Permiso requerido' => $permission,
            ],
        ]);
    }
}

function require_company_user_management(): void
{
    require_auth();
    if (!has_permission('manage_users') && !has_permission('manage_company_users')) {
        platform_error(403, 'No tienes permisos para gestionar usuarios.', [
            'detailRows' => ['Permiso requerido' => 'manage_users o manage_company_users'],
        ]);
    }
}

function require_company_user_field_management(): void
{
    require_auth();
    if (!has_permission('manage_user_fields') && !has_permission('manage_company_user_fields')) {
        platform_error(403, 'No tienes permisos para gestionar campos de usuario.', [
            'detailRows' => ['Permiso requerido' => 'manage_user_fields o manage_company_user_fields'],
        ]);
    }
}

function require_company_interview_management(): void
{
    require_auth();
    if (!has_permission('manage_interview_processes') && !has_permission('manage_company_interviews') && !is_company_admin_user()) {
        platform_error(403, 'No tienes permisos para administrar entrevistas.', [
            'detailRows' => ['Permiso requerido' => 'manage_interview_processes o manage_company_interviews'],
        ]);
    }
}

function authenticate_user(string $identifier, string $password, string $identifierType = 'email'): ?array
{
    $identifierType = $identifierType === 'rut' ? 'rut' : 'email';
    $identifier = trim($identifier);

    $companyId = function_exists('current_company_context_id') ? current_company_context_id() : 0;

    if ($identifierType === 'rut') {
        $identifier = UserModel::formatRut($identifier);
        if (!UserModel::isValidRut($identifier)) {
            return null;
        }
        $stmt = db()->prepare('SELECT * FROM users WHERE rut = ? AND is_active = 1' . ($companyId > 0 ? ' AND company_id = ?' : '') . ' LIMIT 1');
    } else {
        $identifier = mb_strtolower($identifier);
        if (!filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $stmt = db()->prepare('SELECT * FROM users WHERE email = ? AND is_active = 1' . ($companyId > 0 ? ' AND company_id = ?' : '') . ' LIMIT 1');
    }

    $params = [$identifier];
    if ($companyId > 0) {
        $params[] = $companyId;
    }
    $stmt->execute($params);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        return null;
    }

    return $user;
}

function complete_login(array $user): void
{

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['last_login_at'] = $user['last_login_at'] ?? null;

    try {
        db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([(int) $user['id']]);
        db()->prepare('
            INSERT INTO user_login_events (user_id, logged_at, ip_address, user_agent)
            VALUES (?, NOW(), ?, ?)
        ')->execute([
            (int) $user['id'],
            substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
            substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
        ]);
    } catch (Throwable $exception) {
        // Older local databases may not have the login audit objects until migrations are applied.
    }

}

function login(string $identifier, string $password, string $identifierType = 'email'): bool
{
    $user = authenticate_user($identifier, $password, $identifierType);
    if (!$user) {
        return false;
    }

    complete_login($user);
    return true;
}

function logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}

function require_auth(): void
{
    if (!current_user()) {
        redirect(route_url('login'));
    }
}

function require_role(array $roles): void
{
    require_auth();
    if (!in_array(current_user()['role'], $roles, true)) {
        platform_error(403, 'No tienes permisos para acceder a esta seccion.', [
            'detailRows' => [
                'Roles permitidos' => implode(', ', $roles),
            ],
        ]);
    }
}

function can_manage_users(): bool
{
    return has_permission('manage_users');
}

function is_requester(): bool
{
    $user = current_user();
    return $user && $user['role'] === 'usuario';
}

function login_attempt_key(string $identifier): string
{
    return hash('sha256', strtolower(trim($identifier)) . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'local'));
}

function login_rate_limited(string $identifier): bool
{
    $key = login_attempt_key($identifier);
    $attempt = $_SESSION['login_attempts'][$key] ?? ['count' => 0, 'last' => 0];

    if ((time() - (int) $attempt['last']) > 300) {
        return false;
    }

    return (int) $attempt['count'] >= 5;
}

function register_login_attempt(string $identifier): void
{
    $key = login_attempt_key($identifier);
    $attempt = $_SESSION['login_attempts'][$key] ?? ['count' => 0, 'last' => 0];

    if ((time() - (int) $attempt['last']) > 300) {
        $attempt = ['count' => 0, 'last' => time()];
    }

    $attempt['count']++;
    $attempt['last'] = time();
    $_SESSION['login_attempts'][$key] = $attempt;
}

function clear_login_attempts(string $identifier): void
{
    unset($_SESSION['login_attempts'][login_attempt_key($identifier)]);
}
