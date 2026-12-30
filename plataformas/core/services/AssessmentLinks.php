<?php
declare(strict_types=1);

/** Las URL siguen siendo diarias. Solo la sesión que abrió la rendición puede solicitar otras. */
final class AssessmentLinks
{
    public static function open(bool $test, int $id): string
    {
        $user = current_user();
        if (!$user || $id < 1 || session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        $entries = array_filter($_SESSION['active_assessments'] ?? [], static fn(array $row): bool => $row['until'] > time());
        $handle = bin2hex(random_bytes(24));
        $entries[$handle] = ['user' => (int) $user['id'], 'company' => (int) $user['company_id'],
            'id' => $id, 'test' => $test, 'until' => time() + 7200];
        $_SESSION['active_assessments'] = array_slice($entries, -32, null, true);
        return $handle;
    }

    public static function renew(): void
    {
        require_auth();
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        $token = $_POST['csrf_token'] ?? null;
        $handle = $_POST['assessment'] ?? null;
        $user = current_user();
        $grant = is_string($handle) ? ($_SESSION['active_assessments'][$handle] ?? null) : null;
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($token) || $token === ''
            || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $token) || !$grant
            || $grant['until'] <= time() || $grant['user'] !== (int) $user['id']
            || $grant['company'] !== (int) $user['company_id']) {
            self::deny();
            return;
        }
        $id = $grant['id'];
        if ($grant['test']) {
            $item = (new TestMediaEvidenceModel())->session($id, $grant['user']);
            if (!$item) {
                self::deny();
                return;
            }
            $links = ['session' => secure_url_token($id, 'test_session')];
        } else {
            $item = database('evaluaciones_encuestas')->fetch(
                'SELECT a.form_id FROM evaluation_survey_attempts a
                 JOIN evaluation_survey_forms f ON f.id=a.form_id
                 WHERE a.id=? AND a.user_id=? AND f.company_id=? LIMIT 1',
                [$id, $grant['user'], $grant['company']]
            );
            if (!$item) {
                self::deny();
                return;
            }
            $links = ['intentos' => secure_url_token($id, 'evaluation_survey_attempt'),
                'formularios' => secure_url_token((int) $item['form_id'], 'evaluation_survey_form')];
        }
        echo json_encode(['ok' => true, 'links' => $links]);
    }

    private static function deny(): void
    {
        http_response_code(403);
        echo json_encode(['ok' => false]);
    }
}
