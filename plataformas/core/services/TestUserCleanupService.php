<?php
declare(strict_types=1);

final class TestUserCleanupService
{
    public function preview(int $companyId): array
    {
        [$company, $userIds] = $this->context($companyId);
        $tests = database('tests');
        $evaluations = database('evaluaciones_encuestas');

        return [
            'company' => $company,
            'users' => count($userIds),
            'active_users' => $this->countByIds(database('core'), 'users', 'id', $userIds, 'is_active = 1'),
            'test_sessions' => $this->countByIds($tests, 'test_sessions', 'user_id', $userIds),
            'test_assignments' => $this->countByIds($tests, 'test_process_evaluation_assignments', 'user_id', $userIds),
            'evaluation_attempts' => $this->countByIds($evaluations, 'evaluation_survey_attempts', 'user_id', $userIds),
            'interview_appointments' => $this->countByIds(database('interviews'), 'interview_appointments', 'candidate_user_id', $userIds),
        ];
    }


    /** @return array{0: array<string,mixed>, 1: list<int>} */
    private function context(int $companyId): array
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException('Empresa invalida.');
        }
        $company = database('core')->fetch('SELECT id, name, url_prefix FROM companies WHERE id = ? LIMIT 1', [$companyId]);
        if (!$company) {
            throw new RuntimeException('La empresa no existe.');
        }
        $rows = database('core')->fetchAll("SELECT id FROM users WHERE company_id = ? AND role = 'usuario'", [$companyId]);
        return [$company, $this->ids($rows)];
    }

    /** @param list<int> $ids */
    private function countByIds(Database $db, string $table, string $column, array $ids, string $extra = ''): int
    {
        if ($ids === [] || !$this->tableExists($db, $table)) {
            return 0;
        }
        $where = $this->inCondition($column, $ids) . ($extra !== '' ? ' AND ' . $extra : '');
        $row = $db->fetch('SELECT COUNT(*) AS total FROM ' . $table . ' WHERE ' . $where, $ids);
        return (int) ($row['total'] ?? 0);
    }

    /** @param list<int> $ids */
    private function tableExists(Database $db, string $table): bool
    {
        return $db->fetch('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== null;
    }

    /** @param list<array<string,mixed>> $rows @return list<int> */
    private function ids(array $rows): array
    {
        return array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $rows)));
    }

    /** @param list<int> $ids */
    private function inCondition(string $column, array $ids): string
    {
        return $column . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    }
}
